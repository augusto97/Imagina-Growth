<?php

declare(strict_types=1);

namespace App\Domain\Capture\Http\Public;

use App\Domain\Capture\Actions\RegisterWidgetClaim;
use App\Domain\Onsite\Models\OnsiteWidget;
use App\Domain\Onsite\Support\PublicSite;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * POST /p/{clave}/widgets/{id}/whatsapp (text/plain con JSON; 0.30.0, W3; api-connector.md §8.3): el navegador avisa
 * del toque a «Recíbelo por WhatsApp» con el código del mensaje, sin esperar la respuesta (`keepalive`). Sin sesión,
 * CSRF ni firma, como el envío del widget: el sitio se identifica por su clave pública, con límites por IP con hash y
 * por navegador. Nada de esto da el cupón: solo el mensaje que llega al WhatsApp del negocio.
 */
final class WidgetClaimController
{
    public function __construct(private readonly PublicSite $sites, private readonly CurrentWorkspace $current) {}

    public function __invoke(Request $request, string $publicKey, string $widgetId, RegisterWidgetClaim $register): JsonResponse
    {
        [$site, $workspace] = $this->sites->resolve($publicKey) ?? [null, null];
        if ($site === null || $workspace === null) {
            return response()->json(['ok' => false, 'error' => 'unknown_site'], 404);
        }
        $cors = PublicSite::cors($request, $site) + ['Cache-Control' => 'private, no-store'];
        $body = PublicSite::body($request);
        $aid = is_string($body['anonymous_id'] ?? null) ? $body['anonymous_id'] : null;
        if (PublicSite::tooMany('wa_claim', $request, $aid, 30, 10)) {
            return response()->json(['ok' => false, 'error' => 'rate_limited'], 429)->withHeaders($cors);
        }
        if ($body === null) {
            return response()->json(['ok' => false, 'error' => 'invalid_body'], 422)->withHeaders($cors);
        }

        [$status, $payload] = $this->current->run($workspace, function () use ($site, $widgetId, $body, $register): array {
            $id = PrefixedId::decode(OnsiteWidget::ID_PREFIX, $widgetId);
            $widget = $id === null ? null : OnsiteWidget::query()->find($id);
            if ($widget === null || ! $widget->isLive() || ! $widget->captures() || ($widget->site_id !== null && $widget->site_id !== $site->id)) {
                return [404, ['ok' => false, 'error' => 'unknown_widget']];
            }

            return $register->handle($site, $widget, $body);
        });

        return response()->json($payload, $status)->withHeaders($cors);
    }
}
