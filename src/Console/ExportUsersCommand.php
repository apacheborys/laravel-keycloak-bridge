<?php

declare(strict_types=1);

namespace Apacheborys\LaravelKeycloakBridge\Console;

use Illuminate\Console\Command;

/**
 * The 0.3 name of `keycloak:users:migrate`, kept for one minor version (keycloak-cluster TDD-010 §4.2). It refuses a
 * user without a bcrypt or argon2 hash, as it did. Deprecated since 0.4; removed in 0.5.
 */
final class ExportUsersCommand extends Command
{
    /** @var string */
    protected $signature = 'keycloak:users:export
        {--model=* : Model class to export (repeatable). Default: every model in keycloak.user_entities}
        {--chunk=100 : Users read per query}
        {--dry-run : Report what would be exported, without calling Keycloak}';

    /** @var string */
    protected $description = 'Deprecated: use keycloak:users:migrate.';

    public function handle(): int
    {
        $this->components->warn('keycloak:users:export is deprecated and goes in 0.5: use keycloak:users:migrate '
            . '--refuse-without-hash.');

        return $this->call('keycloak:users:migrate', [
            '--class' => OptionValues::strings($this->option('model')),
            '--batch' => $this->option('chunk'),
            '--dry-run' => $this->option('dry-run') === true,
            '--refuse-without-hash' => true,
        ]);
    }
}
