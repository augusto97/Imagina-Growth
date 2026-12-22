<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Channels\Sms;

use App\Domain\Connections\Support\ConnectionAlerts;
use App\Domain\Messaging\Channels\Drivers\BulkGateSmsDriver;
use App\Domain\Messaging\Channels\Drivers\InfobipSmsDriver;
use App\Domain\Messaging\Channels\Drivers\TwilioSmsDriver;
use App\Domain\Messaging\Models\ChannelAccount;
use Carbon\CarbonImmutable;

/**
 * El saldo de la cuenta de SMS del cliente (0.80.0, modulos.md M07): se lee al conectar, con «Comprobar conexión» y una vez
 * al día. Queda en `config.balance`, con lo que bajó cada día del último mes (`spent`).
 *
 * «Queda poco» es menos de lo que gasta en una semana. Sin gasto conocido no se avisa (cada quien recarga lo que necesita), y
 * con saldo negativo tampoco: son cuentas que pagan después.
 */
final class SmsBalance
{
    public const PROVIDERS = [TwilioSmsDriver::PROVIDER, InfobipSmsDriver::PROVIDER, BulkGateSmsDriver::PROVIDER];

    /** Los días de gasto que se miran, y los mínimos sobre los que se promedia: un día suelto no es el ritmo de la semana. */
    private const DAYS = 30;

    private const MIN_DAYS = 7;

    /** Un saldo de hace más días no se muestra: ya no dice cuánto queda. */
    private const STALE_DAYS = 3;

    public function __construct(private readonly ConnectionAlerts $alerts) {}

    /**
     * Prueba la cuenta y lee el saldo.
     *
     * @return array{amount: float|null, currency: string|null}
     *
     * @throws SmsSetupFailed
     */
    public static function check(ChannelAccount $account): array
    {
        return match ($account->provider) {
            TwilioSmsDriver::PROVIDER => TwilioApi::check((string) $account->credential('account_sid'), (string) $account->credential('auth_token')),
            InfobipSmsDriver::PROVIDER => InfobipApi::check((string) $account->credential('base_url'), (string) $account->credential('api_key')),
            default => BulkGateApi::check((string) $account->credential('application_id'), (string) $account->credential('application_token')),
        };
    }

    /** La lectura de cada día: solo el saldo. Si el proveedor no lo da, queda el último que se supo. */
    public function refresh(ChannelAccount $account): bool
    {
        try {
            $balance = match ($account->provider) {
                TwilioSmsDriver::PROVIDER => TwilioApi::balance((string) $account->credential('account_sid'), (string) $account->credential('auth_token')),
                InfobipSmsDriver::PROVIDER => InfobipApi::balance((string) $account->credential('base_url'), (string) $account->credential('api_key')),
                default => self::check($account),
            };
        } catch (SmsSetupFailed) {
            return false;
        }

        return $this->store($account, $balance);
    }

    /**
     * Guarda el saldo y avisa si queda poco (una vez, hasta que lo recarguen). Sin saldo en la respuesta no cambia nada.
     *
     * @param  array{amount: float|null, currency: string|null}  $balance
     */
    public function store(ChannelAccount $account, array $balance): bool
    {
        if ($balance['amount'] === null) {
            return false;
        }
        $account->refresh(); // la respuesta del proveedor tarda: la configuración pudo cambiar mientras tanto
        if (! $account->exists || $account->status === 'disconnected') {
            return false;
        }
        $before = is_array($account->config['balance'] ?? null) ? $account->config['balance'] : null;
        $next = self::next($before, $balance, CarbonImmutable::now());
        $account->mergeConfig(['balance' => $next]);
        $account->save();
        if (($next['low'] ?? false) && ! ($before['low'] ?? false)) {
            $this->alerts->smsBalanceLow($account);
        }

        return true;
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array{amount: float|null, currency: string|null}  $balance
     * @return array<string, mixed>|null
     */
    public static function next(?array $before, array $balance, CarbonImmutable $now): ?array
    {
        if ($balance['amount'] === null) {
            return null;
        }
        $today = $now->toDateString();
        $same = $before !== null && ($before['currency'] ?? null) === $balance['currency'];
        $since = $same && is_string($before['since'] ?? null) ? $before['since'] : ($same && is_string($before['checked_at'] ?? null) ? substr($before['checked_at'], 0, 10) : $today);
        $oldest = $now->subDays(self::DAYS)->toDateString();
        $spent = $same ? array_filter((array) ($before['spent'] ?? []), fn ($v, $day): bool => is_numeric($v) && (string) $day >= $oldest, ARRAY_FILTER_USE_BOTH) : [];
        // Lo que bajó desde la última lectura se gastó; si subió, lo recargaron.
        $drop = $same && is_numeric($before['amount'] ?? null) ? (float) $before['amount'] - $balance['amount'] : 0.0;
        if ($drop > 0) {
            $spent[$today] = round((float) ($spent[$today] ?? 0) + $drop, 4);
        }
        $days = max(self::MIN_DAYS, min(self::DAYS, (int) CarbonImmutable::parse($since)->diffInDays($now)));
        $week = array_sum(array_map(floatval(...), $spent)) / $days * 7;

        return $balance + ['checked_at' => $now->toIso8601String(), 'since' => $since, 'spent' => $spent, 'low' => $balance['amount'] >= 0 && $balance['amount'] < $week];
    }

    /** @return array{amount: float, currency: string|null, checked_at: string, low: bool}|null lo que muestra la tarjeta */
    public static function present(ChannelAccount $account): ?array
    {
        $balance = in_array($account->provider, self::PROVIDERS, true) ? ($account->config['balance'] ?? null) : null;
        $read = is_array($balance) && is_string($balance['checked_at'] ?? null) ? rescue(fn () => CarbonImmutable::parse($balance['checked_at']), null, false) : null;
        if ($read === null || ! is_numeric($balance['amount'] ?? null) || $read->lessThan(CarbonImmutable::now()->subDays(self::STALE_DAYS))) {
            return null;
        }

        return ['amount' => (float) $balance['amount'], 'currency' => is_string($balance['currency'] ?? null) ? $balance['currency'] : null,
            'checked_at' => (string) $balance['checked_at'], 'low' => ($balance['low'] ?? false) === true];
    }

    /** «Te quedan 3,20 USD en Twilio…», para el aviso y el correo. */
    public static function message(ChannelAccount $account): string
    {
        $balance = self::present($account);
        $amount = rtrim(rtrim(number_format($balance['amount'] ?? 0.0, 2, ',', '.'), '0'), ',');
        $unit = $account->provider === BulkGateSmsDriver::PROVIDER || strtolower((string) ($balance['currency'] ?? '')) === 'credits' ? __('créditos') : (string) ($balance['currency'] ?? '');
        $provider = match ($account->provider) {
            TwilioSmsDriver::PROVIDER => 'Twilio', InfobipSmsDriver::PROVIDER => 'Infobip', default => 'BulkGate',
        };

        return (string) __('Te quedan :amount en :provider, menos de lo que gastas en una semana. Recárgalo allá para que tus SMS no se detengan.', ['amount' => trim($amount.' '.$unit), 'provider' => $provider]);
    }
}
