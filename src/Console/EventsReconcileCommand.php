<?php

declare(strict_types=1);

namespace Apacheborys\LaravelKeycloakBridge\Console;

use Apacheborys\KeycloakBridgeCore\Config\BridgeConfig;
use Apacheborys\KeycloakBridgeCore\Events\EventsReconciler;
use Apacheborys\KeycloakBridgeCore\Events\JobRunner;
use DateTimeImmutable;
use Exception;
use Illuminate\Console\Command;

/**
 * Dispatches KeycloakUserReconciled for every Keycloak user of the realm, and KeycloakUserMissing for every
 * `keycloak_id` of a configured model that Keycloak no longer has, as the Symfony bundle's
 * `keycloak:events:reconcile`. Registered when keycloak.events.enabled is true.
 */
final class EventsReconcileCommand extends Command
{
    /** @var string */
    protected $signature = 'keycloak:events:reconcile
        {--realm= : The realm to reconcile. Default: keycloak.events.reconcile.realm, else client_realm}
        {--since= : Only users created at or after this date (missing users are still reported)}';

    /** @var string */
    protected $description = 'Dispatch an event for every Keycloak user and for every local user missing there.';

    public function handle(EventsReconciler $reconciler, JobRunner $runner, BridgeConfig $config): int
    {
        $realm = $this->option('realm') ?? $config->reconcileRealm;
        if (!is_string($realm) || $realm === '') {
            $this->components->error('--realm must be a name.');

            return self::INVALID;
        }

        $since = null;
        $sinceOption = $this->option('since');
        if (is_string($sinceOption) && $sinceOption !== '') {
            try {
                $since = new DateTimeImmutable($sinceOption);
            } catch (Exception) {
                $this->components->error(sprintf('--since: "%s" is not a date.', $sinceOption));

                return self::FAILURE;
            }
        }

        if (!$runner->hasLock()) {
            $this->components->warn(sprintf(JobRunner::NO_LOCK_WARNING, JobRunner::RECONCILE));
        }

        $run = $runner->run(JobRunner::RECONCILE, $realm, function () use ($reconciler, $realm, $since): array {
            $result = $reconciler->run($realm, $since);
            $this->line(sprintf(
                'Realm %s: %d users reconciled, %d local users missing in Keycloak%s.',
                $realm,
                $result->getReconciled(),
                $result->getMissing(),
                $result->areLocalUsersChecked() ? '' : ' (no LocalUserIterator configured)',
            ));

            return $result->toCounts();
        });
        if (!$run->ran) {
            $this->line(sprintf(JobRunner::BUSY_MESSAGE, $realm));
        }

        return self::SUCCESS;
    }
}
