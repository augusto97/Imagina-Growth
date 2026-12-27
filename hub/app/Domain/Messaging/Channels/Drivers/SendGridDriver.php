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
use App\Domain\Messaging\Email\SendGridSignature;
use App\Domain\Messaging\Email\WebhookRegistration;
use App\Domain\Messaging\Email\WebhookReplay;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Message;
use App\Support\Ids\PrefixedId;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;

/**
 * Correo por SendGrid (Twilio) con la cuenta del cliente (0.58.0, modulos.md M07). Documentación consultada el 15 dic 2026:
 *
 * - Envío: `POST https://api.sendgrid.com/v3/mail/send` (`api.eu.sendgrid.com` para subusuarios de la UE) con
 *   `Authorization: Bearer`; `personalizations`, `from`, `reply_to`, `subject`, `content` (texto primero, luego HTML),
 *   `headers`, `attachments [{content, filename, type, disposition}]`, `custom_args` y `tracking_settings` (clics y
 *   suscripción apagados); 202 sin cuerpo con el ID en la cabecera `X-Message-Id`
 *   (https://www.twilio.com/docs/sendgrid/api-reference/mail-send/mail-send,
 *   https://www.twilio.com/docs/sendgrid/glossary/x-message-id). Errores `{errors: [{message, field}]}`.
 * - La clave se prueba con `GET /v3/scopes` y debe tener `mail.send`
 *   (https://www.twilio.com/docs/sendgrid/api-reference/api-key-permissions/retrieve-a-list-of-scopes-for-which-this-user-has-access).
 * - Event Webhook por API: `POST /v3/user/webhooks/event/settings` (201 con `id`) y luego
 *   `PATCH /v3/user/webhooks/event/settings/signed/{id} {enabled: true}`, que devuelve la `public_key`: la firma no se
 *   puede activar al crearlo (https://www.twilio.com/docs/sendgrid/api-reference/webhooks/create-an-event-webhook,
 *   /toggle-signature-verification-for-an-event-webhook). Firma ECDSA: `SendGridSignature`.
 * - Avisos: una lista de eventos (`delivered`, `bounce` con `type` bounce | blocked, `dropped`, `spamreport`, `open` con
 *   `sg_machine_open`) con `email`, `timestamp`, `sg_message_id` (empieza con el `X-Message-Id`, hasta el primer punto),
 *   `reason`, `status`, `ip`, `useragent` y los `custom_args`
 *   (https://www.twilio.com/docs/sendgrid/for-developers/tracking-events/event). Un rebote tardío puede venir sin
 *   `sg_message_id`: se busca el mensaje por el `igr_message` de los `custom_args`, solo en esa cuenta.
 * - Dominio: «Domain Authentication», `GET /v3/whitelabel/domains` con `domain` y `valid`
 *   (https://www.twilio.com/docs/sendgrid/api-reference/domain-authentication/list-all-authenticated-domains).
 */
final class SendGridDriver extends ApiEmailDriverBase
{
    public const MESSAGE_ID_HEADER = 'X-Message-Id';

    /** Lo que avisa el Event Webhook (lo demás apagado: los clics los cuenta el hub). */
    private const WEBHOOK_EVENTS = [
        'delivered' => true, 'bounce' => true, 'dropped' => true, 'spam_report' => true, 'deferred' => false, 'processed' => false,
        'click' => false, 'unsubscribe' => false, 'group_unsubscribe' => false, 'group_resubscribe' => false,
    ];

    /**
     * Los motivos de `dropped` con los que SendGrid ya no le entrega nada a esa dirección (0.80.0). Los demás son del correo o de
     * la cuenta (plantilla, dominio sin permiso, envío vencido…) y no dicen nada de la persona
     * (https://www.twilio.com/docs/sendgrid/for-developers/tracking-events/event).
     */
    private const BLOCKED = ['bounced address' => 'bounce', 'invalid' => 'bounce', 'spam reporting address' => 'complaint'];

    /** Se dio de baja en SendGrid: se le quita el marketing por correo, como cualquier baja. */
    private const UNSUBSCRIBED = ['unsubscribed address', 'group unsubscribe'];

    private const MAIL_SEND_SCOPE = 'mail.send';

    protected function provider(): string
    {
        return ApiEmailProviders::SENDGRID;
    }

    public function sendEmail(ChannelAccount $account, OutgoingMessage $message, ApiEmail $email): SendResult
    {
        $content = array_values(array_filter([
            $email->text !== '' ? ['type' => 'text/plain', 'value' => $email->text] : null,
            ['type' => 'text/html', 'value' => $email->html],
        ]));
        $body = array_filter([
            'personalizations' => [['to' => [['email' => $email->to]]] + ($email->cc !== [] ? ['cc' => $email->ccList()] : [])],
            'from' => array_filter(['email' => $email->fromEmail, 'name' => $email->fromName]),
            'reply_to' => $email->replyTo !== null ? ['email' => $email->replyTo] : null,
            'subject' => $email->subject,
            'content' => $content,
            'headers' => $email->headers !== [] ? $email->headers : null,
            'attachments' => $email->attachments !== [] ? array_map(fn (array $a) => ['content' => $a['content'], 'filename' => $a['filename'], 'type' => $a['content_type'], 'disposition' => 'attachment'], $email->attachments) : null,
            'custom_args' => $email->igrMessageId !== null ? ['igr_message' => $email->igrMessageId] : null,
            'tracking_settings' => [
                'click_tracking' => ['enable' => false, 'enable_text' => false],
                'open_tracking' => ['enable' => self::trackOpens()],
                'subscription_tracking' => ['enable' => false],
            ],
        ], fn ($v) => $v !== null);
        try {
            $response = $this->client($account)->post('/v3/mail/send', $body);
        } catch (ConnectionException $e) {
            return ApiEmailFailure::connection($this->provider(), $e);
        }
        $id = self::str($response->header(self::MESSAGE_ID_HEADER));
        if ($response->successful() && $id !== null) {
            return SendResult::sent($id);
        }
        $detail = self::str($response->json('errors.0.message'));

        return ApiEmailFailure::from($this->provider(), $response, null,
            $response->status() === 403 && $detail !== null && stripos($detail, 'Sender Identity') !== false, $detail);
    }

    public function prepare(ApiEmailInput $input): array
    {
        $region = $input->region ?? 'us';
        try {
            $response = $this->http()->withToken($input->apiKey)->get($this->baseUrl($region).'/v3/scopes');
        } catch (ConnectionException) {
            throw new ApiEmailSetupError('api_key', __('No se pudo revisar la clave con SendGrid ahora. Vuelve a intentar en un momento.'));
        }
        if (in_array($response->status(), [401, 403], true)) {
            throw new ApiEmailSetupError('api_key', __('SendGrid no aceptó la clave. Créala en SendGrid → Settings → API Keys y pégala completa (revisa la región).'));
        }
        if (! $response->successful()) {
            throw new ApiEmailSetupError('api_key', __('No se pudo revisar la clave con SendGrid (:status). Vuelve a intentar en un momento.', ['status' => $response->status()]));
        }
        if (! in_array(self::MAIL_SEND_SCOPE, (array) $response->json('scopes', []), true)) {
            throw new ApiEmailSetupError('api_key', __('La clave de SendGrid no tiene el permiso «Mail Send». Dale acceso completo a Mail Send en Settings → API Keys.'));
        }

        return ['region' => $region];
    }

    public function registerWebhook(ChannelAccount $account): WebhookRegistration
    {
        $id = $account->credential('webhook_id');
        try {
            if ($id === null) {
                $created = $this->client($account)->post('/v3/user/webhooks/event/settings', ['enabled' => true, 'url' => ApiEmailProviders::webhookUrl($account),
                    'friendly_name' => 'Imagina Growth', 'open' => self::trackOpens()] + self::WEBHOOK_EVENTS);
                $id = self::str($created->json('id'));
                if (! $created->successful() || $id === null) {
                    return WebhookRegistration::failed(self::webhookProblem($created));
                }
            }
            $signed = $this->client($account)->patch('/v3/user/webhooks/event/settings/signed/'.rawurlencode($id), ['enabled' => true]);
        } catch (ConnectionException) {
            return WebhookRegistration::failed(__('Sin conexión con SendGrid para registrar el aviso de entregas y rebotes. Vuelve a intentar con «Comprobar conexión».'));
        }
        $publicKey = self::str($signed->json('public_key'));
        if (! $signed->successful() || $publicKey === null) {
            // El webhook queda creado: el próximo intento solo activa la firma (o crea uno nuevo si ya no existe).
            return new WebhookRegistration(false, false, self::webhookProblem($signed), $signed->status() === 404 ? ['webhook_id' => null] : ['webhook_id' => $id]);
        }

        return WebhookRegistration::registered(['webhook_id' => $id, 'webhook_public_key' => $publicKey]);
    }

    public function domainStatus(ChannelAccount $account): ProviderDomain
    {
        $domain = (string) $account->credential('domain');
        try {
            $response = $this->client($account)->get('/v3/whitelabel/domains', ['domain' => $domain]);
        } catch (ConnectionException) {
            return ProviderDomain::pending(__('No se pudo revisar el dominio con SendGrid ahora. Vuelve a intentar.'));
        }
        if (in_array($response->status(), [401, 403], true)) {
            return ProviderDomain::unknown(__('La clave no puede leer «Sender Authentication»: en SendGrid → Settings → Sender Authentication revisa que :domain esté verificado.', ['domain' => $domain]));
        }
        if (! $response->successful()) {
            return ProviderDomain::pending(__('No se pudo revisar el dominio con SendGrid (:status). Vuelve a intentar.', ['status' => $response->status()]));
        }
        $found = false;
        foreach ((array) $response->json() as $row) {
            $name = is_array($row) ? strtolower((string) ($row['domain'] ?? '')) : '';
            if ($name === '' || ($name !== $domain && ! str_ends_with($domain, '.'.$name))) {
                continue;
            }
            if (($row['valid'] ?? false) === true) {
                return ProviderDomain::verified();
            }
            $found = true;
        }

        return ProviderDomain::pending($found
            ? __('Falta verificar los registros DNS de :domain en SendGrid → Settings → Sender Authentication.', ['domain' => $domain])
            : __('Autentica :domain en SendGrid → Settings → Sender Authentication → Authenticate Your Domain.', ['domain' => $domain]));
    }

    public function webhookReady(ChannelAccount $account): bool
    {
        return $account->credential('webhook_id') !== null && $account->credential('webhook_public_key') !== null;
    }

    public function verifyWebhook(Request $request, ChannelAccount $account): bool
    {
        $key = $account->credential('webhook_public_key');
        $timestamp = (string) $request->header(SendGridSignature::TIMESTAMP_HEADER);
        if ($key === null || ! SendGridSignature::valid($key, (string) $request->header(SendGridSignature::SIGNATURE_HEADER), $timestamp, $request->getContent())) {
            return false;
        }

        // Lo firmado (hora y cuerpo), no la firma: una firma ECDSA cambia en cada intento y también se puede reescribir
        // sin la llave privada, así que no sirve para reconocer una entrega repetida.
        return WebhookReplay::firstTime($account, 'sendgrid:'.$timestamp.':'.hash('sha256', $request->getContent()), 2 * SendGridSignature::TOLERANCE, $request);
    }

    public function handleWebhook(Request $request, ?ChannelAccount $account): WebhookBatch
    {
        $batch = new WebhookBatch;
        foreach (self::events($request->json()->all()) as $event) {
            $id = self::messageId($event, $account);
            $update = $id !== null ? self::update($id, $event) : null;
            if ($update !== null) {
                $batch->statuses[] = ['account' => null, 'update' => $update];
            }
            $email = self::str($event['email'] ?? null);
            if ($email !== null && ($event['event'] ?? null) === 'dropped' && in_array(self::dropReason($event), self::UNSUBSCRIBED, true)) {
                // Sin el mensaje: la baja es de antes, no de este correo que no salió.
                $batch->emailOptOuts[] = ['email' => $email, 'provider_message_id' => null];
            }
        }

        return $batch;
    }

    /** @param array<string, mixed> $event */
    private static function dropReason(array $event): string
    {
        return strtolower(trim((string) self::str($event['reason'] ?? null)));
    }

    /** @param array<string, mixed> $event */
    private static function update(string $id, array $event): ?StatusUpdate
    {
        $at = self::at($event['timestamp'] ?? null);
        $email = self::str($event['email'] ?? null);
        $reason = ProviderText::clean($event['reason'] ?? null);
        $code = ProviderText::code($event['status'] ?? null);

        return match ((string) ($event['event'] ?? '')) {
            'delivered' => new StatusUpdate($id, 'delivered', $at),
            // `bounce` es permanente; `blocked` es temporal (el servidor del destino no lo aceptó ahora): rebote suave.
            'bounce' => new StatusUpdate($id, 'bounced', $at, $reason, $code, ($event['type'] ?? 'bounce') === 'blocked' ? 'soft' : 'hard', false, $email),
            'dropped' => new StatusUpdate($id, 'failed', $at, $reason ?? __('SendGrid no envió el correo a esta dirección.'), $code ?? 'dropped',
                recipient: $email, blocked: self::BLOCKED[self::dropReason($event)] ?? null),
            'spamreport' => new StatusUpdate($id, 'complained', $at, null, null, null, false, $email),
            'open' => new StatusUpdate($id, 'opened', $at, null, null, null,
                ($event['sg_machine_open'] ?? false) === true || SesDriver::isAppleMpp((string) ($event['ip'] ?? ''), (string) ($event['useragent'] ?? ''))),
            default => null,
        };
    }

    /**
     * El ID guardado al enviar (`X-Message-Id`): la parte de `sg_message_id` antes del primer punto. Si no viene, el
     * mensaje se busca por `igr_message` (custom_args), solo entre los de esa cuenta.
     *
     * @param  array<string, mixed>  $event
     */
    private static function messageId(array $event, ?ChannelAccount $account): ?string
    {
        $sg = self::str($event['sg_message_id'] ?? null);
        if ($sg !== null) {
            return explode('.', $sg, 2)[0];
        }
        $ours = PrefixedId::decode(Message::ID_PREFIX, self::str($event['igr_message'] ?? null));
        if ($ours === null || $account === null) {
            return null;
        }
        $found = Message::withoutWorkspaceScope()->where('channel_account_id', $account->id)->whereKey($ours)->value('provider_message_id');

        return is_string($found) ? $found : null;
    }

    private static function webhookProblem(Response $response): string
    {
        if (in_array($response->status(), [401, 403], true)) {
            return __('La clave de SendGrid no deja configurar el Event Webhook: dale acceso completo a «Mail Settings → Event Notification».');
        }

        return __('SendGrid no dejó registrar el aviso de entregas y rebotes (:status). Vuelve a intentar con «Comprobar conexión».', ['status' => $response->status()]);
    }

    private function client(ChannelAccount $account): PendingRequest
    {
        return $this->http()->baseUrl($this->baseUrl($account->credential('region')))->withToken((string) $account->credential('api_key'));
    }
}
