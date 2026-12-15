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
use App\Domain\Messaging\Channels\Sms\BulkGateApi;
use App\Domain\Messaging\Channels\Sms\SmsSender;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Support\SmsRates;
use App\Domain\Messaging\Support\SmsText;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;

/**
 * SMS por BulkGate con la aplicación de API del cliente (0.58.0, modulos.md M07; fuentes en `BulkGateApi`). El
 * marketing va por la ruta promocional y lo demás por la transaccional: BulkGate prohíbe las promociones por la
 * transaccional. Los reportes de entrega y las respuestas llegan a la misma URL, que el cliente pega en la aplicación de
 * API (`Settings` → `Web hooks` → `Delivery reports`): uno por uno por GET o en lote por POST con JSON si marca
 * `Bulk DLRs - bulk request` (https://www.bulkgate.com/en/docs/api-administration-tokens/api-delivery-confirmations-and-incoming-sms/
 * y https://www.bulkgate.com/en/docs/api-administration-tokens/api-bulk-delivery-confirmations-and-incoming-sms/).
 * BulkGate no los firma: la URL lleva el token (`WebhookUrlToken`).
 */
final class BulkGateSmsDriver implements ChannelDriver
{
    public const PROVIDER = 'bulkgate';

    /** Estados de un destinatario que BulkGate aceptó (se envía ahora, a su hora o cuando libere el tope de la API). */
    private const ACCEPTED = ['accepted', 'scheduled', 'sent', 'paused_in_outbox', 'scheduled_to_next_day'];

    /** Códigos de los reportes: 1 entregado, 2 en cola del operador (no es final), 3 no entregado, 10 entrante. */
    private const STATUS_DELIVERED = 1;

    private const STATUS_FAILED = 3;

    private const STATUS_INBOUND = 10;

    /** El tope por hora de los mensajes transaccionales de una cuenta nueva: se vuelve a intentar en la próxima hora. */
    private const HOURLY_QUOTA = 'an_hourly_transaction_messages_quota_has_been_exhausted';

    /** El código que queda en el mensaje aplazado por ese tope (el de BulkGate no cabe en `error_code`). */
    private const HOURLY_QUOTA_CODE = 'hourly_quota';

    /** Las fechas de los reportes van en hora de Europa Central («CET», `YYMMDDHHMM`) **[verificar el horario de verano]**. */
    private const REPORT_TIMEZONE = 'Europe/Prague';

    public function send(ChannelAccount $account, OutgoingMessage $message): SendResult
    {
        $applicationId = $account->credential('application_id');
        $token = $account->credential('application_token');
        $senderType = $account->credential('sender_id');
        if ($applicationId === null || $token === null || $senderType === null) {
            return SendResult::failed(__('Faltan los datos de BulkGate en la cuenta.'), 'not_configured');
        }
        $to = SmsSender::forApi($message->to);
        if (preg_match('/^\d{7,15}$/', $to) !== 1) {
            return SendResult::failed(__('El número del destino no es válido.'), 'invalid_number');
        }
        $text = (string) $message->text;
        $sms = array_filter([
            'sender_id' => $senderType,
            'sender_id_value' => ($value = $account->credential('sender_value')) !== null ? SmsSender::forApi($value) : null,
            'unicode' => SmsText::measure($text)['encoding'] === 'UCS-2',
        ], fn ($v) => $v !== null);
        $body = BulkGateApi::credentials($applicationId, $token) + ['number' => [$to], 'text' => $text, 'channel' => ['sms' => $sms]];
        try {
            $response = BulkGateApi::post($message->isMarketing ? BulkGateApi::PROMOTIONAL_PATH : BulkGateApi::TRANSACTIONAL_PATH, $body);
        } catch (ConnectionException) {
            return SendResult::failed(__('Sin conexión con BulkGate.'), 'connection', true);
        }
        $status = $response->status();
        if ($response->successful()) {
            $item = $response->json('data.response.0');
            $item = is_array($item) ? $item : [];
            $state = (string) ($item['status'] ?? '');
            $id = $item['message_id'] ?? $item['sms_id'] ?? null;
            if (in_array($state, self::ACCEPTED, true) && is_string($id) && $id !== '') {
                return SendResult::sent($id);
            }
            $error = BulkGateApi::error($item, $status);

            return SendResult::failed($error['message'] ?? __('BulkGate no aceptó el SMS (:status).', ['status' => $state !== '' ? $state : $status]), $error['code']);
        }
        $json = $response->json();
        $json = is_array($json) ? $json : [];
        if (($json['type'] ?? null) === self::HOURLY_QUOTA) {
            return SendResult::later(CarbonImmutable::now()->addHour()->startOfHour(), __('BulkGate llegó al tope de mensajes por hora de una cuenta nueva.'), self::HOURLY_QUOTA_CODE);
        }
        $error = BulkGateApi::error($json, $status);
        $reason = match (true) {
            in_array($status, [401, 403], true) => __('BulkGate rechazó el ID o el token de la aplicación (:status). Revisa que la aplicación siga activa.', ['status' => $status]),
            default => $error['message'] ?? __('BulkGate respondió :status', ['status' => $status]),
        };

        return SendResult::failed($reason, $error['code'], $response->serverError() || $status === 429);
    }

    public function handleWebhook(Request $request, ?ChannelAccount $account): WebhookBatch
    {
        $batch = new WebhookBatch;
        foreach (self::records($request) as $record) {
            $status = is_numeric($record['status'] ?? null) ? (int) $record['status'] : null;
            if ($status === self::STATUS_INBOUND && is_string($record['from'] ?? null) && $record['from'] !== '') {
                $text = is_string($record['message'] ?? null) ? $record['message'] : null;
                $batch->inbound[] = ['account' => $account?->external_id, 'message' => new InboundMessage(
                    SmsSender::international($record['from']), self::inboundId($account, $record), 'text', CarbonImmutable::now(), $text,
                    recipientId: is_string($record['to'] ?? null) ? $record['to'] : null,
                )];

                continue;
            }
            $id = is_scalar($record['smsID'] ?? null) ? self::messageId((string) $record['smsID']) : '';
            if ($id === '' || ! in_array($status, [self::STATUS_DELIVERED, self::STATUS_FAILED], true)) {
                continue; // 2 (en cola del operador) llega otra vez con el estado final; 13 es de Viber
            }
            $at = self::time($record['date'] ?? null);
            $batch->statuses[] = ['account' => $account?->external_id, 'update' => $status === self::STATUS_DELIVERED
                ? new StatusUpdate($id, 'delivered', $at)
                : new StatusUpdate($id, 'failed', $at, (string) __('BulkGate no pudo entregar el SMS: el número no existe o no está disponible.'), (string) self::STATUS_FAILED)];
        }

        return $batch;
    }

    /**
     * Los registros del aviso: uno por GET (la consulta), una lista por POST con JSON (lote) o uno por POST de
     * formulario.
     *
     * @return list<array<string, mixed>>
     */
    private static function records(Request $request): array
    {
        if ($request->isMethod('GET')) {
            return [$request->query()];
        }
        $json = $request->json()->all();
        if ($json === []) {
            return [$request->all()]; // un POST de formulario
        }

        return array_is_list($json) ? array_values(array_filter($json, 'is_array')) : [$json];
    }

    /**
     * El ID del mensaje de un reporte. Un SMS largo trae sus partes como `{id}_1`… además de `{id}` (el ejemplo de
     * la respuesta promocional): la parte cuenta para el mensaje entero **[verificar qué `smsID` trae el reporte]**.
     */
    private static function messageId(string $smsId): string
    {
        return (string) preg_replace('/_\d+$/', '', trim($smsId));
    }

    /**
     * BulkGate no da un ID a las respuestas: una huella de la cuenta, el número, el texto, sus detalles y el minuto, para
     * que un aviso repetido no entre dos veces **[verificar si BulkGate reintenta]**.
     *
     * @param  array<string, mixed>  $record
     */
    private static function inboundId(?ChannelAccount $account, array $record): string
    {
        $parts = [(string) $account?->id];
        foreach (['from', 'to', 'message', 'smsdetails'] as $key) {
            $parts[] = is_scalar($record[$key] ?? null) ? (string) $record[$key] : '';
        }
        $parts[] = CarbonImmutable::now()->format('YmdHi');

        return 'bg-in-'.substr(hash('sha256', implode('|', $parts)), 0, 40);
    }

    /** La hora de entrega de `date` (`YYMMDDHHMM;YYMMDDHHMM`: envío y entrega); sin ella, ahora. */
    private static function time(mixed $value): CarbonImmutable
    {
        $parts = is_string($value) ? explode(';', $value) : [];
        $last = trim((string) end($parts));
        if (preg_match('/^\d{10}$/', $last) === 1) {
            $at = CarbonImmutable::createFromFormat('ymdHi', $last, self::REPORT_TIMEZONE);
            if ($at instanceof CarbonImmutable) {
                return $at->startOfMinute()->utc();
            }
        }

        return CarbonImmutable::now();
    }

    public function syncTemplates(ChannelAccount $account): int
    {
        return 0;
    }

    /**
     * Un mensaje de una parte a la tarifa de lista de BulkGate para el país (`SmsRates`). El `price` de sus reportes va
     * en créditos, no en USD: no se usa.
     */
    public function estimateCost(ChannelAccount $account, string $country, MessageKind $kind): float
    {
        return SmsRates::usd(self::PROVIDER, $country);
    }

    public function capabilities(): ChannelCapabilities
    {
        return ChannelCapabilities::basic(true, (int) config('igr-messaging.bulkgate.rate_per_second', 10), 1600);
    }
}
