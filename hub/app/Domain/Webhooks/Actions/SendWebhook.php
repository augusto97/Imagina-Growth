<?php

declare(strict_types=1);

namespace App\Domain\Webhooks\Actions;

use App\Domain\Webhooks\Models\WebhookDelivery;
use App\Domain\Webhooks\Models\WebhookSubscription;
use App\Domain\Webhooks\Support\WebhookBacklog;
use App\Domain\Webhooks\Support\WebhookText;
use App\Support\Hmac\Signature;
use App\Support\Net\SafeHttp;
use App\Support\Net\UnsafeUrl;
use App\Support\Pii\Pii;
use Illuminate\Http\Client\Response;
use Throwable;

/**
 * Hace el POST de un intento (docs/api-publica.md §9.3): cabeceras `X-IGR-Signature`
 * (`t=…,v1=…`, el mismo esquema del connector), `X-IGR-Event`, `X-IGR-Delivery` y
 * `X-IGR-Attempt`. Éxito = 2xx en menos de 10 s. Si falla, programa el siguiente intento
 * (1 min, 5 min, 30 min, 2 h, 12 h). Si el sistema no responde (0.80.0, `TrackWebhookHealth`), lo que
 * toca enviar se guarda hasta que vuelva (`WebhookBacklog`); solo `$probe` sale, para ver si ya volvió.
 *
 * Durante las 24 horas siguientes a cambiar la clave (0.81.0) cada aviso lleva dos firmas: `X-IGR-Signature` con la nueva y
 * `X-IGR-Signature-Previous` con la anterior. Van en cabeceras aparte porque quien ya recibe lee **un** `v1`: dos en la
 * misma le romperían la lectura. Y si el sistema lo rechaza (todavía tiene la clave anterior y no conoce la segunda
 * cabecera), se le manda otra vez enseguida con la firma de siempre hecha con la anterior.
 */
final class SendWebhook
{
    /** Segundos de espera antes de cada reintento. */
    public const BACKOFF = [60, 300, 1800, 7200, 43200];

    public function __construct(private readonly QueueWebhookDelivery $queue, private readonly TrackWebhookHealth $health) {}

    public function handle(int $deliveryId, bool $probe = false): ?WebhookDelivery
    {
        /** @var WebhookDelivery|null $delivery */
        $delivery = WebhookDelivery::withoutWorkspaceScope()->find($deliveryId);
        if ($delivery === null || $delivery->status_code !== null || $delivery->error !== null) {
            return $delivery;
        }
        /** @var WebhookSubscription|null $sub */
        $sub = WebhookSubscription::withoutWorkspaceScope()->find($delivery->subscription_id);
        if ($sub === null) {
            return null;
        }
        if ($sub->waits() && ! $probe && $delivery->kind !== 'ping' && $delivery->kind !== 'replay') {
            WebhookBacklog::hold($delivery);

            return $delivery;
        }

        $body = WebhookText::fill($sub, $delivery);
        $started = microtime(true);
        $status = null;
        $error = null;
        try {
            // Resuelve el DNS ahora y conecta a la IP revisada: nada de redes internas ni DNS rebinding (S5).
            $request = SafeHttp::for($sub->url);
        } catch (UnsafeUrl $e) {
            $request = null;
            $error = $e->reason === 'dns_unresolved' ? 'dns_unresolved' : 'url_not_public';
        }
        if ($request !== null) {
            $previous = $sub->previousSecret();
            $post = fn (string $secret, array $extra = []): Response => (clone $request)->timeout(10)->connectTimeout(5)
                ->withHeaders([
                    'User-Agent' => 'ImaginaGrowth-Webhooks/1.0',
                    'X-IGR-Signature' => Signature::sign($secret, $body),
                    'X-IGR-Event' => $delivery->event,
                    'X-IGR-Delivery' => 'whd_'.$delivery->id,
                    'X-IGR-Attempt' => (string) $delivery->attempt,
                ] + $extra)
                ->withBody($body, 'application/json')
                ->post($sub->url);
            try {
                $response = $post($sub->secret, $previous === null ? [] : ['X-IGR-Signature-Previous' => Signature::sign($previous, $body)]);
                if ($previous !== null && self::rejected($response->status())) {
                    $response = $post($previous);
                }
                $status = $response->status();
                if (! $response->successful()) {
                    $error = 'HTTP '.$status;
                }
            } catch (Throwable $e) {
                $error = mb_substr(Pii::scrub(class_basename($e).': '.$e->getMessage()), 0, 255);
            }
        }
        $delivery->forceFill([
            'status_code' => $status, 'duration_ms' => (int) round((microtime(true) - $started) * 1000),
            'error' => $error, 'next_attempt_at' => null,
        ])->save();

        if ($delivery->kind === 'ping') {
            // Una prueba que sale bien también dice que ya volvió: lo guardado empieza a salir.
            if ($error === null && $sub->status === WebhookSubscription::FAILING) {
                $this->health->ok($sub);
            }

            return $delivery;
        }
        if ($error === null) {
            $this->health->ok($sub);

            return $delivery;
        }

        // Reintentos automáticos solo para entregas de eventos (no para reenvíos manuales ni pruebas).
        $retries = in_array($delivery->kind, ['event', 'retry'], true);
        $wait = self::BACKOFF[$delivery->attempt - 1] ?? null;
        $this->health->failed($sub, $error, $status, $retries && $wait === null);
        if ($retries && ($wait !== null || $sub->waits())) {
            $this->queue->handle($sub, $delivery->event, $delivery->event_id, (string) $delivery->payload, 'retry', $delivery->attempt + 1, now()->addSeconds($wait ?? 0), $delivery->contact_id);
        }

        return $delivery;
    }

    /** Contestó que no (también con un error propio al no reconocer la firma); de 502 en adelante, está caído. */
    private static function rejected(int $status): bool
    {
        return $status >= 400 && $status <= 500 && $status !== 429;
    }
}
