<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Http\Api;

use App\Domain\Messaging\Email\ApiEmailProviders;
use App\Domain\Messaging\Email\ProviderDomain;
use App\Domain\Messaging\Email\WebhookRegistration;
use App\Domain\Messaging\Models\ChannelAccount;

/**
 * Las respuestas del correo por API (0.58.0) para la SPA: nunca la clave ni los secretos del webhook.
 *
 * - `webhook`: `{registered, ready, url, needs_manual, problem}`. `registered`: el hub lo creó o actualizó ahora por la
 *   API; `ready`: la cuenta tiene con qué verificar los avisos (también si el secreto se pegó a mano); `needs_manual`:
 *   hay que crearlo en el panel del proveedor con `url`.
 * - `provider_domain`: `{verified, message}`; `verified` es null cuando el proveedor no deja preguntar (Postmark con el
 *   token del servidor, Resend con una clave «Sending access»).
 */
final class ApiEmailResponse
{
    /**
     * @param  list<array<string, mixed>>  $records
     * @return array{data: array<string, mixed>, dns: list<array<string, mixed>>, provider_domain: array{verified: bool|null, message: string|null}, webhook: array<string, mixed>}
     */
    public static function connected(ChannelAccount $account, array $records, ProviderDomain $domain, WebhookRegistration $webhook): array
    {
        return [
            'data' => ChannelAccountPresenter::present($account),
            'dns' => $records,
            'provider_domain' => $domain->toArray(),
            'webhook' => self::webhook($account, $webhook),
        ];
    }

    /**
     * `GET channels/{id}/dns`: lo mismo que SES (`records`, `ses_status`, `verified`) más `provider_domain`.
     *
     * @param  list<array<string, mixed>>  $records
     * @return array<string, mixed>
     */
    public static function dns(ChannelAccount $account, array $records, ProviderDomain $domain, bool $verified): array
    {
        return [
            'data' => ChannelAccountPresenter::present($account),
            'records' => $records,
            'ses_status' => null,
            'verified' => $verified,
            'provider_domain' => $domain->toArray(),
        ];
    }

    /**
     * `POST channels/{id}/sync` («Comprobar conexión»): sin plantillas (`templates` 0), con el webhook y el dominio.
     *
     * @param  list<array<string, mixed>>  $records
     * @return array<string, mixed>
     */
    public static function checked(ChannelAccount $account, WebhookRegistration $webhook, array $records, ProviderDomain $domain, bool $verified): array
    {
        return [
            'data' => ChannelAccountPresenter::present($account),
            'templates' => 0,
            'records' => $records,
            'verified' => $verified,
            'provider_domain' => $domain->toArray(),
            'webhook' => self::webhook($account, $webhook),
        ];
    }

    /** @return array<string, mixed> */
    public static function webhook(ChannelAccount $account, WebhookRegistration $webhook): array
    {
        $driver = ApiEmailProviders::driverFor($account);

        return ['ready' => $driver?->webhookReady($account) ?? false] + $webhook->toArray(ApiEmailProviders::webhookUrl($account));
    }
}
