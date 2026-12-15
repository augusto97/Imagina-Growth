<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Push;

/**
 * Lo que va cifrado al navegador en cada aviso (0.57.0, api-connector.md §8.3): un JSON de claves cortas que lee el
 * service worker del plugin (`igr-push-sw.js`).
 *
 * `{t: título ≤ 60, b: texto ≤ 140, u: URL rastreada, i: ícono https o null, m: imagen https o null, g: tag, o: URL de
 * baja}`. Los cuatro enlaces van en https (el service worker descarta los demás): `u` y `o` suben de `http://` a
 * `https://` y una imagen o un ícono que no es https no va. Nunca lleva datos personales más allá de lo que escribió el negocio (el aviso se ve en la pantalla bloqueada).
 * Cabe en `MAX_BYTES` (3.000): si no, primero se quita la imagen, luego el ícono y por último se acorta el texto.
 */
final class PushPayload
{
    public const MAX_BYTES = 3000;

    public const TITLE_MAX = 60;

    public const BODY_MAX = 140;

    /** El tema (`Topic`) del servicio de push: hasta 32 caracteres URL-safe. */
    public const TOPIC_MAX = 32;

    /**
     * @param  array{title?: mixed, body?: mixed, url?: mixed, image?: mixed, topic?: mixed}  $push  lo que guardó el despachador
     */
    public static function build(array $push, ?string $icon, string $offUrl): string
    {
        $data = [
            't' => self::clip((string) ($push['title'] ?? ''), self::TITLE_MAX),
            'b' => self::clip((string) ($push['body'] ?? ''), self::BODY_MAX),
            'u' => self::web($push['url'] ?? null),
            'i' => self::https($icon),
            'm' => self::https($push['image'] ?? null),
            'g' => self::topic($push['topic'] ?? null),
            'o' => self::web($offUrl),
        ];
        foreach (['m', 'i'] as $drop) {
            if (strlen(self::encode($data)) <= self::MAX_BYTES) {
                break;
            }
            $data[$drop] = null;
        }
        while (strlen(self::encode($data)) > self::MAX_BYTES && mb_strlen((string) $data['b']) > 0) {
            $data['b'] = mb_substr((string) $data['b'], 0, max(0, mb_strlen((string) $data['b']) - 20));
        }

        return self::encode($data);
    }

    /** Un tema válido (letras, números, `-` y `_`, hasta 32) o null. */
    public static function topic(mixed $topic): ?string
    {
        return is_string($topic) && preg_match('/^[A-Za-z0-9_-]{1,'.self::TOPIC_MAX.'}$/', $topic) === 1 ? $topic : null;
    }

    /** Texto de una línea, sin etiquetas ni caracteres de control, cortado a `$max` con «…». */
    public static function clip(string $text, int $max): string
    {
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim((string) preg_replace('/[\s\x00-\x1F\x7F]+/u', ' ', $text));
        if (mb_strlen($text) <= $max) {
            return $text;
        }

        return rtrim(mb_substr($text, 0, $max - 1)).'…';
    }

    /** El enlace del aviso (el rastreado del despachador) o el de la baja, siempre en https. */
    private static function web(mixed $url): ?string
    {
        if (! is_string($url) || preg_match('#^https?://#i', $url) !== 1) {
            return null;
        }

        return self::https((string) preg_replace('#^http://#i', 'https://', $url));
    }

    private static function https(mixed $url): ?string
    {
        return is_string($url) && strlen($url) <= 2000 && str_starts_with(strtolower($url), 'https://') && filter_var($url, FILTER_VALIDATE_URL) !== false ? $url : null;
    }

    /** @param array<string, string|null> $data */
    private static function encode(array $data): string
    {
        return (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
