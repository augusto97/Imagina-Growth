<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Channels\Drivers;

use App\Domain\Messaging\Channels\ChannelCapabilities;
use App\Domain\Messaging\Channels\ChannelDriver;
use App\Domain\Messaging\Channels\Data\InboundMessage;
use App\Domain\Messaging\Channels\Data\OutgoingMessage;
use App\Domain\Messaging\Channels\Data\SendResult;
use App\Domain\Messaging\Channels\Data\WebhookBatch;
use App\Domain\Messaging\Channels\LostAnswer;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Support\ChannelFault;
use App\Support\Net\SafeHttp;
use App\Support\Net\UnsafeUrl;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;

/**
 * Zender: WhatsApp no oficial (cumplimiento.md §5.2). Solo conversaciones 1:1 y
 * transaccionales de bajo volumen, con topes fijos por hora y por día y nunca
 * marketing (SendPolicy lo niega antes de llegar aquí). Solo texto: las
 * plantillas de WhatsApp se envían ya compuestas.
 *
 * Habla con la API **anterior** de Zender (`POST /api/send/whatsapp` con el campo `secret`, y el aviso con el campo
 * `secret` que genera Zender y el dueño pega en la tarjeta del canal). Las versiones actuales de Zender quitaron esa
 * API (Bearer, `/api/v1/…` y avisos firmados con `X-Webhook-Signature`): ahí `/api/send/whatsapp` responde 404 y el
 * envío falla con `NEW_API` y un motivo en palabras que lo dice (revisión 2026-12). El aviso solo lleva a la bandeja
 * los de `type = whatsapp`: el mismo teléfono Android también manda SMS, USSD y notificaciones.
 */
final class ZenderDriver implements ChannelDriver
{
    /** Código del fallo cuando la instalación de Zender ya no tiene la API anterior. */
    public const NEW_API = 'zender_new_api';

    public function send(ChannelAccount $account, OutgoingMessage $message): SendResult
    {
        if ($message->isMarketing) {
            return SendResult::failed((string) __('La conexión no oficial de WhatsApp no permite marketing.'), 'unofficial_marketing');
        }
        $base = $account->credential('base_url');
        $secret = $account->credential('api_secret');
        $device = $account->credential('account_id');
        if ($base === null || $secret === null || $device === null) {
            return SendResult::failed((string) __('Faltan los datos de Zender en la cuenta.'), 'not_configured');
        }
        $url = rtrim($base, '/').'/api/send/whatsapp';
        try {
            // La instalación de Zender la elige el cliente: solo direcciones públicas (S5).
            $request = SafeHttp::for($url, httpsOnly: false);
        } catch (UnsafeUrl $e) {
            return SendResult::failed($e->getMessage(), $e->reason);
        }
        try {
            $response = $request->asForm()->timeout(20)->acceptJson()->post($url, [
                'secret' => $secret,
                'account' => $device,
                'recipient' => $message->to,
                'type' => 'text',
                'message' => (string) $message->text,
            ]);
        } catch (ConnectionException $e) {
            return LostAnswer::http('Zender', $e, (string) __('Sin conexión con Zender: :msg', ['msg' => $e->getMessage()]));
        }
        $id = $response->json('data.messageId') ?? $response->json('data.id');
        if ($response->successful() && (int) $response->json('status', 200) === 200 && is_scalar($id)) {
            if ($account->last_error === self::newApiProblem()) {
                $account->forceFill(['last_error' => null])->save();
            }

            return SendResult::sent((string) $id);
        }
        if (self::isNewApi($response)) {
            // También en la tarjeta del canal: así el dueño ve por qué no sale nada sin abrir cada mensaje.
            $account->forceFill(['last_error' => self::newApiProblem()])->save();

            return SendResult::failed(self::newApiProblem(), self::NEW_API);
        }
        $error = $response->json('message');

        return SendResult::failed(is_string($error) && trim($error) !== '' ? $error : (string) __('Zender respondió :status', ['status' => $response->status()]), (string) $response->status(), $response->serverError(),
            // Zender contesta 200 con el estado de verdad en el cuerpo: 401 y 403 son del secreto (0.77.0).
            in_array($response->json('status'), [401, 403], true) ? ChannelFault::AUTH : null);
    }

    /**
     * ¿La instalación ya no tiene la API anterior? Las versiones actuales de Zender responden 404 (o 405) en
     * `/api/send/whatsapp`, o contestan con su sobre de error nuevo (`{"error": {"code": …}}`), que la anterior no usa.
     */
    public static function isNewApi(Response $response): bool
    {
        if (in_array($response->status(), [404, 405], true)) {
            return true;
        }
        $error = $response->json('error');

        return is_array($error) && is_string($error['code'] ?? null);
    }

    /** El motivo en palabras para el dueño: por qué no sale nada y qué puede hacer. */
    public static function newApiProblem(): string
    {
        return (string) __('Tu instalación de Zender usa una versión nueva de su API, que Imagina Growth todavía no admite: solo funciona con la versión anterior de Zender (la de «/api/send/whatsapp»). Mientras tanto, conecta tu número con Imagina Whats o con WhatsApp oficial, o revisa que la URL sea la de tu instalación de Zender.');
    }

    public function handleWebhook(Request $request, ?ChannelAccount $account): WebhookBatch
    {
        $batch = new WebhookBatch;
        $data = (array) $request->input('data', []);
        // Solo WhatsApp: un SMS, una respuesta USSD o una notificación del mismo teléfono no es un chat (ni se responde
        // por WhatsApp). «Cada aviso trae `type` y `data`: revisa el tipo y procesa los datos» (documentación de Zender).
        if ($request->input('type') === 'whatsapp' && isset($data['phone']) && is_scalar($data['phone']) && (string) $data['phone'] !== '') {
            $batch->inbound[] = ['account' => $account?->external_id, 'message' => new InboundMessage(
                '+'.ltrim((string) $data['phone'], '+'),
                (string) ($data['id'] ?? $data['wid'] ?? self::fallbackId($data)),
                'text',
                isset($data['timestamp']) ? CarbonImmutable::createFromTimestamp((int) $data['timestamp']) : CarbonImmutable::now(),
                isset($data['message']) ? (string) $data['message'] : null,
            )];
        }

        return $batch;
    }

    /**
     * Zender a veces no manda el ID del mensaje (0.67.0, auditoría C11): antes se inventaba uno al azar y cada reintento
     * creaba otro mensaje. Ahora sale del teléfono, la hora y el texto, así que el reintento es el mismo mensaje. Sin
     * hora, la del minuto en curso (un reintento inmediato se reconoce; el mismo texto otro minuto es un mensaje nuevo).
     *
     * @param  array<array-key, mixed>  $data
     */
    private static function fallbackId(array $data): string
    {
        $at = isset($data['timestamp']) && is_scalar($data['timestamp']) ? (string) $data['timestamp'] : now()->format('YmdHi');
        $text = isset($data['message']) && is_scalar($data['message']) ? (string) $data['message'] : '';

        return 'zd_'.substr(hash('sha256', (is_scalar($data['phone']) ? (string) $data['phone'] : '').'|'.$at.'|'.$text), 0, 40);
    }

    public function syncTemplates(ChannelAccount $account): int
    {
        return 0;
    }

    public function estimateCost(ChannelAccount $account, string $country, MessageKind $kind): float
    {
        return 0.0;
    }

    /** WhatsApp Web por Zender: solo texto (sin plantillas, botones, listas ni archivos): las opciones salen numeradas. */
    public function capabilities(): ChannelCapabilities
    {
        return new ChannelCapabilities(
            official: false, marketing: false, templates: false, freeText: true, buttons: false, lists: false,
            templateButtons: false, templateMediaHeader: false, media: [], location: false, contactCard: false, reactions: false,
            window24h: false, maxText: 4096, ratePerSecond: 1,
        );
    }
}
