<?php

declare(strict_types=1);

namespace Apacheborys\LaravelKeycloakBridge\Migration;

use Apacheborys\KeycloakBridgeCore\Migration\PasswordForward;
use Apacheborys\KeycloakBridgeCore\Migration\PasswordForwardStoreInterface;
use Apacheborys\KeycloakBridgeCore\Migration\PasswordSealer;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Override;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * The password forwards in a table of the app's database (keycloak-cluster TDD-010 §4.4), one row per Keycloak id:
 * a newer forward replaces the older one. The password is sealed with the app's key. The row can be written in the
 * app's own transaction, as an outbox; `keycloak:passwords:forward` sends it. A queued job would not do: Laravel's
 * unique jobs keep the first pending password, while only the latest may reach Keycloak.
 */
final readonly class DatabasePasswordForwardStore implements PasswordForwardStoreInterface
{
    private const string DATE_FORMAT = 'Y-m-d H:i:s.u';

    public function __construct(
        private ConnectionInterface $connection,
        private PasswordSealer $sealer,
        private string $table = MigrationSettings::DEFAULT_TABLE,
        private LoggerInterface $logger = new NullLogger(),
    ) {}

    #[Override]
    public function add(PasswordForward $forward): void
    {
        $row = [
            'id' => $forward->id,
            'realm' => $forward->realm,
            'keycloak_id' => $forward->keycloakId,
            'password' => $this->sealer->seal($forward->plainPassword),
            'created_at' => $forward->createdAt->setTimezone(new DateTimeZone('UTC'))->format(self::DATE_FORMAT),
            'attempts' => $forward->attempts,
        ];
        $write = function () use ($row): void {
            $this->connection->transaction(function (ConnectionInterface $connection) use ($row): void {
                $connection->table($this->table)->where('keycloak_id', $row['keycloak_id'])->delete();
                $connection->table($this->table)->insert($row);
            });
        };

        try {
            $write();
        } catch (UniqueConstraintViolationException) {
            // Another request wrote a forward of the same user between the delete and the insert: this one is newer.
            $write();
        }
    }

    #[Override]
    public function due(int $limit): iterable
    {
        $rows = $this->connection->table($this->table)
            ->orderBy('created_at')
            ->orderBy('id')
            ->limit($limit)
            ->get(['id', 'realm', 'keycloak_id', 'password', 'created_at', 'attempts']);

        $forwards = [];
        foreach ($rows as $row) {
            $row = (array) $row;
            $id = self::text($row['id'] ?? null);
            try {
                $plain = $this->sealer->open(self::text($row['password'] ?? null));
            } catch (RuntimeException) {
                $this->logger->warning(
                    'Keycloak password forward {id} cannot be opened (the key changed?): it is deleted unsent.',
                    ['id' => $id],
                );
                $this->remove($id);

                continue;
            }

            $forwards[] = new PasswordForward(
                $id,
                self::text($row['realm'] ?? null),
                self::text($row['keycloak_id'] ?? null),
                $plain,
                new DateTimeImmutable(self::text($row['created_at'] ?? null), new DateTimeZone('UTC')),
                is_numeric($row['attempts'] ?? null) ? (int) $row['attempts'] : 0,
            );
        }

        return $forwards;
    }

    #[Override]
    public function remove(string $id): void
    {
        $this->connection->table($this->table)->where('id', $id)->delete();
    }

    #[Override]
    public function attemptFailed(string $id, int $attempts): void
    {
        $this->connection->table($this->table)->where('id', $id)->update(['attempts' => $attempts]);
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
