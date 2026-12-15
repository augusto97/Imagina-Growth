<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Push\Http;

use App\Domain\Loyalty\Http\Public\PublicSite;
use App\Domain\Messaging\Push\PushToken;
use App\Domain\Messaging\Push\ShopperPush;
use App\Domain\Messaging\Push\ShopperPushAccounts;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Los avisos del navegador en la tienda (0.57.0, api-connector.md §8.3). Cuerpo JSON en `application/json` o
 * `text/plain` (sin preflight), CORS solo para los dominios del sitio, `private, no-store` y hasta `PER_MINUTE`
 * peticiones por minuto por IP (con hash).
 *
 * - `POST /p/{clave}/push/subscribe` `{endpoint, keys {p256dh, auth}, aid?, source, page_url?, old_endpoint?, text?}` →
 *   `201 {id, token}`; `404 unknown_site`; `404 not_available` (apagado o sitio sin WooCommerce); `422 invalid_request`
 *   (endpoint fuera de los servicios de push permitidos, llaves mal formadas o fuente inválida); `429 rate_limited`.
 * - `POST /p/{clave}/push/off` con `t` (consulta o cuerpo) → `204` siempre: no dice si la suscripción existía.
 */
final class PushPublicController
{
    public const PER_MINUTE = 20;

    public function __construct(private readonly PublicSite $sites, private readonly CurrentWorkspace $current) {}

    public function subscribe(Request $request, string $publicKey): JsonResponse
    {
        [$site, $workspace] = $this->sites->resolve($publicKey) ?? [null, null];
        if ($site === null || $workspace === null) {
            return response()->json(['ok' => false, 'error' => ['code' => 'unknown_site']], 404, ['Cache-Control' => 'private, no-store']);
        }
        if ($this->sites->limited($request, 'push', self::PER_MINUTE)) {
            return $this->sites->error($request, $site, 429, 'rate_limited');
        }
        if (! ShopperPush::enabledFor($site, $workspace)) {
            return $this->sites->error($request, $site, 404, 'not_available');
        }
        $input = ShopperPush::input(PublicSite::body($request), $request->userAgent());
        if ($input === null) {
            return $this->sites->error($request, $site, 422, 'invalid_request');
        }

        return $this->current->run($workspace, function () use ($request, $site, $input): JsonResponse {
            ShopperPushAccounts::for($site);
            $sub = ShopperPush::subscribe($site, $input);

            return response()->json(['id' => $sub->publicId(), 'token' => PushToken::issue($site, $sub->publicId())], 201)
                ->withHeaders($this->sites->cors($request, $site) + ['Cache-Control' => 'private, no-store']);
        });
    }

    public function off(Request $request, string $publicKey): Response
    {
        $resolved = $this->sites->resolve($publicKey);
        $headers = ['Cache-Control' => 'private, no-store'];
        if ($resolved === null) {
            return response()->noContent(204, $headers);
        }
        [$site, $workspace] = $resolved;
        $headers += $this->sites->cors($request, $site);
        if ($this->sites->limited($request, 'push', self::PER_MINUTE)) {
            return response()->noContent(204, $headers);
        }
        $body = PublicSite::body($request);
        $publicId = PushToken::verify($site, $request->query('t') ?? ($body['t'] ?? $request->input('t')));
        if ($publicId !== null) {
            $this->current->run($workspace, function () use ($site, $publicId): void {
                $sub = ShopperPush::find($site->workspace_id, $publicId);
                if ($sub !== null && $sub->site_id === $site->id) {
                    ShopperPush::unsubscribe($sub, 'off');
                }
            });
        }

        return response()->noContent(204, $headers);
    }
}
