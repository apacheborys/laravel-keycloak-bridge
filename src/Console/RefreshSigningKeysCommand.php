<?php

declare(strict_types=1);

namespace Apacheborys\LaravelKeycloakBridge\Console;

use Apacheborys\KeycloakBridgeCore\SigningKeys\SigningKeyRefresher;
use Apacheborys\LaravelKeycloakBridge\KeycloakCache;
use Illuminate\Console\Command;

/**
 * Fetches the signing keys of the allowed issuers' realms into the shared cache, for the scheduler: the web
 * processes then find them there. As the Symfony bundle's `keycloak:signing-keys:refresh`.
 */
final class RefreshSigningKeysCommand extends Command
{
    /** @var string */
    protected $signature = 'keycloak:signing-keys:refresh
        {--realm=* : Realm to refresh (repeatable). Default: the realms of keycloak.security.allowed_issuers}';

    /** @var string */
    protected $description = "Fetch the Keycloak signing keys of the allowed issuers' realms into the cache.";

    public function handle(SigningKeyRefresher $refresher, KeycloakCache $cache): int
    {
        if (!$cache->isShared()) {
            $this->components->warn(sprintf(
                'The cache store "%s" is not shared between processes: this refresh does not reach the web '
                . 'processes. Set keycloak.cache_store to a shared store (redis, memcached, database).',
                $cache->storeName(),
            ));
        }

        $requested = OptionValues::strings($this->option('realm'));
        $realms = $requested !== [] ? $requested : $refresher->realms();
        if ($realms === []) {
            $this->components->error(
                'No realm to refresh: keycloak.security.allowed_issuers contains no ".../realms/{name}" issuer.',
            );

            return self::FAILURE;
        }

        $failed = false;
        foreach ($refresher->refresh($realms) as $realm => $failure) {
            if ($failure === null) {
                $this->line(sprintf('<info>OK</info>     %s', $realm));
                continue;
            }

            $failed = true;
            $this->line(sprintf('<error>FAILED</error> %s: %s', $realm, $failure->getMessage()));
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
