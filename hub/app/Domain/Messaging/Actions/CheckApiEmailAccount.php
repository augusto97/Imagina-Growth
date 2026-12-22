<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Actions;

use App\Domain\Messaging\Email\ApiEmailDriver;
use App\Domain\Messaging\Email\ApiEmailProviders;
use App\Domain\Messaging\Email\ProviderDomain;
use App\Domain\Messaging\Email\WebhookRegistration;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Support\ChannelHealth;
use App\Domain\Messaging\Support\EmailDomain;
use InvalidArgumentException;

/**
 * El dominio y el aviso de una cuenta de correo por API (0.58.0): Brevo, Mailgun, Postmark, Resend o SendGrid.
 *
 * - `domain`: el DMARC en vivo (`EmailDomain`, obligatorio para Gmail y Yahoo) y lo que dice el proveedor del dominio
 *   del remitente (DKIM y SPF se verifican en su panel). Con los dos bien (o sin forma de preguntarle al proveedor) una
 *   cuenta `pending` queda `active`, sin calentamiento (el proveedor cuida su reputación; `SendCaps` solo calienta SES).
 *   Lo usan conectar y `GET channels/{id}/dns`.
 * - `check`: «Comprobar conexión» (`POST channels/{id}/sync`): registra otra vez el webhook (o lo actualiza) y revisa
 *   el dominio; el problema del webhook queda en `last_error`.
 */
final class CheckApiEmailAccount
{
    public function __construct(private readonly EmailDomain $domains) {}

    /**
     * @return array{records: list<array{type: string, name: string, value: string, purpose: string, required: bool, ok: bool|null}>, provider_domain: ProviderDomain, verified: bool}
     */
    public function domain(ChannelAccount $account): array
    {
        $driver = self::driver($account);
        $records = $this->domains->records($account, true);
        $required = array_filter($records, fn (array $r) => $r['required']);
        $dnsOk = $required !== [] && array_reduce($required, fn (bool $ok, array $r) => $ok && $r['ok'] === true, true);
        $provider = $driver->domainStatus($account);
        $verified = $dnsOk && $provider->allows();
        if ($verified && $account->status === 'pending') {
            $account->forceFill(['status' => 'active'])->save();
            self::ensureDefault($account);
        }

        return ['records' => $records, 'provider_domain' => $provider, 'verified' => $verified];
    }

    /**
     * @return array{webhook: WebhookRegistration, records: list<array{type: string, name: string, value: string, purpose: string, required: bool, ok: bool|null}>, provider_domain: ProviderDomain, verified: bool}
     */
    public function check(ChannelAccount $account): array
    {
        $webhook = $this->webhook($account);
        app(ChannelHealth::class)->retry($account); // el proveedor respondió (0.77.0): el próximo envío dirá si ya funciona

        return ['webhook' => $webhook] + $this->domain($account);
    }

    /** Registra el webhook y guarda lo que devuelva el proveedor (IDs, llave pública, secreto) y su problema. */
    public function webhook(ChannelAccount $account): WebhookRegistration
    {
        $registration = self::driver($account)->registerWebhook($account);
        if ($registration->config !== []) {
            $account->mergeConfig($registration->config);
        }
        $account->forceFill(['last_error' => $registration->problem !== null ? mb_substr($registration->problem, 0, 500) : null])->save();

        return $registration;
    }

    /** La primera cuenta activa de correo queda como la de por defecto (como en `ChannelController`). */
    public static function ensureDefault(ChannelAccount $account): void
    {
        $hasDefault = ChannelAccount::query()->where('channel', $account->channel->value)->where('is_default', true)
            ->where('status', 'active')->whereKeyNot($account->id)->exists();
        if (! $hasDefault) {
            $account->forceFill(['is_default' => true])->save();
        }
    }

    private static function driver(ChannelAccount $account): ApiEmailDriver
    {
        return ApiEmailProviders::driverFor($account) ?? throw new InvalidArgumentException('No es una cuenta de correo por API: '.$account->provider);
    }
}
