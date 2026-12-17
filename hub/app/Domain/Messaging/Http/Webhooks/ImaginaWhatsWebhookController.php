<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Http\Webhooks;

use App\Domain\Messaging\Channels\DriverRegistry;
use App\Domain\Messaging\Channels\ImaginaWhats\ImaginaWhatsSetup;
use App\Domain\Messaging\Channels\ImaginaWhats\ImaginaWhatsSignature;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Sending\WebhookProcessor;
use App\Support\Http\WebhookGuard;
use App\Support\Ids\PrefixedId;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Webhooks de Imagina Whats (`/webhooks/imagina-whats/{cuenta}`): firma `X-Webhook-Signature` sobre el cuerpo crudo
 * con el secreto de la cuenta (5 minutos de tolerancia) y una sola vez por entrega: el `id` del cuerpo firmado (el mismo
 * UUID que `X-Webhook-Delivery-Id`, estable entre reintentos) o, si no viene, el hash del cuerpo. La cabecera no se usa
 * para esto desde la 0.42.0: no va firmada y cambiarla dejaba repetir una entrega capturada dentro de los 5 minutos.
 * Responde rápido: lo pesado (bandeja, agente) va a las colas por los eventos del dominio.
 * Una cuenta borrada o desconectada responde 410 Gone: Imagina Whats apaga ese webhook y deja de insistir.
 */
final class ImaginaWhatsWebhookController
{
    public function __invoke(Request $request, string $account, DriverRegistry $drivers, WebhookProcessor $processor): Response
    {
        $id = PrefixedId::decode(ChannelAccount::ID_PREFIX, $account);
        $model = $id !== null ? ChannelAccount::withoutWorkspaceScope()->where('provider', ChannelAccount::IMAGINA_WHATS)->find($id) : null;
        if ($model === null || $model->status === 'disconnected') {
            return response('', 410);
        }
        $secret = $model->credential('webhook_secret');
        if ($secret === null || ! ImaginaWhatsSignature::valid($request->getContent(), (string) $request->header('X-Webhook-Signature'), $secret)) {
            return WebhookGuard::reject($request, 'imagina_whats', 401);
        }
        if (($limited = WebhookGuard::overAccount($request, 'imagina_whats', (string) $model->id)) !== null) {
            return $limited;
        }
        // 0.43.1: la tarjeta del número dice cuándo llegó el último aviso (también la prueba de Imagina Whats).
        ImaginaWhatsSetup::markSeen($model);
        // Se aparta la entrega **antes** de aplicarla (0.67.0, auditoría C10): dos entregas iguales al mismo tiempo (un
        // reintento mientras la primera sigue) ya no pasan las dos. Si algo falla, se suelta para que el reintento entre.
        $key = self::deliveryKey($model->id, $request->input('id'), $request->getContent());
        if (! Cache::add($key, 1, now()->addDays(4))) { // los reintentos de Imagina Whats llegan hasta 72 h después
            return response('', 200);
        }
        try {
            if ($request->input('event') !== 'webhook.test') {
                $processor->apply($drivers->for(ChannelAccount::IMAGINA_WHATS)->handleWebhook($request, $model), [ChannelAccount::IMAGINA_WHATS], $model);
            }
        } catch (Throwable $e) {
            Cache::forget($key);

            throw $e;
        }

        return response('', 200);
    }

    /** La clave de una entrega: solo lo que va firmado (el `id` del cuerpo o el cuerpo entero). */
    public static function deliveryKey(int|string $accountId, mixed $bodyId, string $rawBody): string
    {
        $delivery = is_string($bodyId) && $bodyId !== '' ? mb_substr($bodyId, 0, 64) : 'b:'.hash('sha256', $rawBody);

        return 'igr:iw:delivery:'.$accountId.':'.$delivery;
    }
}
