<?php

declare(strict_types=1);

namespace Apacheborys\LaravelKeycloakBridge\Console;

use Apacheborys\KeycloakBridgeCore\Assembly\BridgeServices;
use Apacheborys\KeycloakBridgeCore\Migration\MigrationOptions;
use Apacheborys\KeycloakBridgeCore\Migration\MigrationPreflight;
use Apacheborys\KeycloakBridgeCore\Migration\MigrationReport;
use Apacheborys\KeycloakBridgeCore\Migration\UserMigrator;
use Apacheborys\LaravelKeycloakBridge\UserEntityConfigs;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * The checks before a migration writes anything (keycloak-cluster TDD-010 §4.6): Keycloak readable, the local id
 * attribute declared, a clean dry run of the first batch. The legacy-hash provider and the realm's flags are checked
 * by hand, as the runbook says.
 */
final class MigrationPreflightCommand extends Command
{
    /** @var string */
    protected $signature = 'keycloak:migration:preflight
        {--class=* : A model class (repeatable). Default: every model in keycloak.user_entities}
        {--batch=100 : Users in the dry run, at most 1000}';

    /** @var string */
    protected $description = 'Check everything a migration needs, writing nothing.';

    public function handle(BridgeServices $services, UserMigrator $migrator, UserEntityConfigs $configs): int
    {
        try {
            $classes = MigrationInput::classes($this->option('class'), $configs);
            $batch = min(
                MigrationInput::required($this->option('batch'), '--batch'),
                MigrationOptions::MAX_BATCH,
            );
        } catch (InvalidArgumentException $e) {
            $this->components->error($e->getMessage());

            return self::INVALID;
        }

        $passed = true;
        foreach ($classes as $className) {
            $this->line($className . ':');
            $checks = $services->migrationPreflight($className)->run(
                static fn(): ?MigrationReport => $migrator->run(
                    new MigrationOptions($className, $batch, $batch, dryRun: true),
                ),
            );
            foreach ($checks as $check) {
                $this->line('  ' . $check->line());
            }

            $passed = $passed && MigrationPreflight::passed($checks);
        }

        $this->line("Check by hand: the legacy-hash provider and its self-test, and the realm's duplicate emails "
            . 'and brute-force settings.');

        return $passed ? self::SUCCESS : self::FAILURE;
    }
}
