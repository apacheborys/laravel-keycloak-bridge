# Laravel Keycloak bridge

Laravel integration for Keycloak, built on [keycloak-bridge-core](https://github.com/apacheborys/keycloak-bridge-core)
and [keycloak-php-client](https://github.com/apacheborys/keycloak-php-client). Your Eloquent user stays the source of
truth. The bridge gives you:
- a `keycloak` guard and middleware that accept Keycloak access tokens on API routes;
- the user-profile bootstrap: the identifier attribute and its JWT claim in Keycloak;
- `keycloak:users:migrate`, which moves users to Keycloak with their bcrypt or argon2 hashes, and the forward of the
  passwords your app changes until the login moves to Keycloak;
- Keycloak user events as Laravel events: a signed webhook route, a catch-up from the event store and a
  reconciliation.

The JWT checks, the mapping, the event handling and the assembly of these services (`BridgeServices`, core 0.2) come
from the core, as in [yii3-keycloak-bridge](https://github.com/apacheborys/yii3-keycloak-bridge). So the answers and reason codes are the same
as in [symfony-keycloak-bundle](https://github.com/apacheborys/symfony-keycloak-bundle). The design is
[TDD-005](https://github.com/apacheborys/keycloak-cluster/blob/main/docs/architecture/tdd/TDD-005-bridge-core-and-laravel.md)
in the demo stand, [keycloak-cluster](https://github.com/apacheborys/keycloak-cluster).

## Status

Version 0.3.0 is the latest release. The package is not on Packagist: install it from GitHub, as below.

## Quickstart

Needs PHP 8.4 and Laravel 13. The values below are the demo stand's.

```bash
composer config repositories.keycloak-php-client '{"type": "vcs", "url": "https://github.com/apacheborys/keycloak-php-client", "no-api": true}'
composer config repositories.keycloak-bridge-core '{"type": "vcs", "url": "https://github.com/apacheborys/keycloak-bridge-core", "no-api": true}'
composer config repositories.laravel-keycloak-bridge '{"type": "vcs", "url": "https://github.com/apacheborys/laravel-keycloak-bridge", "no-api": true}'
composer require apacheborys/laravel-keycloak-bridge:^0.3
php artisan vendor:publish --tag=keycloak-config
php artisan vendor:publish --tag=keycloak-migrations
php artisan migrate
```

Laravel discovers the service provider. The migration adds a nullable, unique `keycloak_id` column to `users`.

Add to `.env`:

```dotenv
KEYCLOAK_BASE_URL=http://localhost:8080
KEYCLOAK_CLIENT_REALM=demo
KEYCLOAK_CLIENT_ID=backend
KEYCLOAK_CLIENT_SECRET=local-demo-secret-not-for-production
KEYCLOAK_CALLSIGN=myapp
KEYCLOAK_TOKEN_ISSUER=http://localhost:8080/realms/demo
KEYCLOAK_AUDIENCE=account
KEYCLOAK_CACHE_STORE=redis
```

Map the user model in `config/keycloak.php`:

```php
'user_entities' => [
    App\Models\User::class => ['realm' => 'demo'],
],
```

The model implements `KeycloakUserInterface`. The `InteractsWithKeycloak` trait gives the usual getters:
- the model key as the id, and `keycloak_id`;
- `email` as the username;
- first and last name from `first_name` and `last_name`, or from `name`.

You can override any of them.

```php
use Apacheborys\KeycloakPhpClient\Entity\KeycloakUserInterface;
use Apacheborys\LaravelKeycloakBridge\Eloquent\InteractsWithKeycloak;

class User extends Authenticatable implements KeycloakUserInterface
{
    use InteractsWithKeycloak;
}
```

Run `php artisan keycloak:bootstrap`. It creates the identifier attribute `external-user-id` and its JWT claim in
Keycloak. Then run `php artisan keycloak:check`: it checks the configuration, the mapped attributes and the client
credentials.

## API authentication

Add a guard in `config/auth.php`, then protect routes with the `keycloak` middleware:

```php
'guards' => [
    'keycloak' => ['driver' => 'keycloak', 'provider' => 'users'],
],
```

```php
Route::middleware('keycloak')->get('/me', fn (Request $request) => [
    'id' => $request->user()->getAuthIdentifier(),
]);
```

The middleware makes the accepted user the request's user, so `$request->user()` and `Auth::user()` return it.
`keycloak.security.user` decides what that user is:
- `token` (default): a `KeycloakTokenUser` built from the token, without a database read. It holds the local
  identifier, the Keycloak user id (`getSubject()`), the roles and the raw token.
- `provider`: the guard's user provider loads the local user by the identifier. When no local user matches, the token
  is refused with `local_user_not_found`.

A refused request gets the same JSON answer as in the bundle:
- with no bearer token: `401 {"message": "Authentication required."}`;
- for any other refusal: `{"message": "Authentication failed.", "reason": "<reason>"}`, with the core's status.

The reasons are:
- `malformed_token`, `unsupported_issuer`, `token_validation_failed`, `identifier_claim_missing` and
  `local_user_not_found`, all answered with 401;
- the `keycloak_*` infrastructure reasons, answered with 401, 403, 429, 502 or 503.

Set `security.expose_infrastructure_failure_status` to `false` to answer 401 for the infrastructure reasons as well.

keycloak-php-client fails closed. When Keycloak cannot give the signing keys, the token is not verified: the
answer is `401 token_validation_failed`, not 503.

## Moving users to Keycloak

```bash
php artisan keycloak:migration:preflight
php artisan keycloak:users:migrate --dry-run
php artisan keycloak:users:migrate --report=storage/migration.jsonl
```

The migration links the users Keycloak already has under their local id and creates the others with their bcrypt or
argon2 hash; any other hash gets `UPDATE_PASSWORD`. It writes each `keycloak_id` back, retries Keycloak's and the
database's transient failures, and a re-run resumes. Until the login moves to Keycloak, your app forwards the
passwords it changes, and a Keycloak password change empties the local hash. The steps, from the pre-flight to the
removal of the legacy-hash provider, are in [docs/migrating-users.md](docs/migrating-users.md).

## Keycloak events

Keycloak user changes reach your listeners as events:
- the client's events: `UserCreated`, `UserUpdated`, `UserDeleted` and others;
- the core's `KeycloakUserReconciled` and `KeycloakUserMissing`.

Listeners are ordinary Laravel listeners and can be queued. If a listener throws, the event stays undelivered and the
next delivery dispatches it again.

There are three ways to receive events:
- **Webhook.** Set `events.enabled` and `KEYCLOAK_EVENTS_SECRET`. Keycloak's event listener posts signed events to
  `POST /keycloak/events` (the path is `events.path`). Each event is dispatched once.
- **Catch-up.** `php artisan keycloak:events:catch-up` dispatches the events stored in Keycloak since the last run.
  It needs `events.catch_up` with a reader client: the client needs the `realm-management` role `view-events`.
- **Reconcile.** `php artisan keycloak:events:reconcile` dispatches an event for every Keycloak user. It also
  dispatches one for every local user whose `keycloak_id` no longer exists in Keycloak.

### On a schedule

Since 0.3, run the catch-up in the background with Laravel's scheduler, and the reconcile more rarely, as a safety
net for events that expired or committed late:

```php
// routes/console.php
use Illuminate\Support\Facades\Schedule;

Schedule::command('keycloak:events:catch-up')->everyTenMinutes()->onOneServer();
Schedule::command('keycloak:events:reconcile')->daily()->onOneServer();
```

- Run `php artisan keycloak:events:catch-up --since=now` once when you deploy it, so the first scheduled run has a
  cursor.
- The commands take a lock on the cache store themselves (`events.lock_ttl`, 900 seconds), so a manual run cannot
  overlap a scheduled one either. A run that finds the lock held prints `another run holds the lock; skipped` and
  exits 0. The database, file, Redis, Memcached and DynamoDB stores have locks. With a store without locks the
  commands warn, and so does `keycloak:check`. To use another lock, bind
  `Apacheborys\KeycloakBridgeCore\Events\JobLockInterface`. A run killed mid-way (a deploy stopping the scheduler)
  leaves its lock until `events.lock_ttl` runs out, and runs are skipped until then: keep it a little above your
  longest run.
- Watch it with `php artisan keycloak:events:status --max-age=30m`: it exits 1 when no catch-up succeeded within
  30 minutes, or never. It reads only the cache, so it answers while Keycloak is down. `--job=reconcile` checks the
  reconcile.

## Commands

| Command | What it does |
| --- | --- |
| `keycloak:bootstrap [--model=]` | Creates or reconciles the identifier attribute and JWT mapper of the models. |
| `keycloak:check` | Checks the configuration, the client credentials and the mapped attributes of each model's first row. |
| `keycloak:signing-keys:refresh [--realm=]` | Fetches the signing keys of the allowed realms into the cache. |
| `keycloak:migration:preflight [--class=] [--batch=100]` | Checks what a migration needs, writing nothing. |
| `keycloak:users:migrate [--class=] [--batch=100] [--limit=] [--dry-run] [--after=] [--verify] [--report=] [--refuse-without-hash]` | Moves users to Keycloak; exit 1 on a conflict or a failure. |
| `keycloak:passwords:forward [--limit=100]` | Sends the passwords the app changed; every minute. |
| `keycloak:users:legacy-report [--class=] [--batch=100] [--list]` | Counts migrated users still on a legacy hash. |
| `keycloak:users:export [--model=] [--chunk=100] [--dry-run]` | Deprecated: `keycloak:users:migrate --refuse-without-hash`. |
| `keycloak:events:catch-up [--realm=] [--since=] [--from-start] [--max-pages=]` | Dispatches stored events. |
| `keycloak:events:reconcile [--realm=] [--since=]` | Reconciles Keycloak users and reports missing ones. |
| `keycloak:events:status [--job=catch-up] [--realm=] [--max-age=30m]` | Says when the job last succeeded; exit 1 if too long ago. |

## Cache

Signing keys, event deduplication, the catch-up cursor, the jobs' last runs and their locks are kept in the cache store named by `cache_store`. When it
is null, the default store is used. The store is used as the PSR-16 cache it is, through the client's
`SimpleCachePool`, so the bridge needs no `symfony/cache`.

Use a store that all workers share. With `array` or `null`, every request fetches the keys again and events are not
deduplicated. `keycloak:check` warns about such a store.

## Development

```bash
composer install
composer check
```

`composer test:coverage` and `composer test:mutation` need PCOV.

## License

MIT, see [LICENSE](LICENSE).
