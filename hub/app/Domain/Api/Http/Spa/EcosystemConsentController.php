<?php

declare(strict_types=1);

namespace App\Domain\Api\Http\Spa;

use App\Domain\Api\Support\EcosystemAuthorization;
use App\Domain\Api\Support\EcosystemPresets;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /api/ecosystem/authorize — lo que muestra la pantalla de consentimiento (`/conectar-producto`, 0.34.0, A14): qué
 * producto pide conectarse, con qué permisos y eventos, a qué dominio vuelve y a cuál irán los avisos (0.67.0), y la URL
 * para volver sin conectar (`error=access_denied`). La persona elige el negocio en la SPA (los suyos con `manageApi`) y
 * aprueba con `POST /api/w/{ws}/integrations/ecosystem/{preset}/authorize`.
 */
final class EcosystemConsentController
{
    public function __invoke(Request $request): JsonResponse
    {
        $check = EcosystemAuthorization::request($request->query());
        if (! $check['ok']) {
            return new JsonResponse(['error' => $check['error'], 'message' => __('El enlace para conectar no es válido. Vuelve a empezar desde el producto.')], 422);
        }
        $product = EcosystemPresets::ALL[$check['preset']];

        return new JsonResponse([
            'product' => ['key' => $check['preset'], 'name' => $product['name'], 'scopes' => $product['scopes'], 'events' => $product['events'], 'include_pii' => $product['include_pii']],
            'redirect_host' => (string) parse_url($check['redirect_uri'], PHP_URL_HOST),
            'webhook' => $check['webhook_url'] !== null && $product['events'] !== [],
            // A dónde irán los avisos (0.67.0, auditoría C6): la persona lo ve antes de aprobar.
            'webhook_host' => $check['webhook_url'] !== null && $product['events'] !== [] ? (string) parse_url($check['webhook_url'], PHP_URL_HOST) : null,
            'deny_url' => EcosystemAuthorization::redirectWith($check['redirect_uri'], ['error' => 'access_denied', 'state' => $check['state']]),
        ]);
    }
}
