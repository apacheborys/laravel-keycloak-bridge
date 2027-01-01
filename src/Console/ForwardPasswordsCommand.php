<?php

declare(strict_types=1);

namespace Apacheborys\LaravelKeycloakBridge\Console;

use Apacheborys\KeycloakBridgeCore\Events\JobRunner;
use Apacheborys\KeycloakBridgeCore\Migration\ForwardRunResult;
use Apacheborys\KeycloakBridgeCore\Migration\PasswordForwarder;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Sends the passwords the app changed to Keycloak (keycloak-cluster ADR 0020, TDD-010 §4.4). Schedule it every
 * minute. One run at a time, under the job lock: two runs could send an older password after a newer one. Exit 1
 * when a password was refused by Keycloak or given up.
 */
final class ForwardPasswordsCommand extends Command
{
    public const string JOB = 'password-forward';

    /** @var string */
    protected $signature = 'keycloak:passwords:forward
        {--limit=100 : Forwards sent at most in a run}';

    /** @var string */
    protected $description = 'Send the passwords the app changed to Keycloak.';

    public function handle(PasswordForwarder $forwarder, JobRunner $runner): int
    {
        try {
            $limit = MigrationInput::required($this->option('limit'), '--limit');
        } catch (InvalidArgumentException $e) {
            $this->components->error($e->getMessage());

            return self::INVALID;
        }

        if (!$runner->hasLock()) {
            $this->components->warn(sprintf(JobRunner::NO_LOCK_WARNING, self::JOB));
        }

        $result = new ForwardRunResult();
        $run = $runner->run(self::JOB, 'all', static function () use ($forwarder, $limit, &$result): array {
            $result = $forwarder->sendPending($limit);

            return $result->toCounts();
        });
        if (!$run->ran) {
            $this->line('Another run holds the lock; skipped.');

            return self::SUCCESS;
        }

        $this->line(implode(', ', array_map(
            static fn(string $name, int $count): string => sprintf('%s %d', $name, $count),
            array_keys($result->toCounts()),
            $result->toCounts(),
        )));

        return $result->rejected === 0 && $result->givenUp === 0 ? self::SUCCESS : self::FAILURE;
    }
}
