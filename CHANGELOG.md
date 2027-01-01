# Changelog

All notable changes to this project are documented in this file. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the project uses [Semantic Versioning](https://semver.org/).

## [Unreleased]

### Fixed

- `keycloak:users:migrate`, `keycloak:migration:preflight` and `keycloak:users:legacy-report` without `--class`
  failed on a configured class that is not an Eloquent model, such as an in-memory user (keycloak-cluster TASK-096).
  They now cover the configured models and leave the others out; `--class` with such a class says it is not an
  Eloquent model. The listener already left them out.

## [0.4.0] - 2027-01-01

### Upgrade from 0.3

- Requires keycloak-bridge-core 0.4 and keycloak-php-client 0.11 (`^0.4`, `^0.11`). The core needs `ext-sodium`.
- Publish and run the new migration (`vendor:publish --tag=keycloak-migrations`): the `keycloak_password_forwards`
  table.
- With the events on, a Keycloak password change now empties the user's local hash (keycloak-cluster ADR 0020):
  every login goes through Keycloak.
- `keycloak:users:export` is deprecated; it runs `keycloak:users:migrate --refuse-without-hash` and goes in 0.5.

### Added

- The migration (keycloak-cluster TDD-010, ADR 0019, ADR 0020; TASK-095). See
  [docs/migrating-users.md](docs/migrating-users.md).
  - `keycloak:users:migrate`: links, creates or reports each user without a `keycloak_id`, and writes the id back.
    A hash other than bcrypt or argon2 gets `UPDATE_PASSWORD`. It resumes, retries, and reports.
  - `keycloak:migration:preflight` and `keycloak:users:legacy-report`.
  - `PasswordForwarder` in the container, and `keycloak:passwords:forward`: the passwords the app changes reach
    Keycloak. They wait in the `keycloak_password_forwards` table, sealed with `app.key`, one row per user.
  - The core's `DropLocalPasswordHash` listens to `UserPasswordChanged` and empties the user's local hash.
  - `Migration\EloquentMigrationUserSource`, `Migration\EloquentLocalPasswordHashes` and
    `Migration\DatabasePasswordForwardStore`, each bindable; `keycloak.migration` (`lock_ttl`, `forward.*`).

## [0.3.0] - 2026-12-30

### Added

- The catch-up and the reconcile on a schedule (keycloak-cluster TDD-007, on keycloak-bridge-core 0.3):
  - both take a lock on the cache store (`events.lock_ttl`, 900 seconds), through `Events\LaravelJobLock`. A run
    that finds it held is skipped and exits 0. An app can bind its own
    `Apacheborys\KeycloakBridgeCore\Events\JobLockInterface`;
  - each run's outcome is kept in the cache (`JobStatusStoreInterface`, bindable);
  - `keycloak:events:status [--job=] [--realm=] [--max-age=30m]` exits 1 when no run succeeded within the age;
  - without a lock the commands warn, and so does `keycloak:check`;
  - a scheduler recipe in the README.

### Changed

- Requires keycloak-bridge-core `^0.3`.
- The catch-up reads its cursor under the lock. A missing starting point is recorded as a failure, so
  `keycloak:events:status` shows it.

## [0.2.0] — 2026-12-30

Upgrade from 0.1: replace `Apacheborys\LaravelKeycloakBridge\Config\BridgeConfig` with the core's
`Apacheborys\KeycloakBridgeCore\Config\BridgeConfig` (same keys and properties). Read the user mode and the cache
store from `Apacheborys\LaravelKeycloakBridge\Settings`. `config/keycloak.php` does not change. The cache keys
change, so the signing keys are fetched again once after the upgrade, and the deduplication of events starts empty.

### Changed

- Built on keycloak-bridge-core 0.2 (`^0.2`) and keycloak-php-client 0.9 (`^0.9`), as the Yii3 bridge is
  (keycloak-cluster TASK-081). The core's `BridgeServices` builds the client, its service, the event handler, the
  webhook handler, the reconciler and the catch-up. The guard's authenticator and the bootstrapper still take the
  client interfaces from the container, so an app that rebinds one still reaches them.
- The cache store is passed to the core as PSR-16, behind the client's `SimpleCachePool`; `symfony/cache` and
  `psr/cache` are no longer required. `KeycloakCache::pool()` is replaced by `store()`.

### Removed

- `Config\BridgeConfig` and `Config\ConfigReader`: they moved into keycloak-bridge-core 0.2. `BridgeConfig::USER_TOKEN`
  and `USER_PROVIDER` are now `Settings::USER_TOKEN` and `Settings::USER_PROVIDER`; `$config->user` is
  `Settings::$userMode` and `$config->cacheStore` is `Settings::$cacheStore`.

## [0.1.1] - 2026-12-29

### Fixed

- Installs in a new Laravel 13 application. The skeleton locks Guzzle 8 and guzzlehttp/psr7 3, but 0.1.0 required
  Guzzle ^7.9 and psr7 ^2.7, so `composer require` failed. Both majors are now accepted.

## [0.1.0] - 2026-12-29

### Added

- The Laravel 13 bridge on keycloak-bridge-core 0.1 (keycloak-cluster TDD-005, TASK-072).
- `KeycloakServiceProvider`, discovered by Laravel. Every service is a lazy singleton, and env() is read only in
  `config/keycloak.php`, so `config:cache` works. The provider registers:
  - the client and core services;
  - the `keycloak` guard driver and the `keycloak` middleware alias;
  - the commands;
  - the events route.
- `config/keycloak.php` (tag `keycloak-config`), read into `Config\BridgeConfig`. Errors name the key.
- The `keycloak` guard (`Auth\KeycloakGuard`):
  - `security.user = token` returns an `Auth\KeycloakTokenUser`;
  - `security.user = provider` loads the local user through the guard's user provider, and refuses a token without
    one with the new reason `local_user_not_found`.
- The `keycloak` middleware (`Http\AuthenticateWithKeycloak`). Refusals end in `Auth\KeycloakAuthenticationException`,
  which renders the bundle's JSON answers with the core's status codes.
- Eloquent support:
  - `Eloquent\EloquentAttributeReader` reads mapped attributes through `getAttribute()`, so casts, accessors and
    relations apply;
  - the `Eloquent\InteractsWithKeycloak` trait;
  - a migration that adds a nullable, unique `keycloak_id` (tag `keycloak-migrations`).
- Commands, with the bundle's output:
  - `keycloak:bootstrap`, `keycloak:signing-keys:refresh`, `keycloak:events:catch-up` and
    `keycloak:events:reconcile`;
  - `keycloak:check`: the configuration, the client credentials and the mapped attributes of each model's first
    row;
  - `keycloak:users:export`: users without `keycloak_id`, with their bcrypt or argon2 hash. `keycloak_id` is saved
    after each user.
- Keycloak events through Laravel's dispatcher (`Events\LaravelEventSink`): the signed `POST {events.path}` route,
  the catch-up and the reconciliation. Local users missing in Keycloak are found by `keycloak_id`
  (`Eloquent\EloquentLocalUserIterator`).
- The cache adapter: `KeycloakCache` wraps a Laravel cache store as the PSR-6 pool of the client and the core.
  `keycloak:check` and `keycloak:signing-keys:refresh` warn when the store is not shared between processes.

[Unreleased]: https://github.com/apacheborys/laravel-keycloak-bridge/compare/0.4.0...HEAD
[0.4.0]: https://github.com/apacheborys/laravel-keycloak-bridge/compare/0.3.0...0.4.0
[0.3.0]: https://github.com/apacheborys/laravel-keycloak-bridge/compare/0.2.0...0.3.0
[0.2.0]: https://github.com/apacheborys/laravel-keycloak-bridge/compare/0.1.1...0.2.0
[0.1.1]: https://github.com/apacheborys/laravel-keycloak-bridge/compare/0.1.0...0.1.1
[0.1.0]: https://github.com/apacheborys/laravel-keycloak-bridge/releases/tag/0.1.0
