<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Actions;

use App\Domain\Messaging\Channels\DriverRegistry;
use App\Domain\Messaging\Email\ApiEmailDriver;
use App\Domain\Messaging\Email\ApiEmailInput;
use App\Domain\Messaging\Email\ApiEmailSetupError;
use App\Domain\Messaging\Email\ProviderDomain;
use App\Domain\Messaging\Email\WebhookRegistration;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Support\Tenancy\CurrentWorkspace;

/**
 * Conectar el correo del cliente por su cuenta de Brevo, Mailgun, Postmark, Resend o SendGrid (0.58.0, modulos.md M07):
 *
 * 1. El driver revisa la clave con una lectura barata del proveedor (`prepare`): si no sirve, `ApiEmailSetupError` (422
 *    en el campo).
 * 2. Se guarda la cuenta `pending` con la clave y las credenciales que genera el hub para el webhook (cifradas en
 *    `channel_accounts.config`), antes de registrarlo: Postmark prueba la URL al crearlo.
 * 3. Se registra el webhook por la API del proveedor; si falla, la cuenta sigue y el motivo queda en `last_error`
 *    («Comprobar conexión» lo reintenta).
 * 4. El dominio: DMARC en vivo y lo que dice el proveedor (`CheckApiEmailAccount::domain`); con los dos, `active`.
 *
 * Auditoría `channel.created` con el proveedor y el dominio, nunca la clave. Se permite en cualquier plan (como SMTP):
 * `PlatformSending` es solo para el SES de la plataforma.
 */
final class ConnectApiEmail
{
    public function __construct(
        private readonly CurrentWorkspace $current,
        private readonly DriverRegistry $drivers,
        private readonly CheckApiEmailAccount $check,
        private readonly RecordAuditLog $audit,
    ) {}

    /**
     * @return array{account: ChannelAccount, records: list<array{type: string, name: string, value: string, purpose: string, required: bool, ok: bool|null}>, provider_domain: ProviderDomain, webhook: WebhookRegistration}
     *
     * @throws ApiEmailSetupError
     */
    public function handle(ApiEmailInput $input, ?string $displayName = null): array
    {
        $driver = $this->drivers->for($input->provider);
        if (! $driver instanceof ApiEmailDriver) {
            throw new ApiEmailSetupError('provider', __('Ese proveedor no se conecta así.'));
        }
        $extra = $driver->prepare($input);
        $domain = $input->domain();
        $config = array_filter([
            'from_email' => $input->fromEmail, 'from_name' => $input->fromName, 'reply_to' => $input->replyTo, 'domain' => $domain,
            'api_key' => $input->apiKey, 'signing_key' => $input->signingKey, 'webhook_secret' => $input->webhookSecret,
        ] + $extra + $driver->webhookCredentials(), fn ($v) => $v !== null);

        $account = ChannelAccount::query()->create([
            'workspace_id' => $this->current->id(),
            'channel' => Channel::Email,
            'provider' => $input->provider,
            'display_name' => mb_substr($displayName ?? $input->fromName, 0, 120),
            'config' => $config,
            'external_id' => $domain,
            'identity' => $domain,
            'status' => 'pending',
            'is_default' => false,
        ]);
        $webhook = $this->check->webhook($account);
        $checked = $this->check->domain($account);
        $this->audit->handle('channel.created', $account, ['provider' => $input->provider, 'domain' => $domain, 'webhook' => $driver->webhookReady($account)], $account->workspace_id);

        return ['account' => $account->refresh(), 'records' => $checked['records'], 'provider_domain' => $checked['provider_domain'], 'webhook' => $webhook];
    }
}
