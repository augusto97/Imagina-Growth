<?php

declare(strict_types=1);

namespace App\Support\Auth;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;

/**
 * Equipos conocidos (0.67.0, auditoría de seguridad A8 y A11; «device cookies» de OWASP).
 *
 * Cada inicio de sesión correcto deja en ese navegador la cookie `igr_device` (cifrada por Laravel, solo HTTP, 180 días)
 * con una marca por persona (HMAC de su ID, hasta `MAX` personas por navegador). Sirve para dos cosas:
 *
 * - **No dejar fuera al dueño real:** el tope por cuenta del ingreso y de la verificación en dos pasos cuenta aparte los
 *   intentos que llegan desde un navegador donde esa persona ya entró. Quien prueba contraseñas desde otro lado llena su
 *   propio balde, no el del dueño.
 * - **Avisar de un equipo nuevo:** si la persona entra desde un navegador sin su marca, le llega un correo.
 *
 * La marca no abre sesión ni salta la contraseña: solo cambia de balde y de aviso.
 */
final class DeviceTrust
{
    public const COOKIE = 'igr_device';

    public const DAYS = 180;

    /** Personas recordadas en un mismo navegador (un equipo compartido de la tienda). */
    private const MAX = 5;

    public static function knows(Request $request, string $userId): bool
    {
        return $userId !== '' && in_array(self::mark($userId), self::marks($request), true);
    }

    /** Deja (o renueva) la marca de esta persona en el navegador de la petición. */
    public static function remember(Request $request, string $userId): void
    {
        if ($userId === '') {
            return;
        }
        $mark = self::mark($userId);
        $marks = array_values(array_filter(self::marks($request), fn (string $m): bool => $m !== $mark));
        array_unshift($marks, $mark);
        $value = implode('.', array_slice($marks, 0, self::MAX));

        Cookie::queue(Cookie::make(
            self::COOKIE,
            $value,
            self::DAYS * 1440,
            '/',
            is_string(config('session.domain')) ? config('session.domain') : null,
            (bool) config('session.secure'),
            true,
            false,
            'lax',
        ));
    }

    /** @return list<string> */
    private static function marks(Request $request): array
    {
        $raw = $request->cookies->get(self::COOKIE);
        if (! is_string($raw) || $raw === '') {
            return [];
        }

        return array_values(array_filter(explode('.', $raw), fn (string $m): bool => preg_match('/^[0-9a-f]{32}$/', $m) === 1));
    }

    private static function mark(string $userId): string
    {
        return substr(hash_hmac('sha256', 'igr-device|'.$userId, hash_hmac('sha256', 'igr-device', (string) config('app.key'))), 0, 32);
    }
}
