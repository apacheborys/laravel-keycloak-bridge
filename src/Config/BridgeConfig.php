<?php

declare(strict_types=1);

namespace Apacheborys\LaravelKeycloakBridge\Config;

use InvalidArgumentException;

/**
 * The `keycloak` configuration, checked once when the first Keycloak service is built (TDD-005 §4.5.1). Numeric
 * ranges are left to the client's value objects, which check them with their own messages. User entities are
 * checked by the core's UserEntityConfig::fromArray().
 */
final readonly class BridgeConfig
{
    public const string USER_TOKEN = 'token';
    public const string USER_PROVIDER = 'provider';

    /**
     * @param list<string> $allowedIssuers
     * @param list<string> $allowedAudiences
     * @param array<class-string, array<mixed>> $userEntities
     * @param array{ttl: int, refresh_interval: int, stale_grace: int, discovery_ttl: int,
     *     refresh_ahead_ratio: float, cold_start_wait_ms: int} $signingKeys
     * @param list<string> $eventSecrets
     */
    public function __construct(
        public string $baseUrl,
        public string $clientRealm,
        public string $clientId,
        public string $clientSecret,
        public string $callsign,
        public ?string $cacheStore,
        public float $httpTimeout,
        public float $httpConnectTimeout,
        public int $realmListTtl,
        public array $signingKeys,
        public array $allowedIssuers,
        public array $allowedAudiences,
        public bool $exposeInfrastructureFailureStatus,
        public string $user,
        public array $userEntities,
        public bool $eventsEnabled,
        public string $eventsPath,
        public array $eventSecrets,
        public int $eventTolerance,
        public int $dedupeTtl,
        public bool $catchUpEnabled,
        public string $catchUpRealm,
        public ?string $catchUpClientId,
        public ?string $catchUpClientSecret,
        public int $catchUpOverlapMs,
        public string $reconcileRealm,
    ) {}

    /**
     * @param array<mixed> $config the `keycloak` configuration array
     *
     * @throws InvalidArgumentException naming the first wrong key
     */
    public static function fromArray(array $config): self
    {
        $reader = new ConfigReader($config, 'keycloak');
        $clientRealm = $reader->string('client_realm');
        $user = $reader->string('security.user', self::USER_TOKEN);
        if (!in_array($user, [self::USER_TOKEN, self::USER_PROVIDER], true)) {
            throw new InvalidArgumentException(sprintf(
                'keycloak.security.user must be "%s" or "%s", "%s" given.',
                self::USER_TOKEN,
                self::USER_PROVIDER,
                $user,
            ));
        }

        $catchUpEnabled = $reader->bool('events.catch_up.enabled', false);
        $eventsEnabled = $reader->bool('events.enabled', false);

        return new self(
            baseUrl: $reader->string('base_url'),
            clientRealm: $clientRealm,
            clientId: $reader->string('client_id'),
            clientSecret: $reader->string('client_secret'),
            callsign: $reader->string('callsign'),
            cacheStore: $reader->optionalString('cache_store'),
            httpTimeout: $reader->float('http.timeout', 10.0),
            httpConnectTimeout: $reader->float('http.connect_timeout', 5.0),
            realmListTtl: $reader->int('realm_list_ttl', 3600),
            signingKeys: [
                'ttl' => $reader->int('signing_keys.ttl', 600),
                'refresh_interval' => $reader->int('signing_keys.refresh_interval', 30),
                'stale_grace' => $reader->int('signing_keys.stale_grace', 3600),
                'discovery_ttl' => $reader->int('signing_keys.discovery_ttl', 3600),
                'refresh_ahead_ratio' => $reader->float('signing_keys.refresh_ahead_ratio', 0.2),
                'cold_start_wait_ms' => $reader->int('signing_keys.cold_start_wait_ms', 1000),
            ],
            allowedIssuers: $reader->stringList('security.allowed_issuers'),
            allowedAudiences: $reader->stringList('security.allowed_audiences'),
            exposeInfrastructureFailureStatus: $reader->bool('security.expose_infrastructure_failure_status', true),
            user: $user,
            userEntities: $reader->userEntities('user_entities'),
            eventsEnabled: $eventsEnabled,
            eventsPath: $reader->string('events.path', '/keycloak/events'),
            eventSecrets: $reader->stringList('events.secrets', allowEmpty: !$eventsEnabled),
            eventTolerance: $reader->int('events.tolerance', 300),
            dedupeTtl: $reader->int('events.dedupe_ttl', 345_600),
            catchUpEnabled: $catchUpEnabled,
            catchUpRealm: $reader->optionalString('events.catch_up.realm') ?? $clientRealm,
            catchUpClientId: $catchUpEnabled
                ? $reader->string('events.catch_up.client_id')
                : $reader->optionalString('events.catch_up.client_id'),
            catchUpClientSecret: $catchUpEnabled
                ? $reader->string('events.catch_up.client_secret')
                : $reader->optionalString('events.catch_up.client_secret'),
            catchUpOverlapMs: $reader->int('events.catch_up.overlap_ms', 60_000),
            reconcileRealm: $reader->optionalString('events.reconcile.realm') ?? $clientRealm,
        );
    }
}
