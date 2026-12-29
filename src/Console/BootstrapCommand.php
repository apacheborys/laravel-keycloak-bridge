<?php

declare(strict_types=1);

namespace Apacheborys\LaravelKeycloakBridge\Console;

use Apacheborys\KeycloakBridgeCore\Bootstrap\KeycloakBootstrapper;
use Illuminate\Console\Command;
use Throwable;

/**
 * The core bootstrapper for each configured model: creates or reconciles the Keycloak user-profile attributes and
 * JWT mappers, as the Symfony bundle's `keycloak:bootstrap`.
 */
final class BootstrapCommand extends Command
{
    /** @var string */
    protected $signature = 'keycloak:bootstrap
        {--model=* : Model class to bootstrap (repeatable). Default: every model in keycloak.user_entities}';

    /** @var string */
    protected $description = 'Create or reconcile the Keycloak attributes and JWT mappers of the configured models.';

    public function handle(KeycloakBootstrapper $bootstrapper): int
    {
        $configured = $bootstrapper->userEntityClasses();
        if ($configured === []) {
            $this->components->error('No model to bootstrap: keycloak.user_entities is empty.');

            return self::FAILURE;
        }

        $requested = array_values(array_unique(array_map(
            static fn(string $model): string => ltrim($model, '\\'),
            OptionValues::strings($this->option('model')),
        )));
        $unknown = array_diff($requested, $configured);
        if ($unknown !== []) {
            $this->components->error(sprintf(
                'Not configured in keycloak.user_entities: %s. Configured: %s.',
                implode(', ', $unknown),
                implode(', ', $configured),
            ));

            return self::FAILURE;
        }

        /** @var list<class-string> $models */
        $models = $requested !== [] ? $requested : $configured;
        $failed = false;
        foreach ($models as $model) {
            try {
                $bootstrapper->bootstrap($model);
                $this->line(sprintf('<info>OK</info>     %s', $model));
            } catch (Throwable $exception) {
                $failed = true;
                $this->line(sprintf('<error>FAILED</error> %s: %s', $model, $exception->getMessage()));
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
