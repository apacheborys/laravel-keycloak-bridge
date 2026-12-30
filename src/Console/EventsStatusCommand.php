<?php

declare(strict_types=1);

namespace Apacheborys\LaravelKeycloakBridge\Console;

use Apacheborys\KeycloakBridgeCore\Config\BridgeConfig;
use Apacheborys\KeycloakBridgeCore\Events\JobReport;
use Apacheborys\KeycloakBridgeCore\Events\JobRunner;
use DateTimeImmutable;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Says when the catch-up or the reconcile last succeeded, for monitoring (keycloak-cluster TDD-007 §4.3). Exit 1
 * when no run succeeded within --max-age. It reads only the cache, so it answers while Keycloak is down.
 */
final class EventsStatusCommand extends Command
{
    /** @var string */
    protected $signature = 'keycloak:events:status
        {--job=catch-up : catch-up or reconcile}
        {--realm= : Default: the job\'s realm (keycloak.events.catch_up.realm or reconcile.realm), else client_realm}
        {--max-age=30m : How old the last success may be: 90s, 30m, 2h, 7d}';

    /** @var string */
    protected $description = 'Say when the Keycloak catch-up or reconcile last succeeded; exit 1 if too long ago.';

    public function handle(JobRunner $runner, BridgeConfig $config): int
    {
        $job = $this->option('job');
        if ($job !== JobRunner::CATCH_UP && $job !== JobRunner::RECONCILE) {
            $this->components->error('--job must be catch-up or reconcile.');

            return self::INVALID;
        }

        $realm = $this->option('realm')
            ?? ($job === JobRunner::CATCH_UP ? $config->catchUpRealm : $config->reconcileRealm);
        $maxAge = $this->option('max-age');
        if (!is_string($realm) || $realm === '' || !is_string($maxAge)) {
            $this->components->error('--realm must be a name.');

            return self::INVALID;
        }

        try {
            $report = JobReport::for($runner->status($job, $realm), $job, $realm, new DateTimeImmutable(), $maxAge);
        } catch (InvalidArgumentException $exception) {
            $this->components->error($exception->getMessage());

            return self::INVALID;
        }

        foreach ($report->lines as $line) {
            $this->line($line);
        }

        return $report->healthy ? self::SUCCESS : self::FAILURE;
    }
}
