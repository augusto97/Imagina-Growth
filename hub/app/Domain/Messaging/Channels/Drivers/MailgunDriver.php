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
use App\Domain\Messaging\Email\MailgunSignature;
use App\Domain\Messaging\Email\ProviderDomain;
use App\Domain\Messaging\Email\ProviderText;
use App\Domain\Messaging\Email\WebhookRegistration;
use App\Domain\Messaging\Email\WebhookReplay;
use App\Domain\Messaging\Models\ChannelAccount;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Symfony\Component\Mime\Address;

/**
 * Correo por Mailgun con la cuenta del cliente (0.58.0, modulos.md M07). Documentación consultada el 15 dic 2026:
 *
 * - Región `us` (`api.mailgun.net`) o `eu` (`api.eu.mailgun.net`); Basic `api:<clave>`. Envío con el MIME crudo:
 *   `POST /v3/{dominio}/messages.mime` (multipart: `to`, `message`; `o:tracking-clicks`, `o:tracking-opens`, `v:*`);
 *   200 con `id` («<…@…>») (https://documentation.mailgun.com/docs/mailgun/api-reference/send/mailgun/messages/post-v3--domain-name--messages-mime).
 * - La clave se prueba con `GET /v4/domains/{dominio}` (200 con `domain.state`; 401 y 404 con `message`), que además dice
 *   si el dominio está activo (https://documentation.mailgun.com/docs/mailgun/api-reference/send/mailgun/domains/get-v4-domains--name-).
 *   Una clave de envío del dominio («Domain Sending Key») solo manda: hace falta una clave de la cuenta con el rol
 *   Developer o Admin (https://documentation.mailgun.com/docs/mailgun/user-manual/api-key-mgmt/rbac-mgmt).
 * - Webhooks por API: `POST /v4/domains/{dominio}/webhooks` (`url` y `event_types` repetido) y `PUT` con lo mismo para
 *   reemplazar los eventos de esa URL (https://documentation.mailgun.com/docs/mailgun/api-reference/send/mailgun/domain-webhooks/post-v4-domains--domain--webhooks).
 *   Firma: ver `MailgunSignature`. Mailgun deja de reintentar con un 406 (el hub responde 410 a una cuenta que ya no
 *   está, que Mailgun reintenta **[verificar]**).
 * - Avisos (https://documentation.mailgun.com/docs/mailgun/user-manual/webhooks/webhook-payloads): `event-data` con
 *   `event` (`delivered`, `failed` con `severity` permanent | temporary y `reason`, `complained`, `opened`,
 *   `rejected`), `timestamp`, `recipient`, `message.headers.message-id` (sin `<>`), `delivery-status`, `ip` y
 *   `client-info.user-agent`. Un fallo temporal no es final (Mailgun reintenta): no se registra ni cambia el estado.
 */
final class MailgunDriver extends ApiEmailDriverBase
{
    public const EVENTS = ['delivered', 'permanent_fail', 'complained', 'opened'];

    /** Fallos permanentes que no son un rebote de la dirección: ya estaba en la lista de supresión por otra causa. */
    private const NOT_BOUNCES = [self::SUPPRESSED_COMPLAINT, self::SUPPRESSED_UNSUBSCRIBE, 'espblock'];

    /** Marcó un correo como spam o se dio de baja antes: Mailgun ya no le entrega nada (0.80.0). */
    private const SUPPRESSED_COMPLAINT = 'suppress-complaint';

    private const SUPPRESSED_UNSUBSCRIBE = 'suppress-unsubscribe';

    /** Mailgun dejó de reintentar (la entrega venció): rebote suave, no se suprime la dirección. */
    private const EXPIRED = 'old';

    protected function provider(): string
    {
        return ApiEmailProviders::MAILGUN;
    }

    public function sendEmail(ChannelAccount $account, OutgoingMessage $message, ApiEmail $email): SendResult
    {
        $fields = [
            // El correo va ya armado: aquí se dice a quién se le entrega, también a los que van en copia (0.96.0).
            'to' => implode(',', [$email->to, ...array_map(fn (Address $a): string => $a->getAddress(), $email->cc)]),
            'o:tracking-clicks' => 'no',
            'o:tracking-opens' => self::trackOpens() ? 'yes' : 'no',
            'v:igr-message' => (string) $email->igrMessageId,
        ];
        try {
            $response = $this->client($account)->attach('message', $email->mime, 'message.mime')
                ->post('/v3/'.rawurlencode(self::sendingDomain($account)).'/messages.mime', $fields);
        } catch (ConnectionException $e) {
            return ApiEmailFailure::connection($this->provider(), $e);
        }
        $id = ProviderText::messageId($response->json('id'));
        if ($response->successful() && $id !== null) {
            return SendResult::sent($id);
        }
        $detail = self::str($response->json('message'));

        return ApiEmailFailure::from($this->provider(), $response, null,
            $response->status() === 404 || ($detail !== null && preg_match('/domain.*(not found|unverified|not verified)/i', $detail) === 1), $detail);
    }

    public function prepare(ApiEmailInput $input): array
    {
        $region = $input->region ?? 'us';
        $domain = $input->sendingDomain ?? $input->domain();
        try {
            $response = $this->http()->withBasicAuth('api', $input->apiKey)->get($this->baseUrl($region).'/v4/domains/'.rawurlencode($domain));
        } catch (ConnectionException) {
            throw new ApiEmailSetupError('api_key', __('No se pudo revisar la clave con Mailgun ahora. Vuelve a intentar en un momento.'));
        }
        if ($response->successful()) {
            return ['region' => $region, 'mailgun_domain' => $domain];
        }
        if (in_array($response->status(), [401, 403], true)) {
            throw new ApiEmailSetupError('api_key', __('Mailgun no aceptó la clave. Usa una clave de la cuenta (Mailgun → Account Settings → API keys, rol Developer), no la de envío del dominio, y revisa la región.'));
        }
        if ($response->status() === 404) {
            throw new ApiEmailSetupError('from_email', __('El dominio :domain no está en tu cuenta de Mailgun (región :region). Agrégalo en Mailgun → Send → Domains o revisa la región.', ['domain' => $domain, 'region' => strtoupper($region)]));
        }

        throw new ApiEmailSetupError('api_key', __('No se pudo revisar la clave con Mailgun (:status). Vuelve a intentar en un momento.', ['status' => $response->status()]));
    }

    public function registerWebhook(ChannelAccount $account): WebhookRegistration
    {
        $url = '/v4/domains/'.rawurlencode(self::sendingDomain($account)).'/webhooks';
        $form = 'url='.rawurlencode(ApiEmailProviders::webhookUrl($account));
        foreach (self::EVENTS as $event) {
            $form .= '&event_types='.rawurlencode($event);
        }
        try {
            $created = $this->client($account)->withBody($form, 'application/x-www-form-urlencoded')->post($url);
            // Ya había un webhook con esa URL: se reemplazan sus eventos.
            $response = $created->status() === 400 ? $this->client($account)->withBody($form, 'application/x-www-form-urlencoded')->put($url) : $created;
        } catch (ConnectionException) {
            return WebhookRegistration::failed(__('Sin conexión con Mailgun para registrar el aviso de entregas y rebotes. Vuelve a intentar con «Comprobar conexión».'));
        }
        if ($response->successful()) {
            return WebhookRegistration::registered(['webhook_registered' => true]);
        }

        return WebhookRegistration::failed(self::webhookProblem($response));
    }

    public function domainStatus(ChannelAccount $account): ProviderDomain
    {
        $domain = self::sendingDomain($account);
        try {
            $response = $this->client($account)->get('/v4/domains/'.rawurlencode($domain));
        } catch (ConnectionException) {
            return ProviderDomain::pending(__('No se pudo revisar el dominio con Mailgun ahora. Vuelve a intentar.'));
        }
        if ($response->successful() && $response->json('domain.state') === 'active') {
            return ProviderDomain::verified();
        }
        if ($response->successful() || $response->status() === 404) {
            return ProviderDomain::pending(__('Verifica :domain en Mailgun → Send → Domains (debe decir «Active»).', ['domain' => $domain]));
        }

        return ProviderDomain::pending(__('No se pudo revisar el dominio con Mailgun (:status). Vuelve a intentar.', ['status' => $response->status()]));
    }

    public function webhookReady(ChannelAccount $account): bool
    {
        return ($account->config['webhook_registered'] ?? false) === true && $account->credential('signing_key') !== null;
    }

    public function verifyWebhook(Request $request, ChannelAccount $account): bool
    {
        $key = $account->credential('signing_key');
        $signature = $request->json('signature');
        if ($key === null || ! is_array($signature)) {
            return false;
        }
        if (! MailgunSignature::valid($key, $signature['timestamp'] ?? null, $signature['token'] ?? null, $signature['signature'] ?? null)) {
            return false;
        }

        return WebhookReplay::firstTime($account, 'mailgun:'.(string) $signature['token'], MailgunSignature::replayTtl(), $request);
    }

    public function handleWebhook(Request $request, ?ChannelAccount $account): WebhookBatch
    {
        $batch = new WebhookBatch;
        $event = $request->json('event-data');
        if (is_array($event) && ($update = self::update($event)) !== null) {
            $batch->statuses[] = ['account' => null, 'update' => $update];
            $recipient = self::str($event['recipient'] ?? null);
            if ($recipient !== null && ($event['reason'] ?? null) === self::SUPPRESSED_UNSUBSCRIBE) {
                // Sin el mensaje: la baja es de antes, no de este correo que no salió.
                $batch->emailOptOuts[] = ['email' => $recipient, 'provider_message_id' => null];
            }
        }

        return $batch;
    }

    /** @param array<string, mixed> $event */
    private static function update(array $event): ?StatusUpdate
    {
        $id = ProviderText::messageId($event['message']['headers']['message-id'] ?? null);
        if ($id === null) {
            return null;
        }
        $at = self::at($event['timestamp'] ?? null);
        $recipient = self::str($event['recipient'] ?? null);
        $status = is_array($event['delivery-status'] ?? null) ? $event['delivery-status'] : [];
        $reasonText = ProviderText::clean($status['description'] ?? null) ?? ProviderText::clean($status['message'] ?? null);
        $reason = (string) ($event['reason'] ?? '');
        $code = ProviderText::code($status['code'] ?? null) ?? ProviderText::code($reason);

        switch ((string) ($event['event'] ?? '')) {
            case 'delivered':
                return new StatusUpdate($id, 'delivered', $at);
            case 'failed':
                if (($event['severity'] ?? '') !== 'permanent') {
                    return null;
                }
                if (in_array($reason, self::NOT_BOUNCES, true)) {
                    return new StatusUpdate($id, 'failed', $at, $reasonText ?? __('Mailgun no envió el correo a esta dirección (:reason).', ['reason' => $reason]), $code,
                        recipient: $recipient, blocked: $reason === self::SUPPRESSED_COMPLAINT ? 'complaint' : null);
                }

                return new StatusUpdate($id, 'bounced', $at, $reasonText, $code, $reason === self::EXPIRED ? 'soft' : 'hard', false, $recipient);
            case 'complained':
                return new StatusUpdate($id, 'complained', $at, null, null, null, false, $recipient);
            case 'opened':
                $client = is_array($event['client-info'] ?? null) ? $event['client-info'] : [];

                return new StatusUpdate($id, 'opened', $at, null, null, null, SesDriver::isAppleMpp((string) ($event['ip'] ?? ''), (string) ($client['user-agent'] ?? '')));
            case 'rejected':
                $reject = is_array($event['reject'] ?? null) ? $event['reject'] : [];

                return new StatusUpdate($id, 'failed', $at, ProviderText::clean($reject['reason'] ?? null) ?? __('Mailgun rechazó el correo.'), 'rejected');
        }

        return null;
    }

    /** El dominio de envío en Mailgun: el que se revisó al conectar (puede ser un subdominio, como mg.tienda.co). */
    private static function sendingDomain(ChannelAccount $account): string
    {
        return (string) ($account->credential('mailgun_domain') ?? $account->credential('domain'));
    }

    private static function webhookProblem(Response $response): string
    {
        if (in_array($response->status(), [401, 403], true)) {
            return __('La clave de Mailgun no deja registrar el aviso de entregas y rebotes: usa una con el rol Developer o Admin.');
        }

        return __('Mailgun no dejó registrar el aviso de entregas y rebotes (:status). Vuelve a intentar con «Comprobar conexión».', ['status' => $response->status()]);
    }

    private function client(ChannelAccount $account): PendingRequest
    {
        return $this->http()->baseUrl($this->baseUrl($account->credential('region')))->withBasicAuth('api', (string) $account->credential('api_key'));
    }
}
