<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Channels\Drivers;

use App\Domain\Messaging\Channels\Data\OutgoingMessage;
use App\Domain\Messaging\Channels\Data\SendResult;
use App\Domain\Messaging\Channels\Data\StatusUpdate;
use App\Domain\Messaging\Channels\Data\WebhookBatch;
use App\Domain\Messaging\Email\ApiEmail;
use App\Domain\Messaging\Email\ApiEmailDriverBase;
use App\Domain\Messaging\Email\ApiEmailFailure;
use App\Domain\Messaging\Email\ApiEmailInput;
use App\Domain\Messaging\Email\ApiEmailProviders;
use App\Domain\Messaging\Email\ApiEmailSetupError;
use App\Domain\Messaging\Email\ProviderDomain;
use App\Domain\Messaging\Email\ProviderText;
use App\Domain\Messaging\Email\WebhookRegistration;
use App\Domain\Messaging\Models\ChannelAccount;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Correo por Postmark con el servidor del cliente (0.58.0, modulos.md M07). Documentación consultada el 15 dic 2026:
 *
 * - Envío: `POST https://api.postmarkapp.com/email` con `X-Postmark-Server-Token`; `From`, `To`, `Subject`,
 *   `HtmlBody`, `TextBody`, `ReplyTo`, `Headers [{Name, Value}]`, `TrackOpens`, `TrackLinks` (`None`), `Attachments
 *   [{Name, Content, ContentType}]`, `Metadata` y `MessageStream`; 200 con `MessageID` y `ErrorCode` 0
 *   (https://postmarkapp.com/developer/api/email-api). Errores: 401 con `ErrorCode` 10 (token), 422 con su `ErrorCode`,
 *   429, 500 y 503 (https://postmarkapp.com/developer/api/overview).
 * - Streams: el transaccional es `outbound`; el de marketing es uno de tipo «Broadcasts» que el cliente crea (un
 *   servidor nuevo trae solo el transaccional y el de entrada): se busca con `GET /message-streams`
 *   (https://postmarkapp.com/developer/api/message-streams-api). El marketing sin ese stream no sale.
 * - Webhooks por API, uno por stream: `POST /webhooks` y `PUT /webhooks/{id}` con `Url`, `MessageStream`, `HttpAuth
 *   {Username, Password}` y `Triggers` (https://postmarkapp.com/developer/api/webhooks-api). Postmark prueba la URL al
 *   crearlo (por eso el usuario y la clave se guardan antes) y no firma: se revisa el Basic Auth que genera el hub
 *   (https://postmarkapp.com/developer/webhooks/delivery-webhook).
 * - Avisos: `RecordType` `Delivery` (`DeliveredAt`), `Bounce` (`Type`, `Email`, `BouncedAt`, `Description`),
 *   `SpamComplaint` y `Open` (`ReceivedAt`, `UserAgent`, `Geo.IP`), con `MessageID`
 *   (https://postmarkapp.com/developer/webhooks/bounce-webhook, /open-tracking-webhook; tipos en
 *   https://postmarkapp.com/developer/api/bounce-api).
 * - Bajas: en un stream de Broadcast Postmark pone su propio enlace de baja y sus cabeceras `List-Unsubscribe` en lugar
 *   de las del hub (https://postmarkapp.com/support/article/1299-how-to-include-a-list-unsubscribe-header), así que la
 *   baja solo se sabe por el aviso `SubscriptionChange` (`SuppressSending`, `SuppressionReason`, `Origin`, `Recipient`,
 *   `MessageID`; https://postmarkapp.com/developer/webhooks/subscription-change-webhook). Una baja de la persona llega
 *   con `SuppressSending` true, `ManualSuppression` y `Origin` `Recipient` y revoca su marketing por correo
 *   (`WebhookBatch::$emailOptOuts`). Los rebotes y las quejas ya llegan por `Bounce` y `SpamComplaint`; la supresión
 *   manual del negocio (`Customer`, `Admin`) no es una baja de la persona, y una reactivación (`SuppressSending` false)
 *   nunca da consentimiento: esas se ignoran.
 * - Dominio: la API de dominios pide el token de la cuenta, no el del servidor: con este token no se puede revisar
 *   (https://postmarkapp.com/developer/api/domains-api); la cuenta se activa con el DMARC y la prueba de envío.
 */
final class PostmarkDriver extends ApiEmailDriverBase
{
    public const TRANSACTIONAL_STREAM = 'outbound';

    public const BROADCAST_TYPE = 'Broadcasts';

    /** Rebotes que no tienen arreglo: se suprime la dirección. */
    private const HARD = ['HardBounce', 'BadEmailAddress'];

    /** Rebotes que pueden pasar: no se suprime. `Transient` y `DnsError` no son finales (Postmark reintenta). */
    private const SOFT = ['SoftBounce', 'Unknown'];

    /** El correo no salió por una regla del destino o de Postmark. */
    private const FAILED = ['Blocked', 'DMARCPolicy', 'SMTPApiError', 'TemplateRenderingFailed', 'ManuallyDeactivated'];

    /** `ErrorCode` de remitente o dominio sin verificar **[verificar]** con una cuenta real (400, 401 y 501 según la doc). */
    private const SENDER_CODES = [400, 401, 501];

    private const PASSWORD_LENGTH = 40;

    /** `SubscriptionChange` de una baja: «If a recipient unsubscribes, they will be suppressed with the SuppressionReason of ManualSuppression». */
    private const UNSUBSCRIBE_REASON = 'ManualSuppression';

    /** Quien la hizo: la persona (`Recipient`), no el negocio (`Customer`) ni Postmark (`Admin`). */
    private const UNSUBSCRIBE_ORIGIN = 'Recipient';

    protected function provider(): string
    {
        return ApiEmailProviders::POSTMARK;
    }

    public function sendEmail(ChannelAccount $account, OutgoingMessage $message, ApiEmail $email): SendResult
    {
        $stream = $message->isMarketing ? $account->credential('marketing_stream') : self::TRANSACTIONAL_STREAM;
        if ($stream === null) {
            return SendResult::failed(__('Tu servidor de Postmark no tiene un stream de Broadcast para el marketing. Créalo en Postmark → tu servidor → Message Streams y toca «Comprobar conexión».'), 'postmark_no_broadcast', false);
        }
        $body = array_filter([
            'From' => $email->fromHeader(),
            'To' => $email->to,
            'Cc' => $email->cc !== [] ? implode(', ', $email->ccHeaders()) : null,
            'Subject' => $email->subject,
            'HtmlBody' => $email->html,
            'TextBody' => $email->text !== '' ? $email->text : null,
            'ReplyTo' => $email->replyTo,
            'Headers' => $email->headers !== [] ? array_map(fn (string $name, string $value) => ['Name' => $name, 'Value' => $value], array_keys($email->headers), $email->headers) : null,
            'TrackOpens' => self::trackOpens(),
            'TrackLinks' => 'None',
            'Attachments' => $email->attachments !== [] ? array_map(fn (array $a) => ['Name' => $a['filename'], 'Content' => $a['content'], 'ContentType' => $a['content_type']], $email->attachments) : null,
            'Metadata' => $email->igrMessageId !== null ? ['igr_message' => $email->igrMessageId] : null,
            'MessageStream' => $stream,
        ], fn ($v) => $v !== null);
        try {
            $response = $this->client($account)->post('/email', $body);
        } catch (ConnectionException $e) {
            return ApiEmailFailure::connection($this->provider(), $e);
        }
        $id = self::str($response->json('MessageID'));
        if ($response->successful() && (int) $response->json('ErrorCode') === 0 && $id !== null) {
            return SendResult::sent($id);
        }
        $code = (int) $response->json('ErrorCode');

        return ApiEmailFailure::from($this->provider(), $response, $code !== 0 ? (string) $code : null,
            $response->status() === 422 && in_array($code, self::SENDER_CODES, true), self::str($response->json('Message')));
    }

    public function prepare(ApiEmailInput $input): array
    {
        $streams = $this->streams($input->apiKey);
        $broadcasts = array_values(array_filter($streams, fn (array $s) => ($s['MessageStreamType'] ?? null) === self::BROADCAST_TYPE));
        $ids = array_values(array_filter(array_map(fn (array $s) => self::str($s['ID'] ?? null), $broadcasts)));
        if ($input->marketingStream !== null && ! in_array($input->marketingStream, $ids, true)) {
            throw new ApiEmailSetupError('marketing_stream', __('Ese stream no existe en el servidor de Postmark o no es de tipo Broadcast. Revísalo en Postmark → tu servidor → Message Streams.'));
        }

        return ['marketing_stream' => $input->marketingStream ?? ($ids[0] ?? null)];
    }

    public function webhookCredentials(): array
    {
        return ['webhook_user' => 'igr-'.strtolower(Str::random(12)), 'webhook_password' => Str::random(self::PASSWORD_LENGTH)];
    }

    public function registerWebhook(ChannelAccount $account): WebhookRegistration
    {
        $user = $account->credential('webhook_user');
        $password = $account->credential('webhook_password');
        if ($user === null || $password === null) {
            return WebhookRegistration::failed(__('Faltan los datos del aviso de Postmark: vuelve a conectar la cuenta.'));
        }
        // Un stream de Broadcast creado después de conectar se toma al «Comprobar conexión».
        $marketing = $account->credential('marketing_stream') ?? $this->firstBroadcast((string) $account->credential('api_key'));
        $ids = is_array($account->config['webhook_ids'] ?? null) ? $account->config['webhook_ids'] : [];
        foreach (array_values(array_unique(array_filter([self::TRANSACTIONAL_STREAM, $marketing]))) as $stream) {
            $body = [
                'Url' => ApiEmailProviders::webhookUrl($account),
                'MessageStream' => $stream,
                'HttpAuth' => ['Username' => $user, 'Password' => $password],
                'Triggers' => [
                    'Open' => ['Enabled' => self::trackOpens(), 'PostFirstOpenOnly' => false],
                    'Click' => ['Enabled' => false],
                    'Delivery' => ['Enabled' => true],
                    'Bounce' => ['Enabled' => true, 'IncludeContent' => false],
                    'SpamComplaint' => ['Enabled' => true, 'IncludeContent' => false],
                    'SubscriptionChange' => ['Enabled' => true],
                ],
            ];
            try {
                $id = self::str($ids[$stream] ?? null);
                $response = $id !== null ? $this->client($account)->put('/webhooks/'.rawurlencode($id), $body) : null;
                if ($response === null || $response->status() === 404) {
                    $response = $this->client($account)->post('/webhooks', $body);
                }
            } catch (ConnectionException) {
                return WebhookRegistration::failed(__('Sin conexión con Postmark para registrar el aviso de entregas y rebotes. Vuelve a intentar con «Comprobar conexión».'));
            }
            $newId = self::str($response->json('ID'));
            if (! $response->successful() || $newId === null) {
                return WebhookRegistration::failed(self::webhookProblem($response));
            }
            $ids[$stream] = $newId;
        }

        return WebhookRegistration::registered(['webhook_ids' => $ids, 'marketing_stream' => $marketing]);
    }

    public function domainStatus(ChannelAccount $account): ProviderDomain
    {
        return ProviderDomain::unknown(__('Postmark no deja revisar el dominio con el token del servidor: en Postmark → Sender Signatures revisa que :domain diga «Verified» (DKIM y Return-Path).', ['domain' => (string) $account->credential('domain')]));
    }

    public function webhookReady(ChannelAccount $account): bool
    {
        $ids = $account->config['webhook_ids'] ?? null;

        return is_array($ids) && isset($ids[self::TRANSACTIONAL_STREAM]) && $account->credential('webhook_user') !== null && $account->credential('webhook_password') !== null;
    }

    public function verifyWebhook(Request $request, ChannelAccount $account): bool
    {
        $user = $account->credential('webhook_user');
        $password = $account->credential('webhook_password');

        return $user !== null && $password !== null
            && hash_equals($user, (string) $request->getUser()) && hash_equals($password, (string) $request->getPassword());
    }

    public function handleWebhook(Request $request, ?ChannelAccount $account): WebhookBatch
    {
        $batch = new WebhookBatch;
        foreach (self::events($request->json()->all()) as $event) {
            if (($event['RecordType'] ?? null) === 'SubscriptionChange') {
                $optOut = self::optOut($event);
                if ($optOut !== null) {
                    $batch->emailOptOuts[] = $optOut;
                }

                continue;
            }
            $update = self::update($event);
            if ($update !== null) {
                $batch->statuses[] = ['account' => null, 'update' => $update];
            }
        }

        return $batch;
    }

    /**
     * La baja que hizo la persona (su enlace de baja o el botón del buzón): `SuppressSending` true con
     * `ManualSuppression` y `Origin` `Recipient`. Lo demás (rebote, queja, supresión del negocio, reactivación) no.
     *
     * @param  array<string, mixed>  $event
     * @return array{email: string, provider_message_id: string|null}|null
     */
    private static function optOut(array $event): ?array
    {
        $email = self::str($event['Recipient'] ?? null);
        if ($email === null || ($event['SuppressSending'] ?? null) !== true
            || ($event['SuppressionReason'] ?? null) !== self::UNSUBSCRIBE_REASON || ($event['Origin'] ?? null) !== self::UNSUBSCRIBE_ORIGIN) {
            return null;
        }

        return ['email' => $email, 'provider_message_id' => self::str($event['MessageID'] ?? null)];
    }

    /** @param array<string, mixed> $event */
    private static function update(array $event): ?StatusUpdate
    {
        $id = self::str($event['MessageID'] ?? null);
        if ($id === null) {
            return null;
        }
        $email = self::str($event['Email'] ?? $event['Recipient'] ?? null);
        switch ((string) ($event['RecordType'] ?? '')) {
            case 'Delivery':
                return new StatusUpdate($id, 'delivered', self::at($event['DeliveredAt'] ?? null));
            case 'SpamComplaint':
                return new StatusUpdate($id, 'complained', self::at($event['BouncedAt'] ?? null), null, null, null, false, $email);
            case 'Open':
                $geo = is_array($event['Geo'] ?? null) ? $event['Geo'] : [];

                return new StatusUpdate($id, 'opened', self::at($event['ReceivedAt'] ?? null), null, null, null, SesDriver::isAppleMpp((string) ($geo['IP'] ?? ''), (string) ($event['UserAgent'] ?? '')));
            case 'Bounce':
                return self::bounce($id, $event, $email);
        }

        return null;
    }

    /** @param array<string, mixed> $event */
    private static function bounce(string $id, array $event, ?string $email): ?StatusUpdate
    {
        $type = (string) ($event['Type'] ?? '');
        $at = self::at($event['BouncedAt'] ?? null);
        $reason = ProviderText::clean($event['Description'] ?? null) ?? ProviderText::clean($event['Details'] ?? null);
        $code = ProviderText::code($type);
        if ($type === 'SpamComplaint') {
            return new StatusUpdate($id, 'complained', $at, null, null, null, false, $email);
        }
        if (in_array($type, self::HARD, true) || in_array($type, self::SOFT, true)) {
            return new StatusUpdate($id, 'bounced', $at, $reason, $code, in_array($type, self::HARD, true) ? 'hard' : 'soft', false, $email);
        }
        if (in_array($type, self::FAILED, true)) {
            return new StatusUpdate($id, 'failed', $at, $reason ?? __('Postmark no entregó el correo (:type).', ['type' => $type]), $code);
        }

        return null; // respuestas automáticas, avisos de cambio de dirección, retrasos: no cambian el estado
    }

    /**
     * Los streams del servidor; 401 = el token no es de un servidor.
     *
     * @return list<array<string, mixed>>
     */
    private function streams(string $token): array
    {
        try {
            $response = $this->http()->withHeaders(['X-Postmark-Server-Token' => $token])->get($this->baseUrl().'/message-streams', ['MessageStreamType' => 'All']);
        } catch (ConnectionException) {
            throw new ApiEmailSetupError('api_key', __('No se pudo revisar el token con Postmark ahora. Vuelve a intentar en un momento.'));
        }
        if (in_array($response->status(), [401, 403], true)) {
            throw new ApiEmailSetupError('api_key', __('Postmark no aceptó el token. Usa el «Server API token» de Postmark → tu servidor → API Tokens (no el de la cuenta).'));
        }
        if (! $response->successful()) {
            throw new ApiEmailSetupError('api_key', __('No se pudo revisar el token con Postmark (:status). Vuelve a intentar en un momento.', ['status' => $response->status()]));
        }

        return array_values(array_filter((array) $response->json('MessageStreams', []), 'is_array'));
    }

    private function firstBroadcast(string $token): ?string
    {
        try {
            foreach ($this->streams($token) as $stream) {
                if (($stream['MessageStreamType'] ?? null) === self::BROADCAST_TYPE && ($id = self::str($stream['ID'] ?? null)) !== null) {
                    return $id;
                }
            }
        } catch (ApiEmailSetupError) {
            // sin streams que leer, el marketing sigue esperando el stream
        }

        return null;
    }

    private static function webhookProblem(Response $response): string
    {
        if ((int) $response->json('ErrorCode') === 1364) {
            return __('Postmark no pudo llegar a la URL del aviso al crearlo. Vuelve a intentar con «Comprobar conexión» en unos minutos.');
        }
        if (in_array($response->status(), [401, 403], true)) {
            return __('El token de Postmark no deja registrar el aviso de entregas y rebotes.');
        }

        return __('Postmark no dejó registrar el aviso de entregas y rebotes (:status). Vuelve a intentar con «Comprobar conexión».', ['status' => $response->status()]);
    }

    private function client(ChannelAccount $account): PendingRequest
    {
        return $this->http()->baseUrl($this->baseUrl())->withHeaders(['X-Postmark-Server-Token' => (string) $account->credential('api_key')]);
    }
}
