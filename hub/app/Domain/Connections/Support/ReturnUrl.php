<?php

declare(strict_types=1);

namespace App\Domain\Connections\Support;

/**
 * A dónde vuelve la persona después de autorizar: siempre el dominio del panel (APP_URL) y una pantalla fija de
 * `igr-connections.return_paths`. Solo lleva el resultado (`estado`, `motivo`, el ID público de la conexión),
 * nunca códigos de autorización ni tokens. La agenda conserva su parámetro de siempre (`google=ok|cancelado|error`,
 * desde la 0.60.0 también `microsoft=…` con el calendario de Microsoft) y, desde la 0.52.1, también lleva `motivo` y
 * `detalle` (el código de error del proveedor) para decir qué revisar. Google Sheets (0.90.0) vuelve como `conexion=sheets`: es otra
 * cuenta de Google y su tarjeta no elige cuentas de anuncios.
 */
final class ReturnUrl
{
    public static function home(): string
    {
        return rtrim((string) config('app.url'), '/').'/';
    }

    public static function invalid(): string
    {
        return self::home().'?conexion=invalida';
    }

    /** @param array<string, string> $extra */
    public static function to(string $workspacePublicId, string $return, string $provider, string $status, array $extra = []): string
    {
        $paths = (array) config('igr-connections.return_paths');
        $path = (string) ($paths[$return] ?? $paths['conexiones'] ?? 'conexiones');
        $query = $return === 'agenda'
            ? [($provider === 'microsoft' ? 'microsoft' : 'google') => $status] + array_intersect_key($extra, ['motivo' => true, 'detalle' => true])
            : ['conexion' => $return === 'sheets' ? 'sheets' : $provider, 'estado' => $status] + $extra;

        return self::home().'w/'.$workspacePublicId.'/'.$path.(str_contains($path, '?') ? '&' : '?').http_build_query($query);
    }
}
