<?php

declare(strict_types=1);

namespace Apacheborys\LaravelKeycloakBridge\Http;

use Apacheborys\KeycloakBridgeCore\Events\WebhookRequestHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `POST {events.path}`: Keycloak's signed webhook (TDD-005 §4.5.5). The core handler checks the size, the
 * signature and the envelope, deduplicates and dispatches; this controller only passes the request in and the
 * outcome out.
 */
final readonly class KeycloakEventWebhookController
{
    public function __construct(private WebhookRequestHandler $handler) {}

    public function __invoke(Request $request): JsonResponse
    {
        $outcome = $this->handler->handle(
            $request->headers->get('Content-Length'),
            static fn(): string => $request->getContent(),
            $request->headers->get(WebhookRequestHandler::SIGNATURE_HEADER),
            $request->headers->get(WebhookRequestHandler::EVENT_ID_HEADER),
        );

        return new JsonResponse($outcome->getBody(), $outcome->getStatusCode());
    }
}
