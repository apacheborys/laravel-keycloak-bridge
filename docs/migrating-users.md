# Moving users into Keycloak

The bridge moves your Eloquent users into Keycloak with their passwords. Until the login moves to Keycloak, it also
forwards the passwords your app changes. The design is in keycloak-cluster
[TDD-010](https://github.com/apacheborys/keycloak-cluster/blob/main/docs/architecture/tdd/TDD-010-bulk-migration-and-cutover.md)
and ADRs 0019 and 0020.

## Setup

Keycloak needs the
[keycloak-legacy-hash](https://github.com/apacheborys/keycloak-legacy-password-hash-provider-extension) provider on
every node. It checks the first login against the exported hash, then re-hashes the password into Keycloak's own
algorithm.

```bash
php artisan vendor:publish --tag=keycloak-migrations
php artisan migrate
```

This publishes two migrations: the `keycloak_id` column of `users`, and the `keycloak_password_forwards` table.

```php
// config/keycloak.php
'migration' => [
    'lock_ttl' => 7200, // seconds a migration run holds its lock at most
    'forward' => [
        'connection' => null, // null: the default connection
        'table' => 'keycloak_password_forwards',
        'secret' => null, // seals each waiting password; null: app.key
    ],
],
```

- **Each model** in `user_entities` implements `KeycloakUserInterface` (the `InteractsWithKeycloak` trait does most
  of it). It needs a nullable `keycloak_id` column and its hash in the column `getAuthPasswordName()` names
  (`password` for a model that is not `Authenticatable`).
- **Global scopes apply.** A user a scope hides, such as a soft-deleted one, is not migrated.
- **One run at a time** needs a cache store with locks: database, file, Redis, Memcached or DynamoDB. Without one,
  the commands warn.

## 1. Pre-flight

```bash
php artisan keycloak:migration:preflight
```

It checks three things and writes nothing:
- Keycloak answers, and the client may read the users;
- the local id attribute is declared (run `keycloak:bootstrap` first);
- a dry run of the first 100 users has no conflict and no failure.

It cannot check the legacy-hash provider or the realm's settings, so check them by hand:
- the provider's self-test, in the admin console under Provider info;
- duplicate emails;
- brute-force detection.

## 2. The migration

```bash
php artisan keycloak:users:migrate --dry-run
php artisan keycloak:users:migrate --report=storage/migration.jsonl
```

For each user without a `keycloak_id`, the command does one of three things:
- it **links** the user Keycloak already has under the local id;
- it reports a **conflict** when Keycloak has two such users, or refuses the new one (409);
- otherwise it **creates** the user. A bcrypt or argon2 hash is sent as it is. Any other hash, or none, gets
  `UPDATE_PASSWORD`: the user sets a password at the first Keycloak login. With `--refuse-without-hash`, such a user
  is refused instead.

**How it runs:**
- It writes `keycloak_id` back only if the hash did not change meanwhile. If it did, the created user is removed and
  the next run takes the user again.
- It retries 429 (after `Retry-After`), 5xx, lost connections, and the database write.
- A re-run resumes where the last one stopped. `--after=<key>` skips conflicts already reported.
- `--verify` reads back the users that have a `keycloak_id`.
- The report (`.jsonl` or `.csv`) has one line per user, never a hash.
- Exit 0 only when no user is a conflict or failed.

**Options:** `--class`, `--batch` (100), `--limit`.

`--concurrency` other than 1 is refused: the Keycloak client does not send requests in parallel yet.

`keycloak:users:export` still works in 0.4, with its 0.3 options. It runs the migration with `--refuse-without-hash`
and says it is deprecated. It goes in 0.5.

## 3. Coexistence: forward the passwords your app changes

Until the login moves to Keycloak, your app still changes passwords. Add one line after each change: the
change-password form, the reset flow, an admin's edit.

```php
use Apacheborys\KeycloakBridgeCore\Migration\PasswordForwarder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

DB::transaction(function () use ($user, $plain): void {
    $user->forceFill(['password' => Hash::make($plain)])->save();
    app(PasswordForwarder::class)->forward($user, $plain);   // nothing for a user without a keycloak_id
});
```

**How the forward works:**
- It writes a row in the forward table. In your transaction on the same connection, it is an outbox.
- The row holds the password sealed with `forward.secret` (`app.key` by default), and only the latest one per user.
  Rotating the key makes the waiting rows unreadable: they are deleted with a warning, and Keycloak keeps the old
  passwords.
- `keycloak:passwords:forward` sends the rows. Schedule it every minute:

  ```php
  // routes/console.php
  Schedule::command('keycloak:passwords:forward')->everyMinute()->onOneServer();
  ```

- A row is deleted once it is sent, once Keycloak no longer has the user, once Keycloak refuses the password (its
  policy), or after the fifth failure.
- Exit 1 when a password was refused or given up: Keycloak then keeps the old one. Check this before the cut-over.

A queued job would not do: Laravel's unique jobs keep the first pending password, while only the latest may reach
Keycloak.

**Every password change empties the local hash.** The bridge listens to the `UserPasswordChanged` event (with the
events on: webhook, catch-up or reconcile). It empties the hash of the user with that `keycloak_id`, whoever changed
it, your app included. An empty hash matches no password in Laravel's hashers.

Every login goes through Keycloak (keycloak-cluster ADR 0020): a token your app issues from its own password check is
not legitimate. Send your app's login through Keycloak (the `keycloak` guard) before the migration starts.

A re-hash on login (`rehash_on_login`) forwards nothing: the password is the same.

## 4. Before removing the legacy-hash provider

```bash
php artisan keycloak:users:legacy-report --list
```

It counts the migrated users by the algorithm of their Keycloak password. A legacy one (`php-bcrypt`, `php-argon2`)
means the user has not logged in to Keycloak since the migration. Exit 0 when none is left and every user was read:
then the provider can go.
