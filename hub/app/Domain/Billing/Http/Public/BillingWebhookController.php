<?php

declare(strict_types=1);

namespace App\Domain\Billing\Http\Public;

use App\Domain\Billing\Exceptions\BillingGatewayException;
use App\Domain\Billing\Gateways\BillingGateways;
use App\Domain\Billing\Jobs\ProcessBillingEventJob;
use App\Support\Http\WebhookGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Los avisos de Mercado Pago y PayPal sobre lo que cobra la plataforma (0.74.0): `POST /webhooks/cobros/{pasarela}`. Sin
 * sesión ni CSRF. Se revisa la firma, se deja en la cola qué hay que mirar y se responde: lo que pasó se consulta después
 * con nuestras llaves (`ProcessBillingEventJob`), así que un aviso falso no cobra ni paga nada.
 */
final class BillingWebhookController
{
    public function __invoke(Request $request, string $provider, BillingGateways $gateways): Response
    {
        $gateway = $gateways->get($provider);
        if (! $gateway->configured()) {
            return WebhookGuard::reject($request, 'billing', 404);
        }
        try {
            $authentic = $gateway->authentic($request);
        } catch (BillingGatewayException) {
            return response('', 503); // No se pudo revisar la firma: que lo repita.
        }
        if (! $authentic) {
            return WebhookGuard::reject($request, 'billing', 401);
        }
        if (($limited = WebhookGuard::overAccount($request, 'billing', $provider)) !== null) {
            return $limited;
        }
        Cache::put('igr:billing:webhook:'.$provider, now()->getTimestamp(), now()->addDays(90));
        $event = $gateway->event($request);
        if ($event !== null) {
            ProcessBillingEventJob::dispatch($provider, $event->kind, $event->id)->onQueue('default');
        }

        return response('', 200);
    }
}
