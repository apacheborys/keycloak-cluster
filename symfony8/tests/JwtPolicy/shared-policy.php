<?php

declare(strict_types=1);

use Apacheborys\SymfonyKeycloakBridgeBundle\Security\KeycloakJwtAuthenticator;
use App\Controller\KeycloakJwtDebugController;
use App\JwtPolicy\Command\JwtPolicyDemoCommand;
use App\Kernel;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;

if (
    getenv('DATABASE_URL') !== 'postgresql://jwt_policy_test:no_access@127.0.0.1:1/jwt_policy_test?serverVersion=15'
    || getenv('KEYCLOAK_BRIDGE_BASE_URL') !== 'https://unused.invalid'
) {
    throw new RuntimeException('Run scripts/test-jwt-policy-demo.py with the dedicated inaccessible test database and Keycloak URL.');
}

require dirname(__DIR__, 2) . '/vendor/autoload.php';

final class SharedPolicyKernel extends Kernel
{
    public const array ISSUERS = ['https://first.invalid/realms/test', 'https://second.invalid/realms/test'];
    public const array AUDIENCES = ['orders-api', 'billing-api'];

    public function getProjectDir(): string
    {
        return dirname(__DIR__, 2);
    }

    public function getCacheDir(): string
    {
        return $this->getProjectDir() . '/var/cache/shared_policy_test';
    }

    public function registerContainerConfiguration(LoaderInterface $loader): void
    {
        parent::registerContainerConfiguration($loader);
        $loader->load(static function (ContainerBuilder $container): void {
            $container->setParameter('keycloak.allowed_issuers', self::ISSUERS);
            $container->setParameter('keycloak.allowed_audiences', self::AUDIENCES);
        });
    }

    protected function build(ContainerBuilder $container): void
    {
        parent::build($container);
        $container->addCompilerPass(new class implements CompilerPassInterface {
            public function process(ContainerBuilder $container): void
            {
                foreach ([KeycloakJwtAuthenticator::class, KeycloakJwtDebugController::class, JwtPolicyDemoCommand::class] as $id) {
                    $container->getDefinition($id)->setPublic(true);
                }
            }
        }, PassConfig::TYPE_BEFORE_REMOVING);
    }
}

$kernel = new SharedPolicyKernel('test', true);
try {
    $kernel->boot();
    $container = $kernel->getContainer();
    $services = [
        // Since bundle 0.7 the acceptance policy is held by the core's JwtRequestAuthenticator inside it.
        [(new ReflectionProperty(KeycloakJwtAuthenticator::class, 'authenticator'))->getValue(
            $container->get(KeycloakJwtAuthenticator::class),
        ), 'allowedIssuers', 'allowedAudiences'],
        [$container->get(KeycloakJwtDebugController::class), 'allowedIssuers', 'allowedAudiences'],
        [$container->get(JwtPolicyDemoCommand::class), 'configuredIssuers', 'configuredAudiences'],
    ];
    foreach ($services as [$service, $issuerProperty, $audienceProperty]) {
        if ((new ReflectionProperty($service, $issuerProperty))->getValue($service) !== SharedPolicyKernel::ISSUERS) {
            throw new RuntimeException($service::class . ' received a different issuer policy.');
        }
        if ((new ReflectionProperty($service, $audienceProperty))->getValue($service) !== SharedPolicyKernel::AUDIENCES) {
            throw new RuntimeException($service::class . ' received a different audience policy.');
        }
    }
    foreach ([$container->get(KeycloakJwtAuthenticator::class), $services[2][0]] as $service) {
        if ((new ReflectionProperty($service, 'exposeInfrastructureFailureStatus'))->getValue($service) !== false) {
            throw new RuntimeException($service::class . ' ignored the configured failure-status policy.');
        }
    }
    echo json_encode(['shared_policy' => true, 'failure_status_policy' => false], JSON_THROW_ON_ERROR), PHP_EOL;
} finally {
    $kernel->shutdown();
}
