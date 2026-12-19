<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Calls\Support;

use App\Domain\Contacts\Support\PhoneContact;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\ExchangeRates;

/**
 * El costo de una llamada que hace el negocio (0.36.0, docs/diseno/llamadas-whatsapp.md §5): Meta cobra por minuto en
 * pulsos de 6 segundos (un pulso empezado cuenta entero: 56 s son 10 pulsos) según el país del número llamado; las que
 * entran son gratis. La tabla es `igr-messaging.meta.calls.rates` (USD por minuto del primer tramo, **[verificar]**
 * contra la tabla oficial: `verified` y `source` van a la pantalla, que dice «estimado»).
 *
 * - `quote()`: «unos $X por minuto» en la moneda del espacio de trabajo (con la tasa del día; sin tasa, en USD).
 * - `estimateUsd()`: lo de una llamada ya hecha con su duración, cuando Meta no da el costo real.
 * - `fromMeta()`: el costo real si llega en el webhook o en `call_analytics` (**[verificar]** la forma): va a
 *   `calls.cost_minor` y `currency`.
 */
final class CallCost
{
    public const PULSE_SECONDS = 6;

    /** Monedas sin decimales (ISO 4217); las demás llevan 2. */
    private const ZERO_DECIMALS = ['CLP', 'JPY', 'KRW', 'VND', 'PYG'];

    public static function country(?string $e164): ?string
    {
        return $e164 === null || $e164 === '' ? null : PhoneContact::countryOf($e164);
    }

    /** USD por minuto para ese país (o el de «otros»); null si no hay tabla. */
    public static function perMinuteUsd(?string $country): ?float
    {
        $rates = (array) config('igr-messaging.meta.calls.rates.per_minute', []);
        $rate = $rates[strtoupper((string) $country)] ?? $rates['other'] ?? null;

        return is_numeric($rate) && (float) $rate >= 0 ? (float) $rate : null;
    }

    public static function pulses(int $seconds): int
    {
        return $seconds <= 0 ? 0 : (int) ceil($seconds / self::PULSE_SECONDS);
    }

    public static function estimateUsd(?string $country, int $seconds): ?float
    {
        $rate = self::perMinuteUsd($country);

        return $rate === null ? null : round(self::pulses($seconds) * self::PULSE_SECONDS / 60 * $rate, 6);
    }

    /**
     * `fx` (revisión 2026-12): la tasa y la fuente que hay que citar cuando el precio se pasó de dólares a la moneda del
     * negocio, o null.
     *
     * @return array{per_minute: float, currency: string, usd_per_minute: float, country: string|null, verified: bool, source: string, fx: array{currency: string, fx: array{rate: float|null, date: string|null, source: string|null, manual: bool, stale: bool}, attribution_url: string|null}|null}|null
     */
    public static function quote(Workspace $workspace, ?string $country): ?array
    {
        $usd = self::perMinuteUsd($country);
        if ($usd === null) {
            return null;
        }
        $currency = strtoupper((string) ($workspace->currency ?: 'USD'));
        $rates = app(ExchangeRates::class);
        $local = $currency === 'USD' ? $usd : $rates->convert($usd, 'USD', $currency, now()->toDateString());

        return [
            'per_minute' => $local !== null ? round($local, self::decimals($currency) === 0 ? 0 : 4) : $usd,
            'currency' => $local !== null ? $currency : 'USD',
            'usd_per_minute' => $usd,
            'country' => $country,
            'verified' => (bool) config('igr-messaging.meta.calls.rates.verified', false),
            'source' => (string) config('igr-messaging.meta.calls.rates.source', ''),
            'fx' => $local !== null ? $rates->conversionMeta(['USD'], $currency) : null,
        ];
    }

    /**
     * El costo real que manda Meta (`pricing`/`cost` con `amount` o `cost` y `currency`), en unidades menores.
     * **[verificar]** con un número real: la forma exacta del campo en `terminate` o en `call_analytics`.
     *
     * @return array{minor: int, currency: string}|null
     */
    public static function fromMeta(mixed $pricing): ?array
    {
        if (! is_array($pricing)) {
            return null;
        }
        $amount = $pricing['amount'] ?? $pricing['cost'] ?? $pricing['price'] ?? null;
        $currency = $pricing['currency'] ?? null;
        if (! is_numeric($amount) || (float) $amount < 0 || ! is_string($currency) || preg_match('/^[A-Za-z]{3}$/', $currency) !== 1) {
            return null;
        }
        $currency = strtoupper($currency);

        return ['minor' => self::minor((float) $amount, $currency), 'currency' => $currency];
    }

    public static function minor(float $amount, string $currency): int
    {
        return (int) round($amount * (10 ** self::decimals($currency)));
    }

    public static function major(int $minor, string $currency): float
    {
        return $minor / (10 ** self::decimals($currency));
    }

    public static function decimals(string $currency): int
    {
        return in_array(strtoupper($currency), self::ZERO_DECIMALS, true) ? 0 : 2;
    }
}
