<?php

declare(strict_types=1);

namespace App\Domain\Payments\Http\Public;

use App\Domain\Payments\Actions\ApplyGatewayPayment;
use App\Domain\Payments\Actions\ConfirmPaymentKeys;
use App\Domain\Payments\Exceptions\PaymentGatewayException;
use App\Domain\Payments\Models\PaymentAccount;
use App\Domain\Payments\Support\Gateways;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Http\WebhookGuard;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Los avisos de pago de Mercado Pago y Wompi (0.51.0): `/webhooks/pagos/{pasarela}/{cuenta}`. Sin sesión ni CSRF. Lo que
 * dice el aviso nunca basta: la pasarela revisa la firma si la tiene y el pago se consulta otra vez con la llave del
 * negocio; solo cuenta un pago aprobado de un enlace de esa cuenta. Responde 200 a todo lo que no es un pago (para que la
 * pasarela no reintente) y 503 si la pasarela no respondió al consultarlo (para que reintente).
 *
 * 0.67.0 (auditoría C5/B17): la firma mala (o una cuenta que no existe) cuenta por red (`WebhookGuard`) sin consultar
 * nada; lo demás tiene un tope por cuenta (`igr-hooks.per_minute.payments`). Un aviso nunca apaga la cuenta: si la
 * pasarela rechaza la llave al consultar el pago, `ConfirmPaymentKeys` lo confirma con la cuenta misma antes de marcarla.
 * El último aviso (`last_event_at`) se anota solo con un pago que la pasarela devolvió.
 *
 * 0.69.9: un aviso firmado (Wompi) cuyo pago no se puede consultar (`lookup_failed`) responde 503 para que la pasarela
 * lo repita (y `ConfirmPaymentKeys` revisa la llave privada); uno sin firma que da 401 o 403 sigue
 * respondiendo 200, porque puede ser el ID de otro vendedor. Si sumar o revisar los pagos del enlace falla
 * (`ApplyGatewayPayment`), también 503.
 */
final class PaymentWebhookController
{
    public function __invoke(Request $request, string $provider, string $account, Gateways $gateways, CurrentWorkspace $current, ApplyGatewayPayment $apply, ConfirmPaymentKeys $confirm): Response
    {
        $id = PrefixedId::decode(PaymentAccount::ID_PREFIX, $account);
        $model = $id !== null ? PaymentAccount::withoutWorkspaceScope()->where('provider', $provider)->find($id) : null;
        $workspace = $model !== null ? Workspace::query()->find($model->workspace_id) : null;
        if ($model === null || $workspace === null) {
            return WebhookGuard::reject($request, 'payments', 404);
        }
        $gateway = $gateways->for($model->provider);
        if (! $gateway->authentic($model, $request)) {
            return WebhookGuard::reject($request, 'payments', 401);
        }
        if (($limited = WebhookGuard::overAccount($request, 'payments', (string) $model->id)) !== null) {
            return $limited;
        }

        return $current->run($workspace, function () use ($request, $model, $gateway, $apply, $confirm): Response {
            try {
                $payment = $gateway->fromWebhook($model, $request);
                if ($payment !== null) {
                    $model->forceFill(['last_event_at' => now()])->save();
                    $apply->handle($model, $payment);
                }
            } catch (PaymentGatewayException $e) {
                if (in_array($e->reason, ['invalid_keys', 'lookup_failed'], true)) {
                    $confirm->handle($model);
                }

                return response('', $e->reason === 'invalid_keys' ? 200 : 503);
            }

            return response('', 200);
        });
    }
}
