<?php

declare(strict_types=1);

namespace App\Domain\Onsite\Http\Public;

use App\Domain\Commerce\Models\CouponIssued;
use App\Domain\Commerce\Support\CouponStore;
use App\Domain\Consent\Actions\RecordConsent;
use App\Domain\Onsite\Actions\ConfirmDoubleOptIn;
use App\Domain\Onsite\Actions\SubmitWidget;
use App\Domain\Onsite\Jobs\SendAskedCoupon;
use App\Domain\Onsite\Models\OnsiteWidget;
use App\Domain\Onsite\Queries\VisitorProfile;
use App\Domain\Onsite\Support\OptInToken;
use App\Domain\Onsite\Support\PublicSite;
use App\Domain\Onsite\Support\PublicWidgetConfig;
use App\Support\Ids\PrefixedId;
use App\Support\Net\BotSignals;
use App\Support\Net\PublicLimit;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Endpoints públicos de captación (api-connector.md §8.3): `visitor.json`, el envío
 * de un widget, su cupón pendiente y la página de doble opt-in. Sin sesión, CSRF ni firma: el sitio se
 * identifica por su clave pública; límites por IP con hash y por navegador.
 */
final class OnsitePublicController
{
    public function __construct(private readonly PublicSite $sites, private readonly CurrentWorkspace $current) {}

    /** GET /p/{publicKey}/visitor.json?aid= */
    public function visitor(Request $request, string $publicKey, VisitorProfile $profile, PublicWidgetConfig $config): JsonResponse
    {
        [$site, $workspace] = $this->sites->resolve($publicKey) ?? [null, null];
        if ($site === null || $workspace === null) {
            return response()->json(['error' => 'unknown_site'], 404);
        }
        $aid = is_string($request->query('aid')) ? mb_substr((string) $request->query('aid'), 0, 64) : null;
        $headers = PublicSite::cors($request, $site) + ['Cache-Control' => 'private, no-store'];
        if (PublicSite::tooMany('visitor', $request, $aid, 240, 60)) {
            return response()->json(['error' => 'rate_limited'], 429)->withHeaders($headers);
        }
        $body = $this->current->run($workspace, fn () => $profile->for($workspace, $aid, PublicSite::country($request), $config->live($site), PublicSite::city($request)));

        return response()->json($body)->withHeaders($headers);
    }

    /** POST /p/{publicKey}/widgets/{widgetId}/submit (text/plain con JSON) */
    public function submit(Request $request, string $publicKey, string $widgetId, SubmitWidget $submit): JsonResponse
    {
        [$site, $workspace] = $this->sites->resolve($publicKey) ?? [null, null];
        if ($site === null || $workspace === null) {
            return response()->json(['ok' => false, 'error' => 'unknown_site'], 404);
        }
        $cors = PublicSite::cors($request, $site) + ['Cache-Control' => 'private, no-store'];
        $body = PublicSite::body($request);
        $aid = is_string($body['anonymous_id'] ?? null) ? $body['anonymous_id'] : null;
        if (($wait = PublicSite::wait('submit', $request, $aid, 30, 8)) !== null) {
            return PublicLimit::response($wait, ['ok' => false], $cors);
        }
        if ($body === null) {
            return response()->json(['ok' => false, 'message' => __('La solicitud no es válida.'), 'errors' => ['body' => [__('La solicitud no es válida.')]]], 422)->withHeaders($cors);
        }
        // Señales de persona (0.67.0, B6): un formulario que crea contactos, cupones y mensajes no se envía desde un
        // script (sin user agent, curl, un navegador sin pantalla) ni desde otra página (un navegador no falsifica el
        // Origin). El campo trampa, si el navegador lo manda, recibe las gracias sin guardar nada.
        if (BotSignals::automated($request) || BotSignals::crossSite($request, $site->domains ?? [])) {
            return response()->json(['ok' => false, 'error' => 'forbidden', 'message' => __('La solicitud no es válida.')], 403)->withHeaders($cors);
        }
        if (BotSignals::trapped($body)) {
            return response()->json(['ok' => true, 'message' => __('¡Gracias!')])->withHeaders($cors);
        }

        [$status, $payload] = $this->current->run($workspace, function () use ($workspace, $site, $widgetId, $body, $request, $submit): array {
            $id = PrefixedId::decode(OnsiteWidget::ID_PREFIX, $widgetId);
            $widget = $id === null ? null : OnsiteWidget::query()->with('quiz')->find($id);
            if ($widget === null || ! $widget->isLive() || ! $widget->captures() || ($widget->site_id !== null && $widget->site_id !== $site->id)) {
                return [404, ['ok' => false, 'error' => 'unknown_widget', 'message' => __('Este formulario ya no está disponible.')]];
            }

            return $submit->handle($workspace, $site, $widget, $body, [
                'ip' => $request->ip(),
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 500),
                'country' => PublicSite::country($request),
            ]);
        });
        if ($status === 429) {
            $cors['Retry-After'] = (string) max(1, (int) ($payload['retry_after'] ?? 60));
            unset($payload['retry_after']);
        }

        return response()->json($payload, $status)->withHeaders($cors);
    }

    /**
     * GET /p/{publicKey}/coupons/{coupon} (0.84.0): si la tienda ya creó el cupón que quedó pendiente en el envío. Lo pregunta
     * el mismo navegador unos segundos después; el ID es imposible de adivinar y solo sirve una hora.
     */
    public function coupon(Request $request, string $publicKey, string $coupon): JsonResponse
    {
        [$site, $workspace] = $this->sites->resolve($publicKey) ?? [null, null];
        if ($site === null || $workspace === null) {
            return response()->json(['error' => 'unknown_site'], 404);
        }
        $headers = PublicSite::cors($request, $site) + ['Cache-Control' => 'private, no-store'];
        if (($wait = PublicLimit::attempt([[PublicLimit::network('coupon', $request), (int) config('igr-public.forms.coupon_checks_per_network_per_minute', 60), 60]])) !== null) {
            return PublicLimit::response($wait, [], $headers);
        }
        $body = $this->current->run($workspace, function () use ($workspace, $site, $coupon): ?array {
            $id = PrefixedId::decode(CouponIssued::ID_PREFIX, $coupon);
            $shop = CouponStore::for($site) ?? $site;   // el que se pidió en otra web se crea en la tienda (0.95.0)
            $model = $id !== null ? CouponIssued::query()->where('site_id', $shop->id)->where('created_at', '>=', now()->subHour())->find($id) : null;
            if ($model === null || $model->contact_id === null) {
                return null;
            }
            if ($model->status !== 'active') {
                return ['status' => $model->status === 'pending' ? 'pending' : 'failed'];
            }
            $ready = SubmitWidget::ready($shop, $model);
            if ($ready !== null) {
                SendAskedCoupon::seen($workspace->id, $model->id);
            }

            return $ready === null ? null : ['status' => 'ready'] + $ready;
        });

        return response()->json($body ?? ['error' => 'unknown_coupon'], $body === null ? 404 : 200)->withHeaders($headers);
    }

    /**
     * GET y POST /p/{publicKey}/confirmar/{token}: doble opt-in por correo. El GET solo muestra el botón «Confirmar mi
     * suscripción» (los escáneres de enlaces de los correos abren los enlaces solos); el consentimiento cambia con el POST
     * del botón (0.67.0, B11). Los dos con tope por red (B22).
     */
    public function confirm(Request $request, string $publicKey, string $token, ConfirmDoubleOptIn $confirm): Response
    {
        $headers = ['Cache-Control' => 'no-store, private', 'X-Robots-Tag' => 'noindex'];
        $wait = PublicLimit::attempt([[PublicLimit::network('doi-confirm', $request), (int) config('igr-public.forms.confirm_per_network_per_minute', 30), 60]]);
        if ($wait !== null) {
            return response()->view('onsite.confirm', ['state' => 'busy', 'brand' => '', 'shop' => null], 429)
                ->withHeaders($headers + ['Retry-After' => (string) $wait]);
        }
        [$site, $workspace] = $this->sites->resolve($publicKey) ?? [null, null];
        $data = OptInToken::parse($token);
        if ($site === null || $workspace === null || $data === null || $data['w'] !== $workspace->id) {
            return response()->view('onsite.confirm', ['state' => ConfirmDoubleOptIn::INVALID, 'brand' => $workspace->name ?? '', 'shop' => null], 404)->withHeaders($headers);
        }
        $state = $this->current->run($workspace, fn () => $request->isMethod('POST')
            ? $confirm->handle($workspace, $data['c'], array_filter([
                'widget_id' => OnsiteWidget::ID_PREFIX.'_'.$data['g'],
                'ip_hash' => RecordConsent::evidenceHash($request->ip()),
                'ua_hash' => RecordConsent::evidenceHash($request->userAgent()),
            ]))
            : $confirm->state($data['c']));

        return response()->view('onsite.confirm', [
            'state' => $state,
            'brand' => (string) ($workspace->getAttribute('legal_name') ?: $workspace->name),
            'shop' => $site->getAttribute('url'),
            'action' => '/'.ltrim($request->path(), '/'),
        ], $state === ConfirmDoubleOptIn::INVALID ? 404 : 200)->withHeaders($headers);
    }
}
