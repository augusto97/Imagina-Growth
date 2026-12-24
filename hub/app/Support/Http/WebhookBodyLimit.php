<?php

declare(strict_types=1);

namespace App\Support\Http;

/**
 * Tope del cuerpo de los avisos entrantes **antes** de Laravel (0.67.0, auditoría C3): `Request::capture()` lee y
 * decodifica el JSON entero, y `TrimStrings` lo recorre, antes de cualquier controlador. Un POST de 20 MB a
 * `/webhooks/meta` ocupaba un hilo de PHP y cientos de MB sin firma ninguna. `public/index.php` lo llama con `$_SERVER`
 * y responde 413 sin leer el cuerpo cuando `Content-Length` pasa el tope (sin configuración: corre antes de cargarla).
 *
 * Topes: Meta hasta 4 MB (su documentación dice que un aviso de WhatsApp puede pesar hasta 3 MB) y el correo por API
 * 4 MB (SendGrid manda los eventos en lotes); un correo entero por la otra puerta, 26 MB (0.96.0: Cloudflare recibe hasta 25);
 * Google, LinkedIn y el borrado de datos de Meta 256 KB (sus controladores piden menos); lo demás 1 MB. Un cuerpo por partes (`chunked`, sin `Content-Length`) lo corta Caddy (`request_body`).
 */
final class WebhookBodyLimit
{
    public const DEFAULT_BYTES = 1_048_576;

    /** @var array<string, int> prefijo de la ruta => bytes (el más largo que coincida gana) */
    public const LIMITS = [
        '/webhooks/meta' => 4_194_304,
        '/webhooks/email/' => 4_194_304,
        '/webhooks/mail/' => 27_262_976,
        '/webhooks/google/' => 262_144,
        '/webhooks/linkedin/' => 262_144,
        '/legal/meta/' => 262_144,
    ];

    /** El tope en bytes de esa ruta, o null si no es un aviso entrante. */
    public static function limitFor(string $path): ?int
    {
        if (! str_starts_with($path, '/webhooks/') && ! str_starts_with($path, '/legal/meta/')) {
            return null;
        }
        $best = null;
        foreach (self::LIMITS as $prefix => $bytes) {
            if (str_starts_with($path, $prefix) && ($best === null || strlen($prefix) > strlen($best))) {
                $best = $prefix;
            }
        }

        return $best !== null ? self::LIMITS[$best] : self::DEFAULT_BYTES;
    }

    /** @param  array<string, mixed>  $server  `$_SERVER` */
    public static function tooLarge(array $server): bool
    {
        $uri = is_string($server['REQUEST_URI'] ?? null) ? $server['REQUEST_URI'] : '';
        // Como el enrutador de Laravel: sin la consulta y decodificada (`/%77ebhooks/ses` también es `/webhooks/ses`).
        $path = '/'.ltrim(rawurldecode(explode('?', $uri, 2)[0]), '/');
        $limit = self::limitFor($path);
        $length = $server['CONTENT_LENGTH'] ?? $server['HTTP_CONTENT_LENGTH'] ?? null;

        return $limit !== null && is_numeric($length) && (int) $length > $limit;
    }
}
