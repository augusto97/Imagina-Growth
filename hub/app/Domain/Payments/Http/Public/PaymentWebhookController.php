<?php

declare(strict_types=1);

namespace App\Domain\Payments\Http\Public;

use App\Domain\Payments\Actions\ApplyGatewayPayment;
use App\Domain\Payments\Exceptions\PaymentGatewayException;
use App\Domain\Payments\Models\PaymentAccount;
use App\Domain\Payments\Support\Gateways;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Los avisos de pago de Mercado Pago y Wompi (0.51.0): `/webhooks/pagos/{pasarela}/{cuenta}`. Sin sesión ni CSRF. Lo que
 * dice el aviso nunca basta: la pasarela revisa la firma si la tiene (Wompi) y el pago se consulta otra vez con la llave
 * del negocio; solo cuenta un pago aprobado de un enlace de esa cuenta. Responde 200 a todo lo que no es un pago (para
 * que la pasarela no reintente) y 503 si la pasarela no respondió al consultarlo (para que reintente).
 */
final class PaymentWebhookController
{
    public function __invoke(Request $request, string $provider, string $account, Gateways $gateways, CurrentWorkspace $current, ApplyGatewayPayment $apply): Response
    {
        $id = PrefixedId::decode(PaymentAccount::ID_PREFIX, $account);
        $model = $id !== null ? PaymentAccount::withoutWorkspaceScope()->where('provider', $provider)->find($id) : null;
        $workspace = $model !== null ? Workspace::query()->find($model->workspace_id) : null;
        if ($model === null || $workspace === null) {
            return response('', 404);
        }

        return $current->run($workspace, function () use ($request, $model, $gateways, $apply): Response {
            try {
                $payment = $gateways->for($model->provider)->fromWebhook($model, $request);
            } catch (PaymentGatewayException $e) {
                if ($e->reason === 'invalid_keys') {
                    $model->forceFill(['status' => 'error', 'last_error' => mb_substr($e->getMessage(), 0, 255)])->save();

                    return response('', 200);
                }

                return response('', 503);
            }
            $model->forceFill(['last_event_at' => now()])->save();
            if ($payment !== null) {
                $apply->handle($model, $payment);
            }

            return response('', 200);
        });
    }
}
