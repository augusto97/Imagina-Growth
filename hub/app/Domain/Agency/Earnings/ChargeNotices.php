<?php

declare(strict_types=1);

namespace App\Domain\Agency\Earnings;

use App\Domain\Agency\Alerts\AgencyNotices;

/**
 * «Cobros a tus clientes» de «Mis avisos» (0.94.0): por dónde quiere cada dueño de la agencia que le recuerden a quién le toca cobrarle hoy. Se guarda
 * junto a «Clientes de tu agencia» (`account_user.notices`, en `charges`). De fábrica, por los dos.
 */
final class ChargeNotices
{
    public const GROUP = 'agency_charges';

    /** La campana y el correo de la plataforma. */
    public const CHANNELS = ['in_app', 'email'];

    private const KEY = 'charges';

    /** @return array<string, bool> */
    public static function for(string $accountId, string $userId): array
    {
        $saved = AgencyNotices::raw($accountId, $userId)[self::KEY] ?? [];
        $out = [];
        foreach (self::CHANNELS as $channel) {
            $out[$channel] = ! is_array($saved) || ($saved[$channel] ?? true) === true;
        }

        return $out;
    }

    /** @param  array<mixed>  $given  solo cambia los canales que vengan */
    public static function save(string $accountId, string $userId, array $given): void
    {
        $settings = self::for($accountId, $userId);
        foreach (self::CHANNELS as $channel) {
            if (array_key_exists($channel, $given)) {
                $settings[$channel] = (bool) $given[$channel];
            }
        }
        AgencyNotices::put($accountId, $userId, [self::KEY => $settings]);
    }
}
