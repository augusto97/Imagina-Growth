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
use App\Domain\Messaging\Email\SvixSignature;
use App\Domain\Messaging\Email\WebhookRegistration;
use App\Domain\Messaging\Email\WebhookReplay;
use App\Domain\Messaging\Models\ChannelAccount;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;

/**
 * Correo por Resend con la cuenta del cliente (0.58.0, modulos.md M07). Documentación consultada el 15 dic 2026:
 *
 * - Envío: `POST https://api.resend.com/emails` con `Authorization: Bearer`; `from` («Nombre <correo>»), `to`,
 *   `subject`, `html`, `text`, `reply_to`, `headers`, `attachments [{filename, content}]`, `tags [{name, value}]` y la
 *   cabecera `Idempotency-Key` (24 h: un reintento no duplica); responde `{id}`
 *   (https://resend.com/docs/api-reference/emails/send-email). `reply_to` y `content_type` del adjunto **[verificar]**
 *   (la página no muestra el nombre exacto). Errores: https://resend.com/docs/api-reference/errors (403
 *   `validation_error` con el dominio sin verificar; 401 `restricted_api_key` = la clave solo envía; 429
 *   `rate_limit_exceeded` se reintenta, `daily_quota_exceeded` espera a la medianoche UTC y `monthly_quota_exceeded` no se
 *   reintenta; 409 `concurrent_idempotent_requests` se reintenta e `invalid_idempotent_request` no).
 * - El rastreo de aperturas y clics es del dominio (`open_tracking`, `click_tracking` en `GET /domains`), no de cada
 *   correo: si el de clics está encendido se avisa para apagarlo (https://resend.com/docs/api-reference/domains/list-domains).
 * - Webhooks por API: `POST /webhooks {endpoint, events}` devuelve `id` y `signing_secret`; `GET /webhooks/{id}` lo
 *   vuelve a dar (https://resend.com/docs/api-reference/webhooks/create-webhook). Con una clave «Sending access» no se
 *   puede: el cliente crea el webhook en Resend con la URL y pega el «Signing secret» (`POST channels/{id}/webhook-secret`).
 *   Firma al estilo Svix: `SvixSignature`.
 * - Avisos (https://resend.com/docs/dashboard/webhooks/event-types): `type` (`email.delivered`, `email.bounced` con
 *   `data.bounce.type` Permanent | Temporary, `email.complained`, `email.opened`, `email.failed` con `data.failed.reason`,
 *   `email.suppressed` con `data.suppressed.message`), `created_at` y `data.email_id`, `data.to`. La apertura no trae IP
 *   ni user agent.
 * - `email.suppressed`: la dirección está en su lista de supresión por un rebote permanente o una queja, y sigue ahí hasta que
 *   alguien la quite a mano: no se le vuelve a escribir (0.80.0, https://resend.com/docs/webhooks/emails/suppressed,
 *   https://resend.com/docs/knowledge-base/why-are-my-emails-landing-on-the-suppression-list).
 */
final class ResendDriver extends ApiEmailDriverBase
{
    public const EVENTS = ['email.delivered', 'email.bounced', 'email.complained', 'email.opened', 'email.failed', 'email.suppressed'];

    /** Cuántos dominios se leen para buscar el del remitente. */
    private const DOMAINS_LIMIT = 100;

    protected function provider(): string
    {
        return ApiEmailProviders::RESEND;
    }

    public function sendEmail(ChannelAccount $account, OutgoingMessage $message, ApiEmail $email): SendResult
    {
        $body = array_filter([
            'from' => $email->fromHeader(),
            'to' => [$email->to],
            'cc' => $email->cc !== [] ? $email->ccHeaders() : null,
            'subject' => $email->subject,
            'html' => $email->html,
            'text' => $email->text,
            'reply_to' => $email->replyTo,
            'headers' => $email->headers !== [] ? $email->headers : null,
            'attachments' => $email->attachments !== [] ? array_map(fn (array $a) => ['filename' => $a['filename'], 'content' => $a['content'], 'content_type' => $a['content_type']], $email->attachments) : null,
            'tags' => $email->igrMessageId !== null ? [['name' => 'igr_message', 'value' => $email->igrMessageId]] : null,
        ], fn ($v) => $v !== null);
        try {
            $response = $this->client($account)->withHeaders(['Idempotency-Key' => $message->idempotencyKey()])->post('/emails', $body);
        } catch (ConnectionException $e) {
            return ApiEmailFailure::connection($this->provider(), $e, idempotent: true);
        }
        $id = self::str($response->json('id'));
        if ($response->successful() && $id !== null) {
            return SendResult::sent($id);
        }
        $detail = self::str($response->json('message'));
        $name = self::str($response->json('name'));
        if ($response->status() === 409 && $name === 'concurrent_idempotent_requests') { // otra petición con la misma clave sigue en curso
            return SendResult::failed(__('Resend todavía está procesando este correo. Se reintenta.'), 'concurrent_idempotent_requests', true);
        }
        if ($response->status() === 409 && $name === 'invalid_idempotent_request') {
            // La misma clave (el ID del mensaje) con otro contenido en las últimas 24 h: Resend nunca lo va a aceptar.
            return SendResult::failed((string) __('Resend ya recibió este correo con otro contenido en las últimas 24 horas y no lo envía otra vez. Mándalo como un mensaje nuevo.'), 'invalid_idempotent_request', false);
        }
        if ($response->status() === 429 && $name === 'daily_quota_exceeded') {
            // El tope diario del plan vuelve a cero a la medianoche UTC: el correo espera hasta esa hora sin gastar intentos.
            return SendResult::later(CarbonImmutable::now('UTC')->addDay()->startOfDay(),
                (string) __('Tu plan de Resend llegó a su tope de correos del día. Se envía después de la medianoche (hora UTC).'), 'daily_quota_exceeded');
        }
        if ($response->status() === 429 && $name === 'monthly_quota_exceeded') {
            return SendResult::failed((string) __('Tu plan de Resend llegó a su tope de correos del mes. Para seguir enviando, sube de plan o activa el pago por uso en Resend → Settings → Billing.'), 'monthly_quota_exceeded', false);
        }

        return ApiEmailFailure::from($this->provider(), $response, $name,
            $response->status() === 403 && $name === 'validation_error' && $detail !== null && stripos($detail, 'domain') !== false, $detail);
    }

    public function prepare(ApiEmailInput $input): array
    {
        try {
            $response = $this->http()->withToken($input->apiKey)->get($this->baseUrl().'/domains', ['limit' => self::DOMAINS_LIMIT]);
        } catch (ConnectionException) {
            throw new ApiEmailSetupError('api_key', __('No se pudo revisar la clave con Resend ahora. Vuelve a intentar en un momento.'));
        }
        if ($response->successful()) {
            return ['sending_only' => false];
        }
        // Una clave «Sending access» es válida pero solo envía: el webhook se crea a mano en Resend.
        if ($response->json('name') === 'restricted_api_key') {
            return ['sending_only' => true];
        }
        if (in_array($response->status(), [400, 401, 403], true)) {
            throw new ApiEmailSetupError('api_key', __('Resend no aceptó la clave. Créala en Resend → API Keys con el permiso «Full access» y pégala completa.'));
        }

        throw new ApiEmailSetupError('api_key', __('No se pudo revisar la clave con Resend (:status). Vuelve a intentar en un momento.', ['status' => $response->status()]));
    }

    public function registerWebhook(ChannelAccount $account): WebhookRegistration
    {
        if (self::sendingOnly($account)) {
            return $account->credential('webhook_secret') !== null
                ? new WebhookRegistration(false, true)
                : WebhookRegistration::manual(__('Con una clave «Sending access» el hub no puede crear el aviso: en Resend → Webhooks → Add endpoint pega la URL, marca los eventos de correo y pega aquí el «Signing secret».'));
        }
        $id = $account->credential('webhook_id');
        if ($id !== null && $account->credential('webhook_secret') !== null) {
            return WebhookRegistration::registered();
        }
        try {
            $response = $id !== null ? $this->client($account)->get('/webhooks/'.rawurlencode($id)) : null;
            if ($response === null || ! $response->successful()) {
                $response = $this->client($account)->post('/webhooks', ['endpoint' => ApiEmailProviders::webhookUrl($account), 'events' => self::EVENTS]);
            }
        } catch (ConnectionException) {
            return WebhookRegistration::failed(__('Sin conexión con Resend para registrar el aviso de entregas y rebotes. Vuelve a intentar con «Comprobar conexión».'));
        }
        $newId = self::str($response->json('id'));
        $secret = self::str($response->json('signing_secret'));
        if (! $response->successful() || $newId === null) {
            return WebhookRegistration::failed(self::webhookProblem($response));
        }
        if ($secret === null || ! SvixSignature::looksValid($secret)) {
            return WebhookRegistration::failed(__('Resend creó el aviso pero no devolvió su secreto de firma. Vuelve a intentar con «Comprobar conexión».'));
        }

        return WebhookRegistration::registered(['webhook_id' => $newId, 'webhook_secret' => $secret]);
    }

    public function domainStatus(ChannelAccount $account): ProviderDomain
    {
        $domain = (string) $account->credential('domain');
        if (self::sendingOnly($account)) {
            return ProviderDomain::unknown(__('Con una clave «Sending access» no se puede revisar: en Resend → Domains revisa que :domain diga «Verified».', ['domain' => $domain]));
        }
        try {
            $response = $this->client($account)->get('/domains', ['limit' => self::DOMAINS_LIMIT]);
        } catch (ConnectionException) {
            return ProviderDomain::pending(__('No se pudo revisar el dominio con Resend ahora. Vuelve a intentar.'));
        }
        if (! $response->successful()) {
            return ProviderDomain::pending(__('No se pudo revisar el dominio con Resend (:status). Vuelve a intentar.', ['status' => $response->status()]));
        }
        foreach ((array) $response->json('data', []) as $row) {
            if (! is_array($row) || strtolower((string) ($row['name'] ?? '')) !== $domain) {
                continue;
            }
            if (($row['status'] ?? null) !== 'verified') {
                return ProviderDomain::pending(__('Verifica :domain en Resend → Domains (hoy dice «:status»).', ['domain' => $domain, 'status' => (string) ($row['status'] ?? '')]));
            }

            return ($row['click_tracking'] ?? false) === true
                ? new ProviderDomain(true, __('Apaga «Click tracking» de :domain en Resend → Domains → Configuration: Imagina Growth ya cuenta los clics.', ['domain' => $domain]))
                : ProviderDomain::verified();
        }

        return ProviderDomain::pending(__('Agrega y verifica :domain en Resend → Domains.', ['domain' => $domain]));
    }

    public function webhookReady(ChannelAccount $account): bool
    {
        return $account->credential('webhook_secret') !== null;
    }

    public function verifyWebhook(Request $request, ChannelAccount $account): bool
    {
        $secret = $account->credential('webhook_secret');
        $id = (string) ($request->header('svix-id') ?? $request->header('webhook-id'));
        $timestamp = (string) ($request->header('svix-timestamp') ?? $request->header('webhook-timestamp'));
        $signature = (string) ($request->header('svix-signature') ?? $request->header('webhook-signature'));
        if ($secret === null || ! SvixSignature::valid($secret, $id, $timestamp, $signature, $request->getContent())) {
            return false;
        }

        // El mismo `svix-id` vuelve en cada reintento con otra hora y otra firma: se rechaza la misma entrega repetida
        // tal cual (id y hora), no el reintento de un aviso que no se procesó.
        return WebhookReplay::firstTime($account, 'svix:'.$id.':'.$timestamp, 2 * SvixSignature::TOLERANCE, $request);
    }

    public function handleWebhook(Request $request, ?ChannelAccount $account): WebhookBatch
    {
        $batch = new WebhookBatch;
        $data = $request->json('data');
        if (! is_array($data) || ($id = self::str($data['email_id'] ?? null)) === null) {
            return $batch;
        }
        $at = self::at($request->json('created_at'));
        $to = is_array($data['to'] ?? null) ? self::str($data['to'][0] ?? null) : self::str($data['to'] ?? null);
        $type = (string) $request->json('type');
        $update = match ($type) {
            'email.delivered' => new StatusUpdate($id, 'delivered', $at),
            'email.bounced' => new StatusUpdate($id, 'bounced', $at, ProviderText::clean($data['bounce']['message'] ?? null),
                ProviderText::code($data['bounce']['subType'] ?? null), ($data['bounce']['type'] ?? '') === 'Permanent' ? 'hard' : 'soft', false, $to),
            'email.complained' => new StatusUpdate($id, 'complained', $at, null, null, null, false, $to),
            'email.opened' => new StatusUpdate($id, 'opened', $at),
            'email.failed' => new StatusUpdate($id, 'failed', $at, ProviderText::clean($data['failed']['reason'] ?? null) ?? __('Resend no pudo enviar el correo.'), ProviderText::code($data['failed']['reason'] ?? null)),
            'email.suppressed' => new StatusUpdate($id, 'failed', $at, ProviderText::clean($data['suppressed']['message'] ?? null) ?? __('Resend no envió el correo: la dirección está en su lista de supresión.'), ProviderText::code($data['suppressed']['type'] ?? null), recipient: $to, blocked: 'bounce'),
            default => null,
        };
        if ($update !== null) {
            $batch->statuses[] = ['account' => null, 'update' => $update];
        }

        return $batch;
    }

    private static function sendingOnly(ChannelAccount $account): bool
    {
        return ($account->config['sending_only'] ?? false) === true;
    }

    private static function webhookProblem(Response $response): string
    {
        if (in_array($response->status(), [401, 403], true)) {
            return __('La clave de Resend no deja crear el aviso de entregas y rebotes: usa una con «Full access».');
        }

        return __('Resend no dejó registrar el aviso de entregas y rebotes (:status). Vuelve a intentar con «Comprobar conexión».', ['status' => $response->status()]);
    }

    private function client(ChannelAccount $account): PendingRequest
    {
        return $this->http()->baseUrl($this->baseUrl())->withToken((string) $account->credential('api_key'));
    }
}
