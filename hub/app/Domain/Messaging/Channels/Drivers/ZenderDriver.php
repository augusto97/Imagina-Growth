<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Channels\Drivers;

use App\Domain\Messaging\Channels\ChannelCapabilities;
use App\Domain\Messaging\Channels\ChannelDriver;
use App\Domain\Messaging\Channels\Data\InboundMessage;
use App\Domain\Messaging\Channels\Data\OutgoingMessage;
use App\Domain\Messaging\Channels\Data\SendResult;
use App\Domain\Messaging\Channels\Data\WebhookBatch;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Support\Net\SafeHttp;
use App\Support\Net\UnsafeUrl;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;

/**
 * Zender: WhatsApp no oficial (cumplimiento.md §5.2). Solo conversaciones 1:1 y
 * transaccionales de bajo volumen, con topes fijos por hora y por día y nunca
 * marketing (SendPolicy lo niega antes de llegar aquí). Solo texto: las
 * plantillas de WhatsApp se envían ya compuestas. API **[verificar]** contra la
 * instalación de Zender del cliente.
 */
final class ZenderDriver implements ChannelDriver
{
    public function send(ChannelAccount $account, OutgoingMessage $message): SendResult
    {
        if ($message->isMarketing) {
            return SendResult::failed(__('La conexión no oficial de WhatsApp no permite marketing.'), 'unofficial_marketing');
        }
        $base = $account->credential('base_url');
        $secret = $account->credential('api_secret');
        $device = $account->credential('account_id');
        if ($base === null || $secret === null || $device === null) {
            return SendResult::failed(__('Faltan los datos de Zender en la cuenta.'), 'not_configured');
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
            return SendResult::failed(__('Sin conexión con Zender: :msg', ['msg' => $e->getMessage()]), 'connection', true);
        }
        $id = $response->json('data.messageId') ?? $response->json('data.id');
        if ($response->successful() && (int) $response->json('status', 200) === 200 && is_scalar($id)) {
            return SendResult::sent((string) $id);
        }
        $error = $response->json('message');

        return SendResult::failed(is_string($error) ? $error : __('Zender respondió :status', ['status' => $response->status()]), (string) $response->status(), $response->serverError());
    }

    public function handleWebhook(Request $request, ?ChannelAccount $account): WebhookBatch
    {
        $batch = new WebhookBatch;
        $data = (array) $request->input('data', []);
        if (($request->input('type') === 'whatsapp' || isset($data['phone'])) && isset($data['phone'])) {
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
