<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Support;

/**
 * La tarifa estimada en USD de un SMS de una parte por proveedor y país (F11, 0.58.0): la tabla del proveedor en
 * `igr-messaging.costs.sms_usd_by_provider.{proveedor}` o, si no tiene, la de Twilio (`costs.sms_usd`). El despachador
 * la multiplica por las partes que salen. Es un estimado de lista: cada proveedor cobra por país, red y descuentos.
 */
final class SmsRates
{
    public static function usd(?string $provider, string $country): float
    {
        $table = $provider !== null ? config('igr-messaging.costs.sms_usd_by_provider.'.$provider) : null;
        $rates = is_array($table) && $table !== [] ? $table : (array) config('igr-messaging.costs.sms_usd', []);

        return (float) ($rates[strtoupper($country)] ?? $rates['default'] ?? 0.0);
    }

    /** ¿El proveedor tiene su propia tabla? (si no, se estima con la de Twilio). */
    public static function hasTable(?string $provider): bool
    {
        $table = $provider !== null ? config('igr-messaging.costs.sms_usd_by_provider.'.$provider) : null;

        return is_array($table) && $table !== [];
    }
}
