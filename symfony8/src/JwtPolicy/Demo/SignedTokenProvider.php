<?php

declare(strict_types=1);

namespace App\JwtPolicy\Demo;

use Apacheborys\KeycloakPhpClient\Http\KeycloakHttpClientFactory;
use Apacheborys\KeycloakPhpClient\Service\KeycloakJwtAcceptanceServiceInterface;
use Apacheborys\KeycloakPhpClient\Service\KeycloakJwtVerificationService;
use Apacheborys\KeycloakPhpClient\Service\KeycloakJwtVerificationServiceInterface;
use Apacheborys\KeycloakPhpClient\Service\KeycloakServiceFactory;
use Apacheborys\KeycloakPhpClient\ValueObject\KeycloakClientConfig;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use OpenSSLAsymmetricKey;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

/** An in-memory identity provider. Requests never leave this process. */
final class SignedTokenProvider implements ClientInterface
{
    public const string BASE_URL = 'https://jwt-demo.invalid';
    public const string ISSUER = self::BASE_URL . '/realms/trusted';
    public const string OTHER_ISSUER = self::BASE_URL . '/realms/other';

    private readonly OpenSSLAsymmetricKey $key;
    /** @var array<string, mixed> */
    private readonly array $jwk;

    public function __construct()
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        if (!$key instanceof OpenSSLAsymmetricKey) {
            throw new RuntimeException('Cannot generate the ephemeral RSA demo key.');
        }
        $csr = openssl_csr_new(['commonName' => 'jwt-demo.invalid'], $key, ['digest_alg' => 'sha256']);
        $certificate = $csr === false ? false : openssl_csr_sign($csr, null, $key, 1, ['digest_alg' => 'sha256']);
        $details = openssl_pkey_get_details($key);
        if ($certificate === false || $details === false || !openssl_x509_export($certificate, $pem)) {
            throw new RuntimeException('Cannot build the ephemeral signing certificate.');
        }
        $this->key = $key;
        $this->jwk = [
            'kty' => 'RSA', 'kid' => 'demo-key', 'use' => 'sig', 'alg' => 'RS256',
            'n' => self::encode($details['rsa']['n']),
            'e' => self::encode($details['rsa']['e']),
            'x5c' => [preg_replace('/-----BEGIN CERTIFICATE-----|-----END CERTIFICATE-----|\s+/', '', $pem)],
        ];
    }

    /** @return array{KeycloakJwtAcceptanceServiceInterface, KeycloakJwtVerificationServiceInterface} */
    public function services(): array
    {
        $factory = new Psr17Factory();
        $http = (new KeycloakHttpClientFactory())->create(
            new KeycloakClientConfig(self::BASE_URL, 'trusted', 'unused', 'unused'),
            $this,
            $factory,
            $factory,
        );

        return [
            (new KeycloakServiceFactory())->create($http, []),
            new KeycloakJwtVerificationService($http),
        ];
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        foreach ([self::ISSUER, self::OTHER_ISSUER] as $issuer) {
            $uri = (string) $request->getUri();
            if ($request->getMethod() === 'GET' && $uri === $issuer . '/.well-known/openid-configuration') {
                return $this->json(['issuer' => $issuer, 'jwks_uri' => $issuer . '/protocol/openid-connect/certs']);
            }
            if ($request->getMethod() === 'GET' && $uri === $issuer . '/protocol/openid-connect/certs') {
                return $this->json(['keys' => [$this->jwk]]);
            }
        }

        throw new RuntimeException('The offline provider received an unexpected request. No network request was made.');
    }

    /** @param array<string, mixed> $overrides */
    public function token(array $overrides = [], bool $omitAudience = false, bool $tamper = false): string
    {
        $payload = array_replace([
            'exp' => time() + 300, 'iat' => time() - 1,
            'jti' => 'b2610fb8-5362-4557-9fae-56f28ba55245',
            'iss' => self::ISSUER, 'aud' => 'orders-api',
            'sub' => 'ad58d505-567a-4349-9ec1-ff27ec872a26',
            'typ' => 'Bearer', 'azp' => 'frontend', 'acr' => '1',
            'realm_access' => ['roles' => ['ROLE_USER']],
            'resource_access' => ['account' => ['roles' => ['view-profile']]],
            'scope' => 'openid profile email', 'email_verified' => true,
            'preferred_username' => 'developer@example.test', 'external_user_id' => 'demo.developer',
        ], $overrides);
        if ($omitAudience) {
            unset($payload['aud']);
        }
        $header = self::encode(json_encode(['alg' => 'RS256', 'typ' => 'JWT', 'kid' => 'demo-key'], JSON_THROW_ON_ERROR));
        $encodedPayload = self::encode(json_encode($payload, JSON_THROW_ON_ERROR));
        if (!openssl_sign($header . '.' . $encodedPayload, $signature, $this->key, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('Cannot sign the demo token.');
        }
        if ($tamper) {
            $payload['preferred_username'] = 'edited-after-signing@example.test';
            $encodedPayload = self::encode(json_encode($payload, JSON_THROW_ON_ERROR));
        }

        return $header . '.' . $encodedPayload . '.' . self::encode($signature);
    }

    /** @param array<string, mixed> $data */
    private function json(array $data): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode($data, JSON_THROW_ON_ERROR));
    }

    private static function encode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
