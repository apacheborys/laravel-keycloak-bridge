<?php

declare(strict_types=1);

namespace Apacheborys\LaravelKeycloakBridge\Console;

use Apacheborys\KeycloakBridgeCore\Migration\LegacyCredentialReport;
use Apacheborys\LaravelKeycloakBridge\UserEntityConfigs;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Counts the migrated users by the algorithm of their Keycloak password (keycloak-cluster TDD-010 §4.5). A legacy one
 * means the user has not logged in to Keycloak since the export. Exit 0 when none is left and every user was read:
 * then the legacy-hash provider can go.
 */
final class LegacyReportCommand extends Command
{
    /** @var string */
    protected $signature = 'keycloak:users:legacy-report
        {--class=* : A model class (repeatable). Default: every model in keycloak.user_entities}
        {--batch=100 : Users read at a time}
        {--list : Print each user still on a legacy hash}';

    /** @var string */
    protected $description = 'Count the migrated users still on a legacy password hash in Keycloak.';

    public function handle(LegacyCredentialReport $report, UserEntityConfigs $configs): int
    {
        try {
            $classes = MigrationInput::classes($this->option('class'), $configs);
            $batch = MigrationInput::required($this->option('batch'), '--batch');
        } catch (InvalidArgumentException $e) {
            $this->components->error($e->getMessage());

            return self::INVALID;
        }

        $onLegacy = $this->option('list') === true
            ? function (string $key, string $keycloakId, string $algorithm): void {
                $this->line(sprintf('  %s %s %s', $key, $keycloakId, $algorithm));
            }
        : null;
        $done = true;
        foreach ($classes as $className) {
            $this->line($className . ':');
            $result = $report->run($className, $batch, $onLegacy);
            $this->line('  ' . implode(', ', array_map(
                static fn(string $name, int $count): string => sprintf('%s %d', $name, $count),
                array_keys($result->toCounts()),
                $result->toCounts(),
            )));
            foreach ($result->byAlgorithm as $algorithm => $count) {
                $this->line(sprintf('  %s: %d', $algorithm, $count));
            }

            $done = $done && $result->isDone();
        }

        return $done ? self::SUCCESS : self::FAILURE;
    }
}
