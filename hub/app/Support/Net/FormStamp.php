<?php

declare(strict_types=1);

namespace App\Support\Net;

use Illuminate\Support\Str;

/**
 * Sello de tiempo firmado de un formulario público del hub (0.67.0, auditoría B6 y B7): `t.nonce.firma`, con la clave de
 * la app y un alcance (el formulario y su negocio). Sin sesión ni cookies dice cuántos segundos pasaron desde que se pintó
 * el formulario: un envío antes de `igr-public.forms.min_seconds` es de un robot (`BotSignals::tooFast`) y uno sin sello
 * o con el sello adulterado no viene de la página.
 */
final class FormStamp
{
    /** Horas que vale un sello: una página abierta más tiempo vuelve a pedir los datos. */
    public const MAX_HOURS = 6;

    public static function issue(string $scope, ?int $at = null): string
    {
        $at ??= now()->getTimestamp();
        $nonce = Str::random(12);

        return $at.'.'.$nonce.'.'.self::sign($scope, $at, $nonce);
    }

    /** El sello de un formulario que vuelve a pintarse con lo que la persona escribió: el que traía si todavía sirve, para que no empiece a contar de cero. */
    public static function keep(string $scope, mixed $stamp): string
    {
        return is_string($stamp) && self::age($scope, $stamp) !== null ? $stamp : self::issue($scope);
    }

    /** Segundos desde que se pintó el formulario, o null si el sello no es válido, no es de este alcance o venció. */
    public static function age(string $scope, mixed $stamp, ?int $now = null): ?int
    {
        if (! is_string($stamp) || preg_match('/^(\d{9,11})\.([A-Za-z0-9]{12})\.([a-f0-9]{32})$/', $stamp, $m) !== 1) {
            return null;
        }
        if (! hash_equals(self::sign($scope, (int) $m[1], $m[2]), $m[3])) {
            return null;
        }
        $age = ($now ?? now()->getTimestamp()) - (int) $m[1];

        return $age < -60 || $age > self::MAX_HOURS * 3600 ? null : max(0, $age);
    }

    private static function sign(string $scope, int $at, string $nonce): string
    {
        return substr(hash_hmac('sha256', 'igr-form-stamp|'.$scope.'|'.$at.'|'.$nonce, (string) config('app.key')), 0, 32);
    }
}
