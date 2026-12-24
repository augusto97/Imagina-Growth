<?php

declare(strict_types=1);

namespace App\Domain\Messaging\WebChat;

use App\Domain\Inbox\Media\InboxMedia;
use App\Domain\Messaging\Models\Message;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * La foto o el PDF que el negocio manda por el chat de la web (0.32.0, revisión de módulos C9). `WebChatDriver` manda
 * `image` y `document`: el archivo queda en `payload.media` del saliente y el navegador lo recibe en la consulta.
 *
 * - Un archivo subido desde la bandeja (`message_attachments`, `inbox/{espacio}/out/…`) se firma de nuevo en cada
 *   consulta con `InboxMedia::publicUrl` (la URL guardada vence en un día y el chat se puede abrir después).
 * - La foto de un producto (`ProductPhotos`, del catálogo) es la URL https del catálogo; si el mensaje ya lleva la
 *   tarjeta de ese producto (`WebChatRich::cards`) con la misma foto, no se repite.
 * - El chat de antes del plugin 0.1.11 no sabe pintarlo: recibe el enlace en el texto (`asText`).
 */
final class WebChatMedia
{
    /** Los tipos que muestra el chat de la web. */
    public const TYPES = ['image', 'document'];

    /**
     * La ruta del archivo subido de cada saliente con adjunto, en una consulta.
     *
     * @param  Collection<int, Message>  $messages
     * @return array<string, string> id del mensaje → ruta en el disco privado
     */
    public static function files(Collection $messages): array
    {
        $ids = $messages->filter(fn (Message $m) => $m->direction === 'out' && is_array(((array) ($m->payload ?? []))['media'] ?? null))->pluck('id')->all();
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach (DB::table('message_attachments')->whereIn('message_id', $ids)->whereNotNull('disk_path')->get(['message_id', 'disk_path']) as $row) {
            if (is_string($row->disk_path) && str_contains($row->disk_path, '/out/')) {
                $out[(string) $row->message_id] = $row->disk_path;
            }
        }

        return $out;
    }

    /**
     * El archivo de un saliente tal como va al navegador, o null.
     *
     * @param  list<array<string, mixed>>  $cards  las tarjetas del mismo mensaje
     * @return array{type: string, url: string, name: string|null}|null
     */
    public static function of(Message $message, ?string $path, array $cards = []): ?array
    {
        $media = ((array) ($message->payload ?? []))['media'] ?? null;
        if ($message->direction !== 'out' || ! is_array($media) || ! in_array($media['type'] ?? null, self::TYPES, true)) {
            return null;
        }
        $type = (string) $media['type'];
        // El nombre con que lo mandó el negocio, también con espacios y tildes (0.87.0: «Lista de precios 2027.pdf»).
        $filename = is_string($media['filename'] ?? null) && preg_match('#^[^/\\\\\p{C}]{1,100}\.[a-z0-9]{2,4}$#u', $media['filename']) === 1 ? $media['filename'] : null;
        $url = $path !== null
            ? InboxMedia::publicUrl($path, $filename ?? 'archivo.'.pathinfo($path, PATHINFO_EXTENSION))
            : (is_string($media['url'] ?? null) ? $media['url'] : '');
        if (preg_match('#^https?://#i', $url) !== 1) {
            return null;
        }
        if ($type === 'image' && $path === null) {
            foreach ($cards as $card) {
                if (($card['kind'] ?? null) === 'product' && ($card['image'] ?? null) === $url) {
                    return null;
                }
            }
        }

        return ['type' => $type, 'url' => $url, 'name' => $type === 'document' ? ($filename ?? 'archivo.pdf') : null];
    }

    /**
     * Para el chat de antes (sin `v=3`): el enlace al final del texto, para que se pueda abrir.
     *
     * @param  array{type: string, url: string, name: string|null}  $media
     */
    public static function asText(string $text, array $media): string
    {
        $label = $media['type'] === 'image' ? __('Foto') : ($media['name'] ?? __('Archivo'));

        return trim($text."\n\n".$label.': '.$media['url']);
    }
}
