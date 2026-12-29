<?php

declare(strict_types=1);

namespace App\Keycloak;

use Apacheborys\KeycloakPhpClient\Service\KeycloakServiceInterface;
use LogicException;
use Illuminate\Container\Attributes\Config;
use Illuminate\Http\Client\Factory as HttpClient;

/**
 * Checks that the realm's identifier attribute neither locks users out nor lets them impersonate
 * other local users. ADR 0003 (FF-4) and ADR 0007 in docs/architecture.
 *
 * Talks to the Keycloak REST API directly on purpose: the checks must see what Keycloak does,
 * not what the libraries under test believe it does.
 */
final readonly class IdentifierAttributeCheckService
{
    private const string PROTECTED_ME_ENDPOINT = 'http://localhost:8000/api/protected/me';
    private const string PUBLIC_LOGIN_CLIENT = 'admin-cli';

    public function __construct(
        private KeycloakServiceInterface $keycloakService,
        private KeycloakPasswordDtoFactory $passwordDtoFactory,
        private HttpClient $httpClient,
        #[Config('keycloak.base_url')]
        private string $baseUrl,
        #[Config('keycloak.client_realm')]
        private string $clientRealm,
        #[Config('keycloak.client_id')]
        private string $clientId,
        #[Config('keycloak.client_secret')]
        private string $clientSecret,
        #[Config('stand.user_realm')]
        private string $realm,
    ) {
    }

    /**
     * Realm configuration: users may not edit the attribute, the application (admin) may, and no
     * `required` rule is left (the stand declares `required: false`).
     */
    public function checkAttributeConfiguration(string $attributeName): void
    {
        $profile = $this->adminRequest('GET', '/users/profile');
        $attribute = null;
        foreach ($profile['payload']['attributes'] ?? [] as $candidate) {
            if (($candidate['name'] ?? null) === $attributeName) {
                $attribute = $candidate;
            }
        }

        if ($attribute === null) {
            throw new LogicException(sprintf('Attribute "%s" is missing in realm "%s".', $attributeName, $this->realm));
        }

        $editors = $attribute['permissions']['edit'] ?? [];
        if (in_array('user', $editors, true) || !in_array('admin', $editors, true)) {
            throw new LogicException(sprintf(
                'Attribute "%s" edit permission is [%s]; expected admin without user.',
                $attributeName,
                implode(', ', $editors),
            ));
        }

        if (isset($attribute['required'])) {
            throw new LogicException(sprintf(
                'Attribute "%s" still has a required rule: %s.',
                $attributeName,
                json_encode($attribute['required'], JSON_THROW_ON_ERROR),
            ));
        }
    }

    /**
     * A user without a value (realm admin, service accounts, pre-migration users) can still log in
     * with a password and be updated through the admin API: the two ways a required rule breaks them.
     */
    public function checkUserWithoutValue(string $username, string $password): void
    {
        try {
            $created = $this->adminRequest('POST', '/users', [
                'username' => $username,
                'email' => $username . '@example.com',
                'firstName' => 'No',
                'lastName' => 'Value',
                'enabled' => true,
                'emailVerified' => true,
                'credentials' => [['type' => 'password', 'value' => $password, 'temporary' => false]],
            ]);
            $this->expectStatus($created, 201, 'Creating a user without the identifier value');
            $userId = basename((string) ($created['headers']['location'][0] ?? ''));

            $login = $this->tokenRequest($this->realm, [
                'grant_type' => 'password',
                'client_id' => $this->clientId,
                'client_secret' => $this->clientSecret,
                'username' => $username,
                'password' => $password,
            ]);
            $this->expectStatus($login, 200, 'Password login of a user without the identifier value');

            $user = $this->adminRequest('GET', '/users/' . $userId);
            $representation = $user['payload'];
            $representation['firstName'] = 'Updated';
            $update = $this->adminRequest('PUT', '/users/' . $userId, $representation);
            $this->expectStatus($update, 204, 'Admin API update of a user without the identifier value');
        } finally {
            $this->deleteByUsername($username);
        }
    }

    /**
     * A user cannot rewrite their identifier through the Account API, and the application keeps
     * resolving them as themselves.
     */
    public function checkNoImpersonation(string $attributeName, LocalUser $victim, LocalUser $attacker, string $password): void
    {
        $passwordDto = $this->passwordDtoFactory->buildPlain($password);
        $created = [];

        try {
            foreach ([$victim, $attacker] as $user) {
                $this->keycloakService->createUser(localUser: $user, passwordDto: $passwordDto);
                $created[] = $user;
            }

            $victimValue = $this->storedValue($victim, $attributeName);
            $attackerValue = $this->storedValue($attacker, $attributeName);

            $login = $this->tokenRequest($this->realm, [
                'grant_type' => 'password',
                'client_id' => self::PUBLIC_LOGIN_CLIENT,
                'username' => $attacker->getUsername(),
                'password' => $password,
            ]);
            $this->expectStatus($login, 200, 'Attacker login for the Account API');
            $accountToken = (string) $login['payload']['access_token'];

            $account = $this->request('GET', $this->realmUrl('/account'), $accountToken);
            $this->expectStatus($account, 200, 'Reading the attacker account');
            $representation = $account['payload'];
            unset($representation['userProfileMetadata']);

            // Positive control: the same call shape is accepted for a field users may edit, so a
            // refusal below means Keycloak protects the attribute, not that the request is broken.
            $control = $representation;
            $control['firstName'] = 'Attacker' . substr(md5($attacker->getUsername()), 0, 4);
            $this->expectStatus(
                $this->request('POST', $this->realmUrl('/account'), $accountToken, $control),
                204,
                'Account API update of the attacker first name (control)',
            );

            $representation = $control;
            $representation['attributes'][$attributeName] = [$victimValue];
            $rewrite = $this->request('POST', $this->realmUrl('/account'), $accountToken, $representation);

            $storedAfter = $this->storedValue($attacker, $attributeName);
            if ($storedAfter !== $attackerValue) {
                throw new LogicException(sprintf(
                    'The attacker rewrote "%s" through the Account API (HTTP %d): stored "%s", was "%s".',
                    $attributeName,
                    $rewrite['status'],
                    $storedAfter,
                    $attackerValue,
                ));
            }

            $appToken = $this->keycloakService->loginUser(user: $attacker, plainPassword: $password)
                ->getAccessToken()
                ->getRawToken();
            $me = $this->request('GET', self::PROTECTED_ME_ENDPOINT, $appToken);
            $this->expectStatus($me, 200, 'Protected endpoint with the attacker token');
            $resolved = $me['payload']['user_identifier'] ?? null;
            if ($resolved !== $attacker->getId()) {
                throw new LogicException(sprintf(
                    'The application resolved the attacker as "%s", expected "%s".',
                    is_scalar($resolved) ? (string) $resolved : 'nothing',
                    $attacker->getId(),
                ));
            }
        } finally {
            // By username through the admin API: a successful rewrite breaks lookup by identifier.
            foreach ($created as $user) {
                $this->deleteByUsername($user->getUsername());
            }
        }
    }

    private function deleteByUsername(string $username): void
    {
        $found = $this->adminRequest('GET', '/users?exact=true&username=' . rawurlencode($username));
        foreach ($found['payload'] as $user) {
            if (is_array($user) && is_string($user['id'] ?? null)) {
                $this->adminRequest('DELETE', '/users/' . $user['id']);
            }
        }
    }

    private function storedValue(LocalUser $user, string $attributeName): string
    {
        $found = $this->adminRequest('GET', '/users?exact=true&username=' . rawurlencode($user->getUsername()));
        $value = $found['payload'][0]['attributes'][$attributeName][0] ?? null;
        if (!is_string($value) || $value === '') {
            throw new LogicException(sprintf('User "%s" has no "%s" value.', $user->getUsername(), $attributeName));
        }

        return $value;
    }

    /**
     * @param array{status: int, payload: array<mixed>, headers: array<string, list<string>>} $response
     */
    private function expectStatus(array $response, int $expected, string $what): void
    {
        if ($response['status'] !== $expected) {
            throw new LogicException(sprintf(
                '%s: HTTP %d, expected %d. %s',
                $what,
                $response['status'],
                $expected,
                json_encode($response['payload'], JSON_THROW_ON_ERROR),
            ));
        }
    }

    /**
     * @return array{status: int, payload: array<mixed>, headers: array<string, list<string>>}
     */
    private function adminRequest(string $method, string $path, ?array $json = null): array
    {
        $token = $this->tokenRequest($this->clientRealm, [
            'grant_type' => 'client_credentials',
            'client_id' => $this->clientId,
            'client_secret' => $this->clientSecret,
        ]);
        $this->expectStatus($token, 200, 'Service account token');

        return $this->request(
            $method,
            rtrim($this->baseUrl, '/') . '/admin/realms/' . rawurlencode($this->realm) . $path,
            (string) $token['payload']['access_token'],
            $json,
        );
    }

    /**
     * @param array<string, string> $form
     *
     * @return array{status: int, payload: array<mixed>, headers: array<string, list<string>>}
     */
    private function tokenRequest(string $realm, array $form): array
    {
        return $this->send('POST', sprintf(
            '%s/realms/%s/protocol/openid-connect/token',
            rtrim($this->baseUrl, '/'),
            rawurlencode($realm),
        ), ['body' => $form]);
    }

    private function realmUrl(string $path): string
    {
        return rtrim($this->baseUrl, '/') . '/realms/' . rawurlencode($this->realm) . $path;
    }

    /**
     * @return array{status: int, payload: array<mixed>, headers: array<string, list<string>>}
     */
    private function request(string $method, string $url, string $bearer, ?array $json = null): array
    {
        $options = ['headers' => ['Authorization' => 'Bearer ' . $bearer]];
        if ($json !== null) {
            $options['json'] = $json;
        }

        return $this->send($method, $url, $options);
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array{status: int, payload: array<mixed>, headers: array<string, list<string>>}
     */
    private function send(string $method, string $url, array $options): array
    {
        $options['headers'] = ['Accept' => 'application/json', ...($options['headers'] ?? [])];
        $request = $this->httpClient->withHeaders($options['headers']);
        $response = match (true) {
            isset($options['json']) => $request->send($method, $url, ['json' => $options['json']]),
            isset($options['body']) => $request->asForm()->send($method, $url, ['form_params' => $options['body']]),
            default => $request->send($method, $url),
        };
        $body = $response->body();
        $payload = $body === '' ? [] : json_decode($body, true);

        return [
            'status' => $response->status(),
            'payload' => is_array($payload) ? $payload : ['body' => $body],
            // Lower-case names, as Symfony's HttpClient gives them.
            'headers' => array_change_key_case($response->headers(), CASE_LOWER),
        ];
    }
}
