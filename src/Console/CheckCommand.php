<?php

declare(strict_types=1);

namespace Apacheborys\LaravelKeycloakBridge\Console;

use Apacheborys\KeycloakBridgeCore\Config\BridgeConfig;
use Apacheborys\KeycloakBridgeCore\Config\UserEntityConfig;
use Apacheborys\KeycloakBridgeCore\Events\JobRunner;
use Apacheborys\KeycloakPhpClient\DTO\Request\Oidc\OidcTokenRequestDto;
use Apacheborys\KeycloakPhpClient\Http\KeycloakHttpClientInterface;
use Apacheborys\LaravelKeycloakBridge\KeycloakCache;
use Apacheborys\LaravelKeycloakBridge\UserEntityConfigs;
use Illuminate\Console\Command;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Throwable;

/**
 * Finds configuration errors before the first request does (TDD-005 §4.5.4), for deployments:
 *
 * - builds the configuration and every user entity configuration;
 * - reads each mapped property of the first row of each model, because Eloquent attribute names are only known
 *   at the first read;
 * - gets a client-credentials token, which checks the base URL, the realm, the client id and the secret;
 * - warns when the cache store is not shared between processes;
 * - warns when the catch-up and the reconcile have no lock (keycloak-cluster TDD-007).
 *
 * Exit 1 on any failure; a warning alone exits 0.
 */
final class CheckCommand extends Command
{
    /** @var string */
    protected $signature = 'keycloak:check';

    /** @var string */
    protected $description = 'Check the Keycloak configuration, mapped model properties and client credentials.';

    public function handle(Container $container): int
    {
        try {
            $config = $container->make(BridgeConfig::class);
            $entities = $container->make(UserEntityConfigs::class)->all;
        } catch (Throwable $exception) {
            $this->line(sprintf('<error>FAILED</error> configuration: %s', $exception->getMessage()));

            return self::FAILURE;
        }

        $this->line('<info>OK</info>     configuration');
        $failed = false;
        foreach ($entities as $entity) {
            $failed = !$this->checkModel($entity) || $failed;
        }

        $failed = !$this->checkCredentials($container, $config) || $failed;

        $cache = $container->make(KeycloakCache::class);
        if (!$cache->isShared()) {
            $this->line(sprintf(
                '<comment>WARNING</comment> cache store "%s" keeps nothing between processes: signing keys are '
                . 'fetched again on every request and events are not deduplicated. Use a shared store.',
                $cache->storeName(),
            ));
        }

        if (!$container->make(JobRunner::class)->hasLock()) {
            $this->line(sprintf(
                '<comment>WARNING</comment> cache store "%s" has no locks: %s',
                $cache->storeName(),
                sprintf(JobRunner::NO_LOCK_WARNING, 'keycloak:events:catch-up and keycloak:events:reconcile'),
            ));
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function checkModel(UserEntityConfig $entity): bool
    {
        $className = $entity->getClassName();
        if (!is_subclass_of($className, Model::class)) {
            $this->line(sprintf(
                '<info>OK</info>     %s (not an Eloquent model: properties checked at boot)',
                $className,
            ));

            return true;
        }

        try {
            $model = $className::query()->first();
            if (!$model instanceof Model) {
                $this->line(sprintf(
                    '<comment>SKIPPED</comment> %s: no row to read the mapped properties from',
                    $className,
                ));

                return true;
            }

            foreach ($entity->getAttributeConfigs() as $attribute) {
                $attribute->resolveValue($model);
            }
        } catch (Throwable $exception) {
            $this->line(sprintf('<error>FAILED</error> %s: %s', $className, $exception->getMessage()));

            return false;
        }

        $this->line(sprintf('<info>OK</info>     %s', $className));

        return true;
    }

    private function checkCredentials(Container $container, BridgeConfig $config): bool
    {
        try {
            $container->make(KeycloakHttpClientInterface::class)->requestOidcToken(
                OidcTokenRequestDto::forClientCredentials(
                    $config->clientRealm,
                    $config->clientId,
                    $config->clientSecret,
                ),
            );
        } catch (Throwable $exception) {
            $this->line(sprintf('<error>FAILED</error> client credentials: %s', $exception->getMessage()));

            return false;
        }

        $this->line(sprintf(
            '<info>OK</info>     client credentials (%s in realm %s)',
            $config->clientId,
            $config->clientRealm,
        ));

        return true;
    }
}
