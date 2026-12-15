<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Channels\Drivers;

use App\Domain\Messaging\Channels\ChannelCapabilities;
use App\Domain\Messaging\Channels\ChannelDriver;
use App\Domain\Messaging\Channels\Data\InboundMessage;
use App\Domain\Messaging\Channels\Data\OutgoingMessage;
use App\Domain\Messaging\Channels\Data\SendResult;
use App\Domain\Messaging\Channels\Data\StatusUpdate;
use App\Domain\Messaging\Channels\Data\WebhookBatch;
use App\Domain\Messaging\Channels\Sms\InfobipApi;
use App\Domain\Messaging\Channels\Sms\ProviderError;
use App\Domain\Messaging\Channels\Sms\SmsSender;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Support\SmsRates;
use App\Domain\Messaging\Support\WebhookUrlToken;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Throwable;

/**
 * SMS por Infobip con la cuenta del cliente (0.58.0, modulos.md M07). Envía por `POST /sms/3/messages` con el ID del
 * mensaje del hub en `destinations[].messageId` (así un reintento no duplica si el cliente tiene la idempotencia de
 * Infobip encendida: https://www.infobip.com/docs/developer-resources/api-fundamentals/idempotent-message-sending) y la
 * URL de los reportes en `webhooks.delivery.url`. Los reportes de entrega
 * (https://www.infobip.com/docs/api/channels/sms/logs-and-status-reports/receive-outbound-sms-message-report-v3) y los
 * entrantes (`MO_JSON_2`, https://www.infobip.com/docs/api/channels/sms/inbound-sms/receive-inbound-sms-messages)
 * llegan a `/webhooks/infobip/{cuenta}/{token}`: Infobip no firma los webhooks por solicitud
 * (https://www.infobip.com/docs/developer-resources/api-fundamentals/webhooks), por eso la URL lleva el token.
 */
final class InfobipSmsDriver implements ChannelDriver
{
    public const PROVIDER = 'infobip';

    /** Grupos de estado de Infobip que son un fallo final (los demás no cambian nada). */
    private const FAILED_GROUPS = ['UNDELIVERABLE', 'REJECTED', 'EXPIRED'];

    /** El reintento de un mensaje ya aceptado (idempotencia): no pisa el estado del original. */
    private const DUPLICATE_STATUS = 'REJECTED_DUPLICATE_MESSAGE_ID';

    public function send(ChannelAccount $account, OutgoingMessage $message): SendResult
    {
        $baseUrl = $account->credential('base_url');
        $apiKey = $account->credential('api_key');
        $from = $account->credential('from');
        if ($baseUrl === null || $apiKey === null || $from === null) {
            return SendResult::failed(__('Faltan los datos de Infobip en la cuenta.'), 'not_configured');
        }
        $to = SmsSender::forApi($message->to);
        if (preg_match('/^\d{7,15}$/', $to) !== 1) {
            return SendResult::failed(__('El número del destino no es válido.'), 'invalid_number');
        }
        $body = ['messages' => [[
            'sender' => SmsSender::forApi($from),
            'destinations' => [['to' => $to, 'messageId' => $message->messageId]],
            'content' => ['text' => (string) $message->text],
            'webhooks' => [
                'delivery' => ['url' => WebhookUrlToken::url($account, self::PROVIDER)],
                'contentType' => 'application/json',
            ],
        ]]];
        try {
            $response = InfobipApi::client($baseUrl, $apiKey)->post(InfobipApi::SEND_PATH, $body);
        } catch (ConnectionException) {
            return SendResult::failed(__('Sin conexión con Infobip.'), 'connection', true);
        }
        if ($response->successful()) {
            $item = $response->json('messages.0');
            $item = is_array($item) ? $item : [];
            $group = strtoupper((string) ($item['status']['groupName'] ?? ''));
            if (in_array($group, self::FAILED_GROUPS, true)) {
                // Rechazado al recibirlo: número inválido, sin saldo, remitente no registrado… No se reintenta.
                return SendResult::failed(ProviderError::message($item['status']['description'] ?? null) ?? __('Infobip rechazó el SMS.'),
                    ProviderError::code($item['status']['name'] ?? null, $group));
            }
            $id = $item['messageId'] ?? null;

            return SendResult::sent(is_string($id) && $id !== '' ? $id : $message->messageId);
        }
        $error = InfobipApi::error($response);
        $status = $response->status();
        $reason = match (true) {
            in_array($status, [401, 403], true) => __('Infobip rechazó la clave (:status). Revisa que siga activa y con el permiso sms:message:send.', ['status' => $status]),
            default => $error['message'] ?? __('Infobip respondió :status', ['status' => $status]),
        };

        return SendResult::failed($reason, $error['code'], $response->serverError() || $status === 429);
    }

    public function handleWebhook(Request $request, ?ChannelAccount $account): WebhookBatch
    {
        $batch = new WebhookBatch;
        $results = $request->input('results');
        if (! is_array($results)) {
            return $batch;
        }
        foreach ($results as $result) {
            if (! is_array($result)) {
                continue;
            }
            if (is_array($result['status'] ?? null)) {
                $update = $this->status($result);
                if ($update !== null) {
                    $batch->statuses[] = ['account' => $account?->external_id, 'update' => $update];
                }
            } elseif (is_string($result['from'] ?? null) && is_string($result['messageId'] ?? null)) {
                $batch->inbound[] = ['account' => $account?->external_id, 'message' => new InboundMessage(
                    SmsSender::international($result['from']), $result['messageId'], 'text', self::time($result['receivedAt'] ?? null),
                    is_string($result['text'] ?? null) ? $result['text'] : null,
                    recipientId: is_string($result['to'] ?? null) ? $result['to'] : null,
                )];
            }
        }

        return $batch;
    }

    /**
     * Un reporte de entrega: DELIVERED → delivered; UNDELIVERABLE, REJECTED o EXPIRED → failed con el motivo;
     * PENDING (y ACCEPTED) no cambian nada.
     *
     * @param  array<string, mixed>  $result
     */
    private function status(array $result): ?StatusUpdate
    {
        $id = $result['messageId'] ?? null;
        $status = (array) $result['status'];
        $name = (string) ($status['name'] ?? '');
        if (! is_string($id) || $id === '' || $name === self::DUPLICATE_STATUS) {
            return null;
        }
        $group = strtoupper((string) ($status['groupName'] ?? ''));
        $at = self::time($result['doneAt'] ?? null);
        if ($group === 'DELIVERED') {
            return new StatusUpdate($id, 'delivered', $at);
        }
        if (! in_array($group, self::FAILED_GROUPS, true)) {
            return null;
        }
        $error = is_array($result['error'] ?? null) ? $result['error'] : [];
        $errorName = (string) ($error['name'] ?? '');
        $description = $status['description'] ?? null;
        $detail = $errorName !== '' && $errorName !== 'NO_ERROR' && is_string($error['description'] ?? null) ? $error['description'] : null;
        $reason = trim((is_string($description) ? $description : '').($detail !== null ? '. '.$detail : ''), '. ');

        return new StatusUpdate($id, 'failed', $at, ProviderError::message($reason) ?? (string) __('Infobip no pudo entregar el SMS'),
            ProviderError::code($errorName !== '' && $errorName !== 'NO_ERROR' ? $errorName : $name, $group));
    }

    /** Las fechas de Infobip (`2019-11-09T16:00:00.000+0000`); sin fecha o mal escrita, ahora. */
    private static function time(mixed $value): CarbonImmutable
    {
        if (is_string($value) && $value !== '') {
            try {
                return CarbonImmutable::parse($value);
            } catch (Throwable) {
                // se usa la hora de llegada
            }
        }

        return CarbonImmutable::now();
    }

    public function syncTemplates(ChannelAccount $account): int
    {
        return 0;
    }

    /** Un mensaje de una parte a la tarifa de lista de Infobip para el país (`SmsRates`). */
    public function estimateCost(ChannelAccount $account, string $country, MessageKind $kind): float
    {
        return SmsRates::usd(self::PROVIDER, $country);
    }

    public function capabilities(): ChannelCapabilities
    {
        return ChannelCapabilities::basic(true, (int) config('igr-messaging.infobip.rate_per_second', 10), 1600);
    }
}
