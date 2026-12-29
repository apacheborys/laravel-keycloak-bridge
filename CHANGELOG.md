# Changelog

All notable changes to this project are documented in this file. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the project uses [Semantic Versioning](https://semver.org/).

## [Unreleased]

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

[Unreleased]: https://github.com/apacheborys/laravel-keycloak-bridge/compare/0.1.1...HEAD
[0.1.1]: https://github.com/apacheborys/laravel-keycloak-bridge/compare/0.1.0...0.1.1
[0.1.0]: https://github.com/apacheborys/laravel-keycloak-bridge/releases/tag/0.1.0
