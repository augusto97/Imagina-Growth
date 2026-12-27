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
 * Correo por Brevo con la cuenta del cliente (0.58.0, modulos.md M07). Documentación consultada el 15 dic 2026:
 *
 * - Envío: `POST https://api.brevo.com/v3/smtp/email` con la cabecera `api-key`; 201 con `messageId` («<…@…>»)
 *   (https://developers.brevo.com/reference/sendtransacemail). No hay cómo apagar el rastreo de clics por correo (solo
 *   `removeTrackingPixel`, en planes Enterprise) **[verificar]** si se puede apagar en la cuenta.
 * - La clave se prueba con `GET /v3/account` (https://developers.brevo.com/reference/get-account).
 * - Webhook de transaccionales por API: `POST /v3/webhooks` (`type: transactional`, eventos, `auth {type: bearer,
 *   token}` y `headers [{key, value}]`; 201 con `id`) y `PUT /v3/webhooks/{id}` (204)
 *   (https://developers.brevo.com/reference/createwebhook, /update-webhook, https://developers.brevo.com/docs/secured-webhooks).
 *   Brevo no firma: se manda un token que genera el hub como `bearer` y además en la cabecera `X-IGR-Webhook-Token`,
 *   porque la doc no dice en qué cabecera llega el `bearer` **[verificar]** (se acepta cualquiera de las dos).
 * - Avisos (https://developers.brevo.com/docs/transactional-webhooks): `event` (`delivered`, `hard_bounce`,
 *   `soft_bounce`, `spam`, `opened`, `unique_opened`, `proxy_open`, `unique_proxy_open`, `blocked`, `invalid_email`,
 *   `error`), `email`, `message-id`, `ts_event` (Unix UTC), `reason`, `user_agent`.
 *   `blocked` (la dirección está en su lista de bloqueados por un rebote permanente, una queja o una baja) e `invalid_email` (no
 *   existe) son definitivos: Brevo no le entrega nada más y no se le vuelve a escribir (0.80.0,
 *   https://help.brevo.com/hc/en-us/articles/208858829). `error` no: es un tropiezo del envío.
 * - Dominio: `GET /v3/senders/domains/{dominio}` con `verified` y `authenticated`
 *   (https://developers.brevo.com/reference/get-domain-configuration).
 */
final class BrevoDriver extends ApiEmailDriverBase
{
    /** Eventos del webhook al registrarlo (nombres de `POST /v3/webhooks`; «error» no está en esa lista). */
    public const EVENTS = ['delivered', 'hardBounce', 'softBounce', 'spam', 'opened', 'blocked', 'invalid'];

    /** Cabecera propia con el token (además del `bearer`). */
    public const TOKEN_HEADER = 'X-IGR-Webhook-Token';

    private const TOKEN_LENGTH = 48;

    protected function provider(): string
    {
        return ApiEmailProviders::BREVO;
    }

    public function sendEmail(ChannelAccount $account, OutgoingMessage $message, ApiEmail $email): SendResult
    {
        $body = array_filter([
            'sender' => array_filter(['email' => $email->fromEmail, 'name' => mb_substr($email->fromName, 0, 70)]),
            'to' => [['email' => $email->to]],
            'cc' => $email->cc !== [] ? $email->ccList() : null,
            'subject' => $email->subject,
            'htmlContent' => $email->html,
            'textContent' => $email->text !== '' ? $email->text : null,
            'replyTo' => $email->replyTo !== null ? ['email' => $email->replyTo] : null,
            'headers' => $email->headers !== [] ? $email->headers : null,
            'attachment' => $email->attachments !== [] ? array_map(fn (array $a) => ['content' => $a['content'], 'name' => $a['filename']], $email->attachments) : null,
        ], fn ($v) => $v !== null);
        try {
            $response = $this->client($account)->post('/smtp/email', $body);
        } catch (ConnectionException $e) {
            return ApiEmailFailure::connection($this->provider(), $e);
        }
        $id = ProviderText::messageId($response->json('messageId'));
        if ($response->successful() && $id !== null) {
            return SendResult::sent($id);
        }
        $detail = self::str($response->json('message'));

        return ApiEmailFailure::from($this->provider(), $response, self::str($response->json('code')),
            $response->status() === 400 && $detail !== null && stripos($detail, 'sender') !== false, $detail);
    }

    public function prepare(ApiEmailInput $input): array
    {
        try {
            $response = $this->http()->withHeaders(['api-key' => $input->apiKey])->get($this->baseUrl().'/account');
        } catch (ConnectionException) {
            throw new ApiEmailSetupError('api_key', __('No se pudo revisar la clave con Brevo ahora. Vuelve a intentar en un momento.'));
        }
        if ($response->successful()) {
            return [];
        }
        $detail = (string) $response->json('message');
        if ($response->status() === 401 && stripos($detail, 'IP') !== false) {
            throw new ApiEmailSetupError('api_key', __('Brevo bloqueó la conexión por la IP del servidor. En Brevo → Ajustes → Seguridad → IP autorizadas, desactiva el bloqueo o agrega la IP, y vuelve a intentar.'));
        }
        if (in_array($response->status(), [401, 403], true)) {
            throw new ApiEmailSetupError('api_key', __('Brevo no aceptó la clave. Créala en Brevo → Ajustes → SMTP y API → Claves de API y pégala completa.'));
        }

        throw new ApiEmailSetupError('api_key', __('No se pudo revisar la clave con Brevo (:status). Vuelve a intentar en un momento.', ['status' => $response->status()]));
    }

    public function webhookCredentials(): array
    {
        return ['webhook_token' => Str::random(self::TOKEN_LENGTH)];
    }

    public function registerWebhook(ChannelAccount $account): WebhookRegistration
    {
        $token = $account->credential('webhook_token');
        if ($token === null) {
            return WebhookRegistration::failed(__('Falta el token del aviso de Brevo: vuelve a conectar la cuenta.'));
        }
        $body = [
            'url' => ApiEmailProviders::webhookUrl($account),
            'description' => 'Imagina Growth',
            'events' => self::EVENTS,
            'type' => 'transactional',
            'auth' => ['type' => 'bearer', 'token' => $token],
            'headers' => [['key' => self::TOKEN_HEADER, 'value' => $token]],
        ];
        try {
            $id = $account->credential('webhook_id');
            if ($id !== null) {
                $updated = $this->client($account)->put('/webhooks/'.rawurlencode($id), $body);
                if ($updated->successful()) {
                    return WebhookRegistration::registered();
                }
                if ($updated->status() !== 404) {
                    return WebhookRegistration::failed(self::webhookProblem($updated));
                }
            }
            $created = $this->client($account)->post('/webhooks', $body);
        } catch (ConnectionException) {
            return WebhookRegistration::failed(__('Sin conexión con Brevo para registrar el aviso de entregas y rebotes. Vuelve a intentar con «Comprobar conexión».'));
        }
        $newId = self::str($created->json('id'));
        if (! $created->successful() || $newId === null) {
            return WebhookRegistration::failed(self::webhookProblem($created));
        }

        return WebhookRegistration::registered(['webhook_id' => $newId]);
    }

    public function domainStatus(ChannelAccount $account): ProviderDomain
    {
        $domain = (string) $account->credential('domain');
        try {
            $response = $this->client($account)->get('/senders/domains/'.rawurlencode($domain));
        } catch (ConnectionException) {
            return ProviderDomain::pending(__('No se pudo revisar el dominio con Brevo ahora. Vuelve a intentar.'));
        }
        if ($response->successful() && $response->json('verified') === true && $response->json('authenticated') === true) {
            return ProviderDomain::verified();
        }
        if ($response->status() === 404 || $response->successful()) {
            return ProviderDomain::pending(__('Autentica :domain en Brevo → Ajustes → Remitentes, dominios e IP dedicadas → Dominios.', ['domain' => $domain]));
        }

        return ProviderDomain::pending(__('No se pudo revisar el dominio con Brevo (:status). Vuelve a intentar.', ['status' => $response->status()]));
    }

    public function webhookReady(ChannelAccount $account): bool
    {
        return $account->credential('webhook_id') !== null && $account->credential('webhook_token') !== null;
    }

    public function verifyWebhook(Request $request, ChannelAccount $account): bool
    {
        $token = $account->credential('webhook_token');
        if ($token === null) {
            return false;
        }
        foreach ([(string) $request->bearerToken(), (string) $request->header(self::TOKEN_HEADER)] as $given) {
            if ($given !== '' && hash_equals($token, $given)) {
                return true;
            }
        }

        return false;
    }

    public function handleWebhook(Request $request, ?ChannelAccount $account): WebhookBatch
    {
        $batch = new WebhookBatch;
        foreach (self::events($request->json()->all()) as $event) {
            $update = self::update($event);
            if ($update !== null) {
                $batch->statuses[] = ['account' => null, 'update' => $update];
            }
        }

        return $batch;
    }

    /** @param array<string, mixed> $event */
    private static function update(array $event): ?StatusUpdate
    {
        $id = ProviderText::messageId($event['message-id'] ?? null);
        if ($id === null) {
            return null;
        }
        $at = self::at($event['ts_event'] ?? $event['ts'] ?? null);
        $type = (string) ($event['event'] ?? '');
        $email = self::str($event['email'] ?? null);
        $reason = ProviderText::clean($event['reason'] ?? null);

        return match ($type) {
            'delivered' => new StatusUpdate($id, 'delivered', $at),
            'hard_bounce' => new StatusUpdate($id, 'bounced', $at, $reason, $type, 'hard', false, $email),
            'soft_bounce' => new StatusUpdate($id, 'bounced', $at, $reason, $type, 'soft', false, $email),
            'spam' => new StatusUpdate($id, 'complained', $at, null, null, null, false, $email),
            'opened', 'unique_opened' => new StatusUpdate($id, 'opened', $at, null, null, null, SesDriver::isAppleMpp('', (string) ($event['user_agent'] ?? ''))),
            // Brevo separa las aperturas automáticas de un proxy (Apple MPP y parecidos): no cuentan para atribuir.
            'proxy_open', 'unique_proxy_open' => new StatusUpdate($id, 'opened', $at, null, null, null, true),
            'blocked', 'invalid_email' => new StatusUpdate($id, 'failed', $at, $reason ?? self::failedText($type), $type, recipient: $email, blocked: 'bounce'),
            'error' => new StatusUpdate($id, 'failed', $at, $reason ?? self::failedText($type), $type),
            default => null,
        };
    }

    private static function failedText(string $type): string
    {
        return match ($type) {
            'blocked' => __('Brevo bloqueó el envío a esta dirección.'),
            'invalid_email' => __('Brevo dice que la dirección no es válida.'),
            default => __('Brevo no pudo enviar el correo.'),
        };
    }

    private static function webhookProblem(Response $response): string
    {
        if (in_array($response->status(), [401, 403], true)) {
            return __('La clave de Brevo no deja registrar el aviso de entregas y rebotes.');
        }

        return __('Brevo no dejó registrar el aviso de entregas y rebotes (:status). Vuelve a intentar con «Comprobar conexión».', ['status' => $response->status()]);
    }

    private function client(ChannelAccount $account): PendingRequest
    {
        return $this->http()->baseUrl($this->baseUrl())->withHeaders(['api-key' => (string) $account->credential('api_key')]);
    }
}
