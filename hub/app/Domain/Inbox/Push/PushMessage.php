<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Push;

/**
 * Lo que dice un aviso del celular o del navegador del equipo (0.77.0): de qué se trata (`title`, `body`) y qué abre
 * (`url`, siempre una ruta de la app: el service worker no abre otra cosa).
 *
 * - `tag`: los avisos con la misma etiqueta se reemplazan (uno por chat, cita o lead).
 * - `ring`: si suena o vibra. En falso, el aviso se actualiza sin hacer ruido.
 * - `unread`: el chat (`conversations.id`) del que avisa: si hubo que repetirlo más tarde y alguien ya lo leyó, no sale (0.84.0).
 *
 * El contenido viaja cifrado de extremo a extremo (RFC 8291): el servicio de push de Google, Apple o Mozilla solo ve el
 * tamaño. Nunca se registra (docs/avisos.md §2).
 */
final class PushMessage
{
    public const TITLE_MAX = 80;

    public const BODY_MAX = 240;

    private const BUSINESS_MAX = 30;

    /** Cuánto se muestra de lo que escribió el cliente. */
    public const QUOTE_MAX = 140;

    /**
     * Topes en bytes: el contenido de un push no puede pasar de 4 KB cifrado. Con estos cabe siempre en los 2820 bytes a los
     * que la librería rellena cada envío, así todos pesan igual y el tamaño no dice nada.
     */
    private const TITLE_BYTES = 400;

    private const BODY_BYTES = 1500;

    /**
     * @param  list<array{action: string, title: string}>  $actions  botones (`take`, `reply` o `review`): cada uno abre `url`
     *                                                               con `?accion=…`
     */
    public function __construct(
        public readonly string $title,
        public readonly string $url,
        public readonly ?string $body = null,
        public readonly ?string $tag = null,
        public readonly bool $ring = true,
        public readonly array $actions = [],
        public readonly ?string $unread = null,
    ) {}

    /** @return array<string, mixed> para repetirlo desde la cola (`ResendPush`, cifrado) */
    public function toArray(): array
    {
        return get_object_vars($this);
    }

    /** @param array<string, mixed> $a */
    public static function fromArray(array $a): self
    {
        $text = fn (string $key): ?string => is_string($a[$key] ?? null) ? $a[$key] : null;

        return new self((string) $text('title'), (string) $text('url'), $text('body'), $text('tag'), ($a['ring'] ?? true) === true,
            array_values(array_filter(array_map(fn ($b) => is_array($b) && isset($b['action'], $b['title'])
                ? ['action' => (string) $b['action'], 'title' => (string) $b['title']] : null, (array) ($a['actions'] ?? [])))), $text('unread'));
    }

    /**
     * El contenido que se cifra. Nunca vacío: un push sin datos deja al celular sin nada que decir.
     *
     * @param  string|null  $business  de qué negocio es, si este navegador recibe los de varios (0.78.0)
     */
    public function payload(?string $business = null): string
    {
        $name = self::clip($business, self::BUSINESS_MAX, 120);
        $from = $name !== '' ? ' · '.$name : '';
        $title = self::clip($this->title, self::TITLE_MAX - (int) grapheme_strlen($from), self::TITLE_BYTES - strlen($from));
        $title = $title !== '' ? $title.$from : '';
        $buttons = array_map(fn (array $a) => ['action' => $a['action'], 'title' => self::clip($a['title'], 24, 96)], array_slice($this->actions, 0, 2));

        return (string) json_encode([
            'title' => $title !== '' ? $title : __('Tienes mensajes sin leer en Conversaciones'),
            ...array_filter(['body' => self::clip($this->body, self::BODY_MAX, self::BODY_BYTES), 'url' => $this->url,
                'tag' => $this->tag !== null ? mb_strcut($this->tag, 0, 100) : null, 'actions' => $buttons]),
            'ring' => $this->ring,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * El comienzo de un texto en una sola línea, con «…» si se corta: sin partir una palabra ni un emoji (los compuestos,
     * como una familia o una bandera, cuentan como uno).
     */
    public static function clip(?string $text, int $max, int $bytes = self::BODY_BYTES): string
    {
        $clean = mb_scrub((string) $text, 'UTF-8');
        // Sin los caracteres que cambian el sentido de la lectura: un nombre no puede disfrazar el resto del aviso.
        $clean = (string) preg_replace('/[\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $clean);
        $clean = trim((string) preg_replace('/[\p{Cc}\p{Z}]+/u', ' ', $clean));
        if ($clean === '' || ((int) grapheme_strlen($clean) <= $max && strlen($clean) <= $bytes)) {
            return $clean;
        }
        $cut = (string) grapheme_substr($clean, 0, $max - 1);
        if (strlen($cut) > $bytes - 3) {
            $cut = (string) grapheme_extract($cut, $bytes - 3, GRAPHEME_EXTR_MAXBYTES);
        }
        $space = mb_strrpos($cut, ' ');
        if ($space !== false && $space >= (int) (mb_strlen($cut) * 0.7)) {
            $cut = mb_substr($cut, 0, $space);
        }
        $cut = (string) preg_replace('/[\s,;:.–-]+$/u', '', $cut);

        return $cut === '' ? '' : $cut.'…';
    }
}
