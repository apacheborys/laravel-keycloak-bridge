<?php

declare(strict_types=1);

namespace Apacheborys\LaravelKeycloakBridge\Migration;

use Apacheborys\KeycloakBridgeCore\Migration\MigrationCandidate;
use Apacheborys\KeycloakBridgeCore\Migration\MigrationUserSourceInterface;
use Apacheborys\KeycloakPhpClient\DTO\PasswordDto;
use Apacheborys\KeycloakPhpClient\Entity\KeycloakUserInterface;
use Apacheborys\LaravelKeycloakBridge\Eloquent\EloquentLocalUserIterator;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use InvalidArgumentException;
use LogicException;
use Override;

/**
 * The app's Eloquent users for the migration (keycloak-cluster TDD-010 §4.2): the rows of each configured model,
 * by key, with their `keycloak_id` column. Laravel hashes with password_hash(): a bcrypt or argon2 hash is exported
 * as it is; any other hash, or none, gives a reason, and the user sets a password at the first Keycloak login.
 */
final readonly class EloquentMigrationUserSource implements MigrationUserSourceInterface
{
    public const string COLUMN = EloquentLocalUserIterator::COLUMN;

    #[Override]
    public function pending(string $className, ?string $afterKey, int $batch): iterable
    {
        return $this->read($className, $afterKey, $batch, migrated: false);
    }

    #[Override]
    public function countPending(string $className): int
    {
        return self::model($className)->newQuery()->toBase()->whereNull(self::COLUMN)->count();
    }

    #[Override]
    public function migrated(string $className, ?string $afterKey, int $batch): iterable
    {
        return $this->read($className, $afterKey, $batch, migrated: true);
    }

    #[Override]
    public function markMigrated(MigrationCandidate $candidate, string $keycloakId): bool
    {
        $user = $candidate->user;
        if (!$user instanceof Model) {
            throw new LogicException(sprintf('%s is not an Eloquent model.', $user::class));
        }

        $column = self::passwordColumn($user);
        // The column as it was read, whatever a cast makes of it.
        $hash = $user->getRawOriginal($column);
        $query = $user->newQuery()->toBase()
            ->where($user->getKeyName(), $candidate->key)
            ->whereNull(self::COLUMN);
        if (is_string($hash) && $hash !== '') {
            $query->where($column, $hash);
        } else {
            $query->where(static function (Builder $query) use ($column): void {
                $query->whereNull($column)->orWhere($column, '');
            });
        }

        return $query->update([self::COLUMN => $keycloakId]) === 1;
    }

    /**
     * @param class-string $className
     *
     * @return list<MigrationCandidate>
     */
    private function read(string $className, ?string $afterKey, int $batch, bool $migrated): array
    {
        $model = self::model($className);
        $query = $model->newQuery();
        $migrated ? $query->getQuery()->whereNotNull(self::COLUMN) : $query->getQuery()->whereNull(self::COLUMN);
        if ($afterKey !== null) {
            // A string key compares as the column's type, as in route model binding.
            $query->getQuery()->where($model->getKeyName(), '>', $afterKey);
        }

        $candidates = [];
        $query->getQuery()->orderBy($model->getKeyName())->limit($batch);
        /** @var Model&KeycloakUserInterface $user the core checked that each configured class is a Keycloak user */
        foreach ($query->get() as $user) {
            $candidates[] = self::candidate($user);
        }

        return $candidates;
    }

    private static function candidate(Model&KeycloakUserInterface $user): MigrationCandidate
    {
        $key = $user->getKey();
        $hash = $user->getAttribute(self::passwordColumn($user));
        if (!is_string($hash) || $hash === '') {
            return new MigrationCandidate($user, self::text($key), null, 'no password');
        }

        try {
            return new MigrationCandidate($user, self::text($key), PasswordDto::fromPhpHash($hash));
        } catch (InvalidArgumentException) {
            return new MigrationCandidate($user, self::text($key), null, 'the password hash is not bcrypt or argon2');
        }
    }

    /**
     * @param class-string $className
     */
    private static function model(string $className): Model
    {
        if (!is_subclass_of($className, Model::class)) {
            throw new LogicException(sprintf('%s is not an Eloquent model.', $className));
        }

        return new $className();
    }

    /**
     * The column of the user's hash: the one an Authenticatable names, else `password`.
     */
    public static function passwordColumn(Model $user): string
    {
        return $user instanceof Authenticatable ? $user->getAuthPasswordName() : 'password';
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
