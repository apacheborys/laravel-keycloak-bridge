<?php

declare(strict_types=1);

namespace Apacheborys\LaravelKeycloakBridge\Console;

use Apacheborys\KeycloakBridgeCore\Events\JobRunner;
use Apacheborys\KeycloakBridgeCore\Migration\MigrationOptions;
use Apacheborys\KeycloakBridgeCore\Migration\MigrationProgress;
use Apacheborys\KeycloakBridgeCore\Migration\MigrationReportWriter;
use Apacheborys\KeycloakBridgeCore\Migration\MigrationResult;
use Apacheborys\KeycloakBridgeCore\Migration\UserMigrator;
use Apacheborys\LaravelKeycloakBridge\UserEntityConfigs;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Moves the app's users into Keycloak (keycloak-cluster ADR 0019, TDD-010 §4.2): links those Keycloak has under the
 * local id, creates the others with their hash or with UPDATE_PASSWORD, and writes each `keycloak_id` back. A re-run
 * resumes. Exit 0 only when no user is a conflict or failed.
 */
final class MigrateUsersCommand extends Command
{
    /** @var string */
    protected $signature = 'keycloak:users:migrate
        {--class=* : A model class (repeatable). Default: every model in keycloak.user_entities}
        {--batch=100 : Users read at a time (1 to 1000)}
        {--limit= : Stop after this many users of each model}
        {--dry-run : Look up and report, write nothing}
        {--after= : Start after this key (skip reported conflicts)}
        {--verify : Also read back the users that have a keycloak_id}
        {--report= : Write one line per user to this .jsonl or .csv}
        {--refuse-without-hash : Refuse a user without a bcrypt or argon2 hash, instead of UPDATE_PASSWORD}
        {--concurrency=1 : Requests at a time: only 1 for now}';

    /** @var string */
    protected $description = "Move the app's users into Keycloak.";

    public function handle(UserMigrator $migrator, UserEntityConfigs $configs, JobRunner $runner): int
    {
        if ($this->option('concurrency') !== '1') {
            $this->components->error('--concurrency: only 1. More needs an asynchronous HTTP client, which the '
                . 'Keycloak client does not use yet.');

            return self::INVALID;
        }

        try {
            $batch = MigrationInput::required($this->option('batch'), '--batch');
            $limit = MigrationInput::integer($this->option('limit'), '--limit');
            $after = $this->option('after');
            $options = array_map(fn(string $className): MigrationOptions => new MigrationOptions(
                $className,
                $batch,
                $limit,
                $this->option('dry-run') === true,
                is_string($after) && $after !== '' ? $after : null,
                $this->option('verify') === true,
                $this->option('refuse-without-hash') === true,
            ), MigrationInput::classes($this->option('class'), $configs));
        } catch (InvalidArgumentException $e) {
            $this->components->error($e->getMessage());

            return self::INVALID;
        }

        $writer = null;
        $path = $this->option('report');
        if (is_string($path) && $path !== '') {
            $stream = @fopen($path, 'w');
            if ($stream === false) {
                $this->components->error(sprintf('--report: %s cannot be written.', $path));

                return self::FAILURE;
            }

            $writer = MigrationReportWriter::open($stream, MigrationReportWriter::formatOf($path));
        }

        if (!$runner->hasLock()) {
            $this->components->warn(sprintf(JobRunner::NO_LOCK_WARNING, JobRunner::MIGRATION));
        }

        $clean = true;
        foreach ($options as $option) {
            $this->line(sprintf('%s%s:', $option->className, $option->dryRun ? ' (dry run)' : ''));
            $report = $migrator->run(
                $option,
                $writer === null ? null : static function (MigrationResult $result) use ($writer): void {
                    $writer->write($result);
                },
                function (MigrationProgress $progress): void {
                    $this->line('  ' . $progress->line());
                },
            );
            if ($report === null) {
                $this->line('  Another migration of the model is running: skipped.');
                $clean = false;

                continue;
            }

            $this->line('  ' . $report->summary());
            $clean = $clean && $report->isClean();
        }

        return $clean ? self::SUCCESS : self::FAILURE;
    }
}
