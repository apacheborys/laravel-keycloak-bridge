<?php

declare(strict_types=1);

namespace Apacheborys\LaravelKeycloakBridge\Console;

use Apacheborys\KeycloakBridgeCore\Events\EventsCatchUp;
use Apacheborys\KeycloakPhpClient\Event\EventFeedCursor;
use Apacheborys\KeycloakPhpClient\Event\EventFeedUnsupportedException;
use Apacheborys\LaravelKeycloakBridge\Config\BridgeConfig;
use DateTimeImmutable;
use Exception;
use Illuminate\Console\Command;

/**
 * Reads the realm's stored events from the cursor on and dispatches them, as the Symfony bundle's
 * `keycloak:events:catch-up`. Registered when keycloak.events.catch_up.enabled is true.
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

    public function handle(EventsCatchUp $catchUp, BridgeConfig $config): int
    {
        $realm = $this->option('realm') ?? $config->catchUpRealm;
        $maxPages = $this->option('max-pages');
        if (!is_string($realm) || $realm === '' || !is_string($maxPages) || preg_match('/^\d+$/D', $maxPages) !== 1) {
            $this->components->error('--realm must be a name and --max-pages a whole number.');

            return self::INVALID;
        }

        $cursor = $catchUp->storedCursor($realm) ?? $this->startingPoint($realm);
        if ($cursor === null) {
            return self::FAILURE;
        }

        try {
            $result = $catchUp->run($realm, $cursor, (int) $maxPages);
        } catch (EventFeedUnsupportedException $exception) {
            $this->components->error($exception->getMessage() . ' Run keycloak:events:reconcile instead.');

            return self::FAILURE;
        }

        $this->line(sprintf(
            'Realm %s: %d dispatched, %d duplicates, cursor at %s.',
            $realm,
            $result->getDispatched(),
            $result->getDuplicates(),
            new DateTimeImmutable('@' . intdiv($result->getCursor()->getTimeMs(), 1000))->format(DATE_ATOM),
        ));

        return self::SUCCESS;
    }

    private function startingPoint(string $realm): ?EventFeedCursor
    {
        if ($this->option('from-start') === true) {
            return EventFeedCursor::fromTheStart();
        }

        $since = $this->option('since');
        if (!is_string($since) || $since === '') {
            $this->components->error(sprintf(
                'No cursor is stored for realm %s. Run once with --since=now (or a date) or --from-start. '
                . 'If a cursor was stored before, its store was emptied: run keycloak:events:reconcile too.',
                $realm,
            ));

            return null;
        }

        try {
            return EventFeedCursor::since(new DateTimeImmutable($since));
        } catch (Exception) {
            $this->components->error(sprintf('--since: "%s" is not a date.', $since));

            return null;
        }
    }
}
