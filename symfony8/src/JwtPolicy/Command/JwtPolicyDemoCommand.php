<?php

declare(strict_types=1);

namespace App\JwtPolicy\Command;

use Apacheborys\KeycloakPhpClient\Service\KeycloakJwtAcceptanceServiceInterface;
use Apacheborys\SymfonyKeycloakBridgeBundle\Model\UserEntityConfig;
use Apacheborys\SymfonyKeycloakBridgeBundle\Security\KeycloakJwtAuthenticator;
use Apacheborys\SymfonyKeycloakBridgeBundle\Service\Internal\CallsignValuePrefixer;
use Apacheborys\KeycloakPhpClient\Entity\KeycloakUser;
use App\JwtPolicy\Demo\SignedTokenProvider;
use App\JwtPolicy\PolicyEvaluator;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Throwable;

#[AsCommand(name: 'keycloak:jwt-policy:demo', description: 'Demonstrate exact iss/aud acceptance and azp using signed JWTs, or check a real token')]
final class JwtPolicyDemoCommand extends Command
{
    /**
     * @param list<string> $configuredIssuers
     * @param list<string> $configuredAudiences
     * @param iterable<UserEntityConfig> $userEntityConfigs
     */
    public function __construct(
        private readonly PolicyEvaluator $evaluator,
        private readonly KeycloakJwtAcceptanceServiceInterface $acceptance,
        #[Autowire('%keycloak.allowed_issuers%')]
        private readonly array $configuredIssuers,
        #[Autowire('%keycloak.allowed_audiences%')]
        private readonly array $configuredAudiences,
        #[AutowireIterator('keycloak.user_entity_config')]
        private readonly iterable $userEntityConfigs,
        private readonly CallsignValuePrefixer $callsignValuePrefixer,
        private readonly LoggerInterface $logger,
        #[Autowire('%env(bool:KEYCLOAK_BRIDGE_EXPOSE_INFRASTRUCTURE_FAILURE_STATUS)%')]
        private readonly bool $exposeInfrastructureFailureStatus,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('single', null, InputOption::VALUE_NONE, 'Run one configurable signed-token example instead of the matrix')
            ->addOption('issuer', null, InputOption::VALUE_REQUIRED, 'iss in the demo JWT', SignedTokenProvider::ISSUER)
            ->addOption('audience', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'aud in the demo JWT; repeat for an array')
            ->addOption('audience-array', null, InputOption::VALUE_NONE, 'Encode even one audience as a JSON array')
            ->addOption('no-audience', null, InputOption::VALUE_NONE, 'Omit aud from the demo JWT')
            ->addOption('azp', null, InputOption::VALUE_REQUIRED, 'Requesting client in the demo JWT', 'frontend')
            ->addOption('allow-issuer', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Application trusted issuer; repeat for multiple issuers')
            ->addOption('allow-audience', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Application accepted API audience; repeat for multiple audiences')
            ->addOption('tamper', null, InputOption::VALUE_NONE, 'Edit a demo payload after signing; verification must fail')
            ->addOption('token-file', null, InputOption::VALUE_REQUIRED, 'Read a real JWT from a file, or - for stdin; use configured Keycloak/JWKS')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Output only the safe JSON report (never the raw token)')
            ->setHelp(<<<'HELP'
No options: run an offline matrix with ephemeral RSA-signed JWTs and real client/bundle
verification. The discovery/JWKS transport stays in memory; Keycloak and PostgreSQL
are never contacted. A matrix run succeeds only if all expected outcomes match.

--single (or claim/policy options): mint one demo JWT and show its acceptance.
--token-file=PATH or --token-file=-: verify your own token against configured Keycloak.
In real-token mode only --allow-issuer/--allow-audience may override the YAML policy.
Overrides affect this process only, not the firewall configuration.

Single/real-token mode exits 0 on client acceptance AND Symfony authentication,
1 on rejection, and 2 on invalid input/configuration. azp never substitutes for aud.
HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        try {
            $real = $input->getOption('token-file') !== null;
            $single = $real || $input->getOption('single') || $input->hasParameterOption([
                '--issuer', '--audience', '--audience-array', '--no-audience', '--azp', '--tamper',
                '--allow-issuer', '--allow-audience',
            ]);
            $provider = $real ? null : new SignedTokenProvider();
            [$acceptance, $technical] = $provider?->services() ?? [$this->acceptance, null];
            $issuers = $input->getOption('allow-issuer') ?: ($real ? $this->configuredIssuers : [SignedTokenProvider::ISSUER]);
            $audiences = $input->getOption('allow-audience') ?: ($real ? $this->configuredAudiences : ['orders-api']);
            if ($real && $input->hasParameterOption(['--issuer', '--audience', '--audience-array', '--no-audience', '--azp', '--tamper'])) {
                throw new InvalidArgumentException('Real tokens cannot be edited; use only policy overrides with --token-file.');
            }
            $tokenAudiences = $input->getOption('audience') ?: ['orders-api'];
            $audClaim = count($tokenAudiences) === 1 && !$input->getOption('audience-array')
                ? $tokenAudiences[0] : $tokenAudiences;
            $scenarios = $single ? [[
                'name' => $real ? 'Real token' : 'Custom example',
                'claims' => ['iss' => $input->getOption('issuer'), 'aud' => $audClaim, 'azp' => $input->getOption('azp')],
                'issuers' => $issuers, 'audiences' => $audiences,
                'omit_aud' => (bool) $input->getOption('no-audience'), 'tamper' => (bool) $input->getOption('tamper'),
            ]] : $this->matrix();
            $results = [];
            $passed = true;
            foreach ($scenarios as $scenario) {
                $token = $real ? $this->readToken((string) $input->getOption('token-file')) : $provider->token(
                    $scenario['claims'],
                    $scenario['omit_aud'] ?? false,
                    $scenario['tamper'] ?? false,
                );
                $authenticator = new KeycloakJwtAuthenticator(
                    jwtAcceptanceService: $acceptance,
                    allowedIssuers: $scenario['issuers'],
                    allowedAudiences: $scenario['audiences'],
                    userEntityConfigs: $real ? $this->userEntityConfigs : [new UserEntityConfig('trusted', KeycloakUser::class)],
                    callsignValuePrefixer: $real ? $this->callsignValuePrefixer : new CallsignValuePrefixer('demo'),
                    logger: $real ? $this->logger : null,
                    exposeInfrastructureFailureStatus: $this->exposeInfrastructureFailureStatus,
                );
                $technicalValid = $technical?->verifyJwt($token);
                $result = $this->evaluator->evaluate($token, $scenario['issuers'], $scenario['audiences'], $acceptance, $authenticator);
                $ok = $single ? $result['accepted'] && $result['http'] === 200 : (
                    $result['accepted'] === $scenario['expected']
                    && $result['http'] === ($scenario['expected'] ? 200 : 401)
                    && $technicalValid === $scenario['technical']
                );
                $passed = $passed && $ok;
                $results[] = [
                    'scenario' => $scenario['name'], ...$this->claimsForDisplay($token),
                    'allowed_issuers' => $scenario['issuers'], 'allowed_audiences' => $scenario['audiences'],
                    'technical_valid' => $technicalValid, ...$result,
                    'expected_accepted' => $scenario['expected'] ?? null, 'pass' => $ok,
                ];
            }
            if ($input->getOption('json')) {
                $output->writeln(json_encode(['mode' => $real ? 'real-token' : 'offline-signed', 'matrix' => !$single, 'passed' => $passed, 'scenarios' => $results], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), OutputInterface::OUTPUT_RAW);
            } else {
                $this->render($io, $results, $real, !$single, $passed);
            }

            return $passed ? Command::SUCCESS : Command::FAILURE;
        } catch (Throwable $exception) {
            // Deliberately omit exception messages: parsers may include token content in them.
            $message = $exception instanceof InvalidArgumentException ? $exception->getMessage()
                : 'Cannot run the JWT demo. Check dependencies, token format, policy configuration and Keycloak connectivity.';
            if ($input->getOption('json')) {
                $output->writeln(json_encode(['error' => $message], JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
            } else {
                $io->error($message);
            }

            return Command::INVALID;
        }
    }

    /** @return list<array<string, mixed>> */
    private function matrix(): array
    {
        $base = ['claims' => [], 'issuers' => [SignedTokenProvider::ISSUER], 'audiences' => ['orders-api'], 'expected' => true, 'technical' => true];

        return [
            ['name' => 'aud string; frontend calls orders API', ...$base],
            ['name' => 'aud array with matching API', ...$base, 'claims' => ['aud' => ['account', 'orders-api']]],
            ['name' => 'one-element aud array', ...$base, 'claims' => ['aud' => ['orders-api']]],
            ['name' => 'different azp, same receiving API', ...$base, 'claims' => ['azp' => 'batch-client']],
            ['name' => 'azp cannot replace wrong aud', ...$base, 'claims' => ['aud' => 'account', 'azp' => 'orders-api'], 'expected' => false],
            ['name' => 'azp cannot replace missing aud', ...$base, 'claims' => ['azp' => 'orders-api'], 'omit_aud' => true, 'expected' => false, 'technical' => false],
            ['name' => 'same host, untrusted realm', ...$base, 'claims' => ['iss' => SignedTokenProvider::OTHER_ISSUER], 'expected' => false],
            ['name' => 'explicitly allow a second realm', ...$base, 'claims' => ['iss' => SignedTokenProvider::OTHER_ISSUER], 'issuers' => [SignedTokenProvider::ISSUER, SignedTokenProvider::OTHER_ISSUER]],
            ['name' => 'multiple configured API audiences', ...$base, 'audiences' => ['billing-api', 'orders-api']],
            ['name' => 'aud is case-sensitive', ...$base, 'claims' => ['aud' => 'Orders-API'], 'expected' => false],
            ['name' => 'issuer slash is significant', ...$base, 'issuers' => [SignedTokenProvider::ISSUER . '/'], 'expected' => false],
            ['name' => 'edited payload breaks signature', ...$base, 'tamper' => true, 'expected' => false, 'technical' => false],
        ];
    }

    private function readToken(string $path): string
    {
        if ($path !== '-' && (str_contains($path, '://') || !is_file($path) || !is_readable($path))) {
            throw new InvalidArgumentException('Use a readable local JWT file or - for stdin; stream wrappers are not supported.');
        }
        $raw = @file_get_contents($path === '-' ? 'php://stdin' : $path, false, null, 0, 1048577);
        if ($raw === false || strlen($raw) > 1048576 || trim($raw) === '') {
            throw new InvalidArgumentException('Provide a readable JWT file or stdin, non-empty and at most 1 MiB.');
        }

        return trim($raw);
    }

    /** @return array{claims: array<string, mixed>, invalid_claim_types: array<string, string>} */
    private function claimsForDisplay(string $token): array
    {
        $parts = explode('.', $token);
        $payload = json_decode(base64_decode(strtr($parts[1] ?? '', '-_', '+/')) ?: '');
        $claims = [];
        $invalidTypes = [];
        if ($payload instanceof \stdClass) {
            foreach (['iss', 'aud', 'azp'] as $name) {
                if (!property_exists($payload, $name)) {
                    continue;
                }
                $value = $payload->{$name};
                if (is_string($value)) {
                    $claims[$name] = $value;
                } elseif ($name === 'aud' && is_array($value) && array_all($value, static fn (mixed $entry): bool => is_string($entry))) {
                    $claims[$name] = $value;
                } else {
                    // Preserve JSON object/array distinctions and never echo arbitrary nested data.
                    $invalidTypes[$name] = is_object($value) ? 'object' : get_debug_type($value);
                }
            }
        }

        return ['claims' => $claims, 'invalid_claim_types' => $invalidTypes];
    }

    /** @param list<array<string, mixed>> $results */
    private function render(SymfonyStyle $io, array $results, bool $real, bool $matrix, bool $passed): void
    {
        $io->title('JWT acceptance: iss / aud / azp');
        $io->text($real ? 'Real token: configured Keycloak discovery/JWKS; raw JWT is never printed.'
            : 'OFFLINE: ephemeral RSA-signed JWTs, real cryptographic verification, in-memory discovery/JWKS. No database or Keycloak changes.');
        $io->text(['iss = trusted issuer + realm', 'aud = receiving API/resource', 'azp = requesting client; it never substitutes for aud']);
        $io->writeln('A = ' . SignedTokenProvider::ISSUER);
        $io->writeln('B = ' . SignedTokenProvider::OTHER_ISSUER);
        $rows = [];
        foreach ($results as $result) {
            $short = static fn (mixed $value): string => str_replace([SignedTokenProvider::ISSUER, SignedTokenProvider::OTHER_ISSUER], ['A', 'B'], json_encode($value, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            $claim = static fn (string $name): mixed => isset($result['invalid_claim_types'][$name])
                ? '(invalid type: ' . $result['invalid_claim_types'][$name] . ')'
                : ($result['claims'][$name] ?? '(missing)');
            $rows[] = array_map(static fn (string $cell): string => OutputFormatter::escape($cell), [
                $result['scenario'], $short($claim('iss')),
                $short($claim('aud')), $short($claim('azp')),
                $short($result['allowed_issuers']), $short($result['allowed_audiences']),
                $result['technical_valid'] === null ? 'not run separately' : ($result['technical_valid'] ? 'VALID' : 'INVALID'),
                ($result['accepted'] ? 'ACCEPT' : 'REJECT') . ' / ' . $result['http'],
            ]);
        }
        $io->table(['scenario', 'iss', 'aud (JWT)', 'azp', 'allowed iss', 'allowed aud', 'technical', 'client / Symfony'], $rows);
        foreach ($results as $result) {
            if ($result['reason'] !== 'accepted') {
                $io->writeln(OutputFormatter::escape($result['scenario'] . ': ' . $result['reason']));
            }
        }
        $io->section('Application configuration (YAML)');
        $io->writeln("keycloak_bridge:\n  security:");
        // Print the effective policy for a custom/live example; the matrix uses A + orders-api as baseline.
        $io->writeln('    allowed_issuers: ' . OutputFormatter::escape(json_encode($results[0]['allowed_issuers'], JSON_UNESCAPED_SLASHES)));
        $io->writeln('    allowed_audiences: ' . OutputFormatter::escape(json_encode($results[0]['allowed_audiences'])));
        $io->text('Client call: $keycloak->verifyJwt($jwt, $allowedIssuers, $allowedAudiences);');
        $io->text('No allowed_azp setting: client_id/azp and API audience are different concepts. CLI policy overrides do not change the running firewall.');
        if ($passed) {
            $io->success($matrix ? sprintf('All %d expected outcomes match, including expected rejections.', count($results)) : 'Token accepted by the client and Symfony authenticator.');
        } else {
            $io->error($matrix ? 'Unexpected matrix result.' : 'Token rejected. Read the policy, claims and reason above.');
        }
    }
}
