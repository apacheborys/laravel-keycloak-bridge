<?php

declare(strict_types=1);

namespace Apacheborys\LaravelKeycloakBridge\Console;

use Apacheborys\KeycloakPhpClient\DTO\PasswordDto;
use Apacheborys\KeycloakPhpClient\Entity\KeycloakUserInterface;
use Apacheborys\KeycloakPhpClient\Service\KeycloakUserManagementServiceInterface;
use Apacheborys\LaravelKeycloakBridge\Config\BridgeConfig;
use Apacheborys\LaravelKeycloakBridge\Eloquent\EloquentLocalUserIterator;
use Illuminate\Console\Command;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Throwable;

/**
 * Creates the users of the configured models that have no `keycloak_id` yet in Keycloak, with their password hash
 * (TDD-005 §4.5.4). Laravel hashes with password_hash(): bcrypt, argon2i and argon2id hashes are sent as they are,
 * and the user's first login in Keycloak checks the original password. Any other hash is refused for that user and
 * reported. `keycloak_id` is saved after each user, so a rerun continues where the last run stopped.
 */
final class ExportUsersCommand extends Command
{
    /** @var string */
    protected $signature = 'keycloak:users:export
        {--model=* : Model class to export (repeatable). Default: every model in keycloak.user_entities}
        {--chunk=100 : Users read per query}
        {--dry-run : Report what would be exported, without calling Keycloak}';

    /** @var string */
    protected $description = 'Create the local users that have no keycloak_id yet in Keycloak, with their hashes.';

    public function handle(KeycloakUserManagementServiceInterface $users, BridgeConfig $config): int
    {
        $chunk = $this->option('chunk');
        if (!is_string($chunk) || preg_match('/^[1-9]\d*$/D', $chunk) !== 1) {
            $this->components->error('--chunk must be a positive whole number.');

            return self::INVALID;
        }

        $configured = array_keys($config->userEntities);
        $requested = array_map(
            static fn(string $model): string => ltrim($model, '\\'),
            OptionValues::strings($this->option('model')),
        );
        $unknown = array_diff($requested, $configured);
        if ($configured === [] || $unknown !== []) {
            $this->components->error(sprintf(
                'Not configured in keycloak.user_entities: %s. Configured: %s.',
                $configured === [] ? 'any model' : implode(', ', $unknown),
                $configured === [] ? 'none' : implode(', ', $configured),
            ));

            return self::FAILURE;
        }

        $dryRun = $this->option('dry-run') === true;
        $totals = ['exported' => 0, 'refused' => 0, 'failed' => 0];
        foreach ($requested !== [] ? array_unique($requested) : $configured as $className) {
            if (
                !is_subclass_of($className, Model::class)
                || !is_subclass_of($className, KeycloakUserInterface::class)
            ) {
                $this->line(sprintf(
                    '<error>FAILED</error> %s: not an Eloquent model implementing KeycloakUserInterface.',
                    $className,
                ));
                ++$totals['failed'];
                continue;
            }

            $query = $className::query();
            $query->getQuery()->whereNull(EloquentLocalUserIterator::COLUMN);
            $query->chunkById((int) $chunk, function (iterable $models) use ($users, $dryRun, &$totals): void {
                foreach ($models as $model) {
                    if ($model instanceof Model && $model instanceof KeycloakUserInterface) {
                        ++$totals[$this->export($model, $users, $dryRun)];
                    }
                }
            });
        }

        $this->line(sprintf(
            '%s: %d exported, %d refused (unsupported hash), %d failed.',
            $dryRun ? 'Dry run' : 'Done',
            $totals['exported'],
            $totals['refused'],
            $totals['failed'],
        ));

        return $totals['refused'] + $totals['failed'] === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @return 'exported'|'refused'|'failed'
     */
    private function export(
        Model&KeycloakUserInterface $model,
        KeycloakUserManagementServiceInterface $users,
        bool $dryRun,
    ): string {
        $key = $model->getKey();
        $label = sprintf('%s #%s', $model::class, is_scalar($key) ? $key : get_debug_type($key));
        $hash = $model instanceof Authenticatable ? $model->getAuthPassword() : $model->getAttribute('password');

        try {
            $password = PasswordDto::fromPhpHash(is_string($hash) ? $hash : '');
        } catch (InvalidArgumentException) {
            $this->line(sprintf('<comment>REFUSED</comment> %s: the password hash is not bcrypt or argon2.', $label));

            return 'refused';
        }

        if ($dryRun) {
            $this->line(sprintf('<info>WOULD EXPORT</info> %s', $label));

            return 'exported';
        }

        try {
            $keycloakUser = $users->createUser($model, $password);
            $model->forceFill([EloquentLocalUserIterator::COLUMN => $keycloakUser->getId()->toString()])->saveQuietly();
        } catch (Throwable $exception) {
            $this->line(sprintf('<error>FAILED</error> %s: %s', $label, $exception->getMessage()));

            return 'failed';
        }

        $this->line(sprintf('<info>OK</info>     %s', $label));

        return 'exported';
    }
}
