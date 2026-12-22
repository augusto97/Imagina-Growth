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
use App\Domain\Messaging\Channels\LostAnswer;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Support\ContactLinkToken;
use App\Domain\Messaging\Support\TwilioOptOut;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * SMS por Twilio (opcional, M07): respaldo, OTP o clientes que lo pidan. Los estados llegan solos (`StatusCallback` en
 * cada envío) a `/webhooks/twilio/{cuenta}`; las respuestas y las bajas llegan a esa misma URL solo si el cliente la pega
 * en su número de Twilio («A message comes in»), porque Twilio las manda a la URL configurada en el número o en el
 * Messaging Service (https://www.twilio.com/docs/messaging/guides/webhook-request). El error 21610 (la persona respondió
 * STOP) revoca su marketing por SMS (`TwilioOptOut`, 0.69.9).
 */
final class TwilioSmsDriver implements ChannelDriver
{
    public const PROVIDER = 'twilio';

    /** La URL de los avisos de la cuenta: los estados de cada envío y, pegada en el número, los entrantes. */
    public static function webhookUrl(ChannelAccount $account): string
    {
        return ContactLinkToken::base().'/webhooks/twilio/'.$account->publicId();
    }

    public function send(ChannelAccount $account, OutgoingMessage $message): SendResult
    {
        $sid = $account->credential('account_sid');
        $token = $account->credential('auth_token');
        if ($sid === null || $token === null) {
            return SendResult::failed(__('Faltan los datos de Twilio en la cuenta.'), 'not_configured');
        }
        $form = array_filter([
            'To' => $message->to,
            'Body' => (string) $message->text,
            'From' => $account->credential('from'),
            'MessagingServiceSid' => $account->credential('messaging_service_sid'),
            'StatusCallback' => self::webhookUrl($account),
        ]);
        try {
            $response = Http::asForm()->withBasicAuth($sid, $token)->timeout(15)->acceptJson()
                ->post(rtrim((string) config('igr-messaging.twilio.api_url'), '/').'/2010-04-01/Accounts/'.rawurlencode($sid).'/Messages.json', $form);
        } catch (ConnectionException $e) {
            return LostAnswer::http('Twilio', $e, __('Sin conexión con Twilio: :msg', ['msg' => $e->getMessage()]));
        }
        if ($response->successful() && is_string($response->json('sid'))) {
            return SendResult::sent((string) $response->json('sid'));
        }
        $code = $response->json('code');
        $msg = $response->json('message');
        if (is_scalar($code) && (string) $code === TwilioOptOut::ERROR_CODE) {
            // La persona respondió STOP a este remitente: no se reintenta y su marketing por SMS se revoca (SendMessageJob).
            return SendResult::failed((string) __('Esta persona respondió STOP a tu remitente de Twilio: Twilio no le envía nada hasta que responda START.'), TwilioOptOut::ERROR_CODE);
        }

        return SendResult::failed(is_string($msg) ? $msg : __('Twilio respondió :status', ['status' => $response->status()]), is_scalar($code) ? (string) $code : (string) $response->status(), $response->serverError() || $response->status() === 429);
    }

    /**
     * Firma X-Twilio-Signature: HMAC-SHA1 en base64 de la URL más los parámetros ordenados. Los parámetros salen del
     * cuerpo tal como llegó (0.67.0, auditoría C12): Laravel recorta los espacios de los valores (`TrimStrings`) y un SMS
     * con un espacio o un salto de línea al inicio o al final no coincidía con la firma de Twilio y se perdía.
     */
    public static function validSignature(Request $request, string $authToken): bool
    {
        $params = $request->post();
        if ($request->getContent() !== '' && str_contains(strtolower((string) $request->header('Content-Type')), 'application/x-www-form-urlencoded')) {
            parse_str($request->getContent(), $params);
        }
        ksort($params);
        $data = $request->fullUrl();
        foreach ($params as $key => $value) {
            $data .= $key.(is_scalar($value) ? (string) $value : '');
        }
        $expected = base64_encode(hash_hmac('sha1', $data, $authToken, true));

        return hash_equals($expected, (string) $request->header('X-Twilio-Signature'));
    }

    /**
     * Un entrante se reconoce por lo que documenta Twilio para «A message comes in» (`From`, `Body`, sin `MessageStatus`;
     * 0.69.9): ya no depende de `SmsStatus=received`, que esa tabla no lista y Twilio puede dejar de mandar. Un estado de
     * un envío trae `MessageStatus`. Con `OptOutType=STOP` (la baja avanzada de un Messaging Service) la persona queda
     * además de baja aunque la palabra no esté en la lista del hub.
     */
    public function handleWebhook(Request $request, ?ChannelAccount $account): WebhookBatch
    {
        $batch = new WebhookBatch;
        $sid = (string) $request->input('MessageSid', $request->input('SmsMessageSid', $request->input('SmsSid', '')));
        $messageStatus = (string) $request->input('MessageStatus', '');
        $status = $messageStatus !== '' ? $messageStatus : (string) $request->input('SmsStatus', '');
        $from = trim((string) $request->input('From', ''));
        if (in_array($messageStatus, ['', 'received'], true) && $sid !== '' && $from !== '' && $request->filled('Body')) {
            $to = trim((string) $request->input('To', ''));
            $batch->inbound[] = ['account' => $account?->external_id, 'message' => new InboundMessage(
                $from, $sid, 'text', CarbonImmutable::now(), (string) $request->input('Body'),
                recipientId: $to !== '' ? $to : null,
            )];
            if (strtoupper((string) $request->input('OptOutType', '')) === 'STOP') {
                $batch->optOuts[] = ['account' => $account?->external_id, 'phone' => $from];
            }
        } elseif ($sid !== '' && $status !== '') {
            $mapped = match ($status) {
                'sent' => 'sent', 'delivered' => 'delivered', 'undelivered', 'failed' => 'failed', default => null,
            };
            if ($mapped !== null) {
                $errorCode = $request->filled('ErrorCode') ? (string) $request->input('ErrorCode') : null;
                $batch->statuses[] = ['account' => $account?->external_id, 'update' => new StatusUpdate(
                    $sid, $mapped, CarbonImmutable::now(),
                    $mapped === 'failed' ? (string) ($errorCode === TwilioOptOut::ERROR_CODE
                        ? __('Esta persona respondió STOP a tu remitente de Twilio: Twilio no le envía nada hasta que responda START.')
                        : __('Twilio no pudo entregar el SMS')) : null,
                    $errorCode,
                )];
            }
        }

        return $batch;
    }

    public function syncTemplates(ChannelAccount $account): int
    {
        return 0;
    }

    /** Un segmento al precio de Twilio para el país (config `igr-messaging.costs.sms_usd`). */
    public function estimateCost(ChannelAccount $account, string $country, MessageKind $kind): float
    {
        $rates = (array) config('igr-messaging.costs.sms_usd', []);

        return (float) ($rates[strtoupper($country)] ?? $rates['default'] ?? 0.0);
    }

    public function capabilities(): ChannelCapabilities
    {
        return ChannelCapabilities::basic(true, (int) config('igr-messaging.twilio.rate_per_second', 10), 1600);
    }
}
