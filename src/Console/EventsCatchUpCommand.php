<?php

declare(strict_types=1);

namespace Apacheborys\LaravelKeycloakBridge\Console;

use Apacheborys\KeycloakBridgeCore\Config\BridgeConfig;
use Apacheborys\KeycloakBridgeCore\Events\EventsCatchUp;
use Apacheborys\KeycloakBridgeCore\Events\JobRunner;
use Apacheborys\KeycloakPhpClient\Event\EventFeedCursor;
use Apacheborys\KeycloakPhpClient\Event\EventFeedUnsupportedException;
use DateTimeImmutable;
use Exception;
use Illuminate\Console\Command;

/**
 * Reads the realm's stored events from the cursor on and dispatches them, as the Symfony bundle's
 * `keycloak:events:catch-up`. Runs through the core's JobRunner (keycloak-cluster TDD-007): one run per realm at a
 * time when the cache store has locks, and the outcome kept for `keycloak:events:status`. The cursor is read under
 * the lock, so two runs never start from the same one.
 */
final class EventsCatchUpCommand extends Command
{
    /** @var string */
    protected $signature = 'keycloak:events:catch-up
        {--realm= : The realm to read. Default: keycloak.events.catch_up.realm, else client_realm}
        {--since= : Where to start when no cursor is stored, for example "now" or "2026-12-20T00:00:00Z"}
        {--from-start : Start from the oldest stored event when no cursor is stored}
        {--max-pages=0 : Stop after this many reads (0: all)}';

    /** @var string */
    protected $description = 'Dispatch the Keycloak events stored since the last run.';

    public function handle(EventsCatchUp $catchUp, JobRunner $runner, BridgeConfig $config): int
    {
        $realm = $this->option('realm') ?? $config->catchUpRealm;
        $maxPages = $this->option('max-pages');
        if (!is_string($realm) || $realm === '' || !is_string($maxPages) || preg_match('/^\d+$/D', $maxPages) !== 1) {
            $this->components->error('--realm must be a name and --max-pages a whole number.');

            return self::INVALID;
        }

        if (!$runner->hasLock()) {
            $this->components->warn(sprintf(JobRunner::NO_LOCK_WARNING, JobRunner::CATCH_UP));
        }

        try {
            $run = $runner->run(JobRunner::CATCH_UP, $realm, function () use ($catchUp, $realm, $maxPages): array {
                $cursor = $catchUp->storedCursor($realm) ?? $this->startingPoint($realm);
                $result = $catchUp->run($realm, $cursor, (int) $maxPages);
                $this->line(sprintf(
                    'Realm %s: %d dispatched, %d duplicates, cursor at %s.',
                    $realm,
                    $result->getDispatched(),
                    $result->getDuplicates(),
                    new DateTimeImmutable('@' . intdiv($result->getCursor()->getTimeMs(), 1000))->format(DATE_ATOM),
                ));

                return $result->toCounts();
            });
        } catch (EventFeedUnsupportedException $exception) {
            $this->components->error($exception->getMessage() . ' Run keycloak:events:reconcile instead.');

            return self::FAILURE;
        } catch (NoStartingPoint $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        if (!$run->ran) {
            $this->line(sprintf(JobRunner::BUSY_MESSAGE, $realm));
        }

        return self::SUCCESS;
    }

    /**
     * @throws NoStartingPoint recorded by the runner as a failure, so that the status command reports it
     */
    private function startingPoint(string $realm): EventFeedCursor
    {
        if ($this->option('from-start') === true) {
            return EventFeedCursor::fromTheStart();
        }

        $since = $this->option('since');
        if (!is_string($since) || $since === '') {
            throw new NoStartingPoint(sprintf(
                'No cursor is stored for realm %s. Run once with --since=now (or a date) or --from-start. '
                . 'If a cursor was stored before, its store was emptied: run keycloak:events:reconcile too.',
                $realm,
            ));
        }

        try {
            return EventFeedCursor::since(new DateTimeImmutable($since));
        } catch (Exception $e) {
            throw new NoStartingPoint(sprintf('--since: "%s" is not a date.', $since), previous: $e);
        }
    }
}
