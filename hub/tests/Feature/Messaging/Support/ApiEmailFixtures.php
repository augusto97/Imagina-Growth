<?php

declare(strict_types=1);

namespace Tests\Feature\Messaging\Support;

use App\Domain\Messaging\Channels\Data\OutgoingMessage;
use App\Domain\Messaging\Email\MailgunSignature;
use App\Domain\Messaging\Email\SvixSignature;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\DnsResolver;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use OpenSSLAsymmetricKey;

/**
 * Correo por API (0.58.0) para las pruebas: una cuenta ya conectada de cada proveedor con sus credenciales de webhook
 * (las del cliente son de mentira), un mensaje enviado por ella y los avisos firmados como los mandaría cada proveedor.
 * Se usa junto con `MessagingFixtures` (espacio de trabajo, contacto Ana y `links_url` https://go.test).
 *
 * @property OpenSSLAsymmetricKey $sendGridPrivate
 * @property string $sendGridPublic
 */
trait ApiEmailFixtures
{
    public const RESEND_SECRET = 'whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw';

    /** Una llave ECDSA P-256 como la del Event Webhook firmado de SendGrid (la pública en base64 del DER). */
    public function sendGridKeys(): void
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        if ($key === false) {
            throw new \RuntimeException('Sin OpenSSL con curvas elípticas');
        }
        $details = (array) openssl_pkey_get_details($key);
        $this->sendGridPrivate = $key;
        $this->sendGridPublic = (string) preg_replace('/-----[A-Z ]+-----|\s+/', '', (string) $details['key']);
    }

    /** @return array<string, mixed> */
    public function apiConfig(string $provider): array
    {
        $base = ['domain' => 'tienda.co', 'from_email' => 'hola@tienda.co', 'from_name' => 'Pinturas La 14', 'reply_to' => 'ventas@tienda.co'];

        return $base + match ($provider) {
            'brevo' => ['api_key' => 'xkeysib-clave-de-prueba', 'webhook_token' => 'token-brevo-de-prueba-123', 'webhook_id' => '77'],
            'mailgun' => ['api_key' => 'clave-mailgun-de-prueba', 'signing_key' => 'firma-mailgun-de-prueba', 'region' => 'us', 'mailgun_domain' => 'mg.tienda.co', 'webhook_registered' => true],
            'postmark' => ['api_key' => 'token-servidor-postmark', 'webhook_user' => 'igr-usuario', 'webhook_password' => 'clave-aviso-postmark', 'webhook_ids' => ['outbound' => '11', 'broadcast' => '12'], 'marketing_stream' => 'broadcast'],
            'resend' => ['api_key' => 're_clave_de_prueba', 'webhook_id' => 'wh_1', 'webhook_secret' => self::RESEND_SECRET, 'sending_only' => false],
            'sendgrid' => ['api_key' => 'SG.clave-de-prueba', 'region' => 'us', 'webhook_id' => 'sgw-1', 'webhook_public_key' => $this->sendGridPublic ?? ''],
            default => throw new \InvalidArgumentException($provider),
        };
    }

    /** @param array<string, mixed> $config */
    public function apiAccount(string $provider, array $config = [], string $status = 'active', ?Workspace $ws = null): ChannelAccount
    {
        $ws ??= $this->ws;

        return app(CurrentWorkspace::class)->run($ws, fn () => ChannelAccount::query()->create([
            'workspace_id' => $ws->id, 'channel' => 'email', 'provider' => $provider, 'display_name' => 'Correo '.$provider,
            'status' => $status, 'is_default' => false, 'external_id' => 'tienda.co', 'identity' => 'tienda.co',
            'config' => array_replace($this->apiConfig($provider), $config),
        ]));
    }

    /** Un correo ya enviado por la cuenta, con el ID que devolvió el proveedor. */
    public function apiSent(ChannelAccount $account, string $providerId, string $kind = 'marketing', ?string $contactId = null): Message
    {
        $ws = Workspace::query()->findOrFail($account->workspace_id);

        return app(CurrentWorkspace::class)->run($ws, function () use ($account, $providerId, $kind, $contactId) {
            $m = new Message;
            $m->forceFill([
                'workspace_id' => $account->workspace_id, 'contact_id' => $contactId ?? $this->contact->id, 'channel_account_id' => $account->id,
                'channel' => 'email', 'provider' => $account->provider, 'provider_message_id' => $providerId, 'direction' => 'out', 'kind' => $kind,
                'source_type' => 'flow', 'source_id' => 'fl_1', 'status' => 'sent', 'queued_at' => now()->subMinute(), 'sent_at' => now()->subMinute(),
                'payload' => ['to' => 'ana@ejemplo.com'],
            ])->save();

            return $m;
        });
    }

    /** El correo de marketing que le pasa el job al driver, con la baja de un clic (RFC 8058). */
    public function apiOutgoing(bool $marketing = true, string $messageId = 'msg_01JFPRUEBA0000000000000000'): OutgoingMessage
    {
        return new OutgoingMessage($messageId, 'ana@ejemplo.com', $marketing, 'Ana, tu carrito te espera', '<p>Hola Ana</p>', 'Hola Ana', [
            'List-Unsubscribe' => '<https://go.test/u/abc>',
            'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
        ]);
    }

    /** DNS de mentira: DMARC publicado (o no) en el dominio del remitente. */
    public function apiMailDns(bool $dmarc = true): void
    {
        app()->instance(DnsResolver::class, new class($dmarc) extends DnsResolver
        {
            public function __construct(private readonly bool $dmarc) {}

            public function cname(string $name): array
            {
                return [];
            }

            public function txt(string $name): array
            {
                return str_starts_with($name, '_dmarc.') && $this->dmarc ? ['v=DMARC1; p=none'] : [];
            }
        });
    }

    /**
     * Un aviso firmado como lo manda el proveedor a la URL de la cuenta.
     *
     * @param  array<mixed>  $payload
     * @param  array<string, mixed>  $opts  `at` (hora de la firma), `token` (Mailgun), `id` (Resend), `bad` (firma mala)
     */
    public function apiHook(ChannelAccount $account, array $payload, array $opts = []): TestResponse
    {
        $at = (int) ($opts['at'] ?? now()->getTimestamp());
        $bad = (bool) ($opts['bad'] ?? false);
        $url = '/webhooks/email/'.$account->provider.'/'.$account->publicId();
        $server = ['CONTENT_TYPE' => 'application/json'];
        $config = $account->config ?? [];
        if ($account->provider === 'mailgun') {
            $payload['signature'] = MailgunSignature::sign($bad ? 'otra-clave' : (string) $config['signing_key'], (string) ($opts['token'] ?? Str::random(50)), $at);
        }
        $body = (string) json_encode($payload);
        switch ($account->provider) {
            case 'brevo':
                $server['HTTP_AUTHORIZATION'] = 'Bearer '.($bad ? 'otro-token' : (string) $config['webhook_token']);
                break;
            case 'postmark':
                $server['HTTP_AUTHORIZATION'] = 'Basic '.base64_encode((string) $config['webhook_user'].':'.($bad ? 'otra' : (string) $config['webhook_password']));
                break;
            case 'resend':
                $id = (string) ($opts['id'] ?? 'msg_'.Str::random(20));
                $server['HTTP_SVIX_ID'] = $id;
                $server['HTTP_SVIX_TIMESTAMP'] = (string) $at;
                $server['HTTP_SVIX_SIGNATURE'] = SvixSignature::sign($bad ? 'whsec_'.base64_encode(str_repeat('x', 24)) : (string) $config['webhook_secret'], $id, (string) $at, $body);
                break;
            case 'sendgrid':
                openssl_sign($at.($bad ? $body.' ' : $body), $signature, $this->sendGridPrivate, OPENSSL_ALGO_SHA256);
                $server['HTTP_X_TWILIO_EMAIL_EVENT_WEBHOOK_SIGNATURE'] = base64_encode((string) $signature);
                $server['HTTP_X_TWILIO_EMAIL_EVENT_WEBHOOK_TIMESTAMP'] = (string) $at;
                break;
        }

        return $this->call('POST', $url, [], [], [], $server, $body);
    }
}
