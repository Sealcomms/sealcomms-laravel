<?php

declare(strict_types=1);

namespace Sealcomms\Laravel\Http\Controllers;

use Illuminate\Http\JsonResponse;

/**
 * Route action of the endpoint routes. The "sealcomms" middleware answers every endpoint
 * itself, so this only runs when it is not in front of the route.
 */
final class EndpointController
{
    public function __invoke(): JsonResponse
    {
        return new JsonResponse(['message' => 'Not Found'], 404, ['cache-control' => 'no-store']);
    }
}
