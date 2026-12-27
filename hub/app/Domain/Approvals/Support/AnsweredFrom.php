<?php

declare(strict_types=1);

namespace App\Domain\Approvals\Support;

use App\Ingest\Enrichment\DeviceDetector;
use Illuminate\Http\Request;

/**
 * Desde dónde respondió alguien (0.94.0), para la prueba: el aparato y el comienzo de su red. La dirección completa no se guarda nunca
 * (principio 9 de CLAUDE.md).
 */
final class AnsweredFrom
{
    public static function of(Request $request): string
    {
        $device = (new DeviceDetector)->detect($request->userAgent());
        $words = array_filter([
            match ($device['type']) {
                'mobile' => (string) __('Celular'),
                'tablet' => (string) __('Tableta'),
                'desktop' => (string) __('Computador'),
                default => null,
            },
            $device['os'] !== 'Otro' ? $device['os'] : null,
            $device['browser'] !== 'Otro' ? $device['browser'] : null,
            self::network($request->ip()),
        ]);

        return mb_substr(implode(' · ', $words), 0, 160);
    }

    /** «red 190.24.x.x»: los dos primeros números de una IPv4 o los dos primeros bloques de una IPv6. */
    private static function network(?string $ip): ?string
    {
        $packed = $ip !== null && filter_var($ip, FILTER_VALIDATE_IP) !== false ? inet_pton($ip) : false;
        if ($packed === false) {
            return null;
        }
        if (strlen($packed) === 16 && str_starts_with($packed, str_repeat("\0", 10)."\xff\xff")) {
            $packed = substr($packed, 12); // IPv4 dentro de IPv6
        }

        return __('red :network', ['network' => strlen($packed) === 4 ? ord($packed[0]).'.'.ord($packed[1]).'.x.x' : bin2hex(substr($packed, 0, 2)).':'.bin2hex(substr($packed, 2, 2)).':…']);
    }
}
