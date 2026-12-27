<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Email\Mailbox;

use App\Domain\Inbox\Media\InboxMedia;
use App\Domain\Inbox\Models\MessageAttachment;
use App\Domain\Messaging\Email\Inbound\InboundMail;
use App\Domain\Messaging\Email\Inbound\MailAttachment;
use App\Domain\Messaging\Models\Message;
use Illuminate\Support\Facades\Storage;

/**
 * Los archivos de un correo en su chat (0.96.0, docs/diseno/correo-que-entra.md §4). Un correo trae varios y cada uno es una fila de
 * `message_attachments`, con su nombre:
 *
 * - **Una foto pegada en el texto se ve en el chat**; el logo de la firma, no: queda guardado para «Ver el correo original».
 * - **Lo que puede hacer daño al abrirlo** (programas, macros, páginas) y **lo que pesa más del tope** no se guarda: queda su nombre, y
 *   `missing()` dice por qué. El original sigue en el buzón del negocio.
 */
final class MailFiles
{
    /** Una imagen del texto con menos peso es un logo, un botón o el punto invisible que avisa que se abrió. */
    private const PHOTO_BYTES = 40 * 1024;

    /** Más archivos que estos no se guardan de un solo correo. */
    private const MAX = 50;

    /** Las imágenes que muestra un navegador; las demás (HEIC, TIFF) se descargan. */
    private const SHOWN = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/bmp', 'image/avif'];

    private const PREFIX = 'mail:';

    /** Los guarda en el mensaje. Se puede repetir: los que ya están no se guardan otra vez. */
    public static function store(Message $message, InboundMail $mail): void
    {
        $known = MessageAttachment::query()->where('message_id', $message->id)->pluck('provider_media_id')->all();
        foreach (array_slice($mail->attachments, 0, self::MAX) as $n => $file) {
            if (! in_array(self::PREFIX.$n, $known, true)) {
                self::one($message, $n, $file);
            }
        }
    }

    /** @return list<string> cómo se llaman, sin lo que va dentro del texto: lo que la IA sabe de ellos */
    public static function names(InboundMail $mail): array
    {
        return array_slice(array_values(array_map(fn (MailAttachment $a): string => mb_substr($a->name, 0, 120), array_filter($mail->attachments, fn (MailAttachment $a): bool => ! $a->inline))), 0, 10);
    }

    /** Por qué un archivo de un correo no está: `too_large` o `unsafe`. null si está o si no es de un correo. */
    public static function missing(MessageAttachment $file): ?string
    {
        return $file->getAttribute('disk_path') !== null || ! str_starts_with((string) $file->provider_media_id, self::PREFIX) ? null
            : ((int) $file->getAttribute('size') > InboxMedia::MAX_BYTES ? 'too_large' : 'unsafe');
    }

    /**
     * Los archivos de un correo que sale, para guardarlos en el mensaje (`payload.files`). Solo los que alguien subió para mandar en ese negocio.
     *
     * @param  mixed  $letter  `OutboundMessage::$context['letter']`
     * @return array{files?: list<array{path: string, name: string, mime: string}>}
     */
    public static function sending(string $workspaceId, mixed $letter): array
    {
        $files = [];
        foreach (is_array($letter) && is_array($letter['files'] ?? null) ? $letter['files'] : [] as $file) {
            if (is_array($file) && is_string($file['path'] ?? null) && str_starts_with($file['path'], 'inbox/'.$workspaceId.'/out/')) {
                $files[] = ['path' => $file['path'], 'name' => mb_substr((string) ($file['name'] ?? 'archivo'), 0, 120), 'mime' => (string) ($file['mime'] ?? 'application/octet-stream')];
            }
        }

        return $files === [] ? [] : ['files' => $files];
    }

    /**
     * Lo que llevan por dentro, al armar el correo.
     *
     * @param  list<array{path: string, name: string, mime: string}>  $files
     * @return list<array{content: string, name: string, mime: string}>
     */
    public static function contents(array $files): array
    {
        return array_map(fn (array $file): array => ['content' => (string) Storage::disk(InboxMedia::DISK)->get($file['path']), 'name' => $file['name'], 'mime' => $file['mime']], $files);
    }

    /** ¿Falta alguno? Alguien lo borró mientras el correo esperaba su turno: sin él no sale. */
    public static function gone(mixed $files): bool
    {
        return is_array($files) && array_filter($files, fn (mixed $f): bool => ! is_array($f) || ! Storage::disk(InboxMedia::DISK)->exists((string) ($f['path'] ?? ''))) !== [];
    }

    private static function one(Message $message, int $n, MailAttachment $file): void
    {
        $size = $file->size();
        $path = null;
        $mime = $file->mail ? 'message/rfc822' : InboxMedia::bare($file->mime);
        if ($size <= InboxMedia::MAX_BYTES && ! $file->risky()) {
            $bytes = $file->content();
            $size = strlen($bytes);
            $mime = $file->mail ? $mime : self::type($mime, $bytes);
            $path = $size > 0 && ! MailAttachment::riskyMime($mime) ? InboxMedia::putInbound($message->workspace_id, $bytes, $mime) : null;
        }
        MessageAttachment::query()->create([
            'workspace_id' => $message->workspace_id, 'message_id' => $message->id, 'kind' => self::kind($mime), 'mime' => mb_substr($mime, 0, 100), 'size' => $size,
            'disk_path' => $path, 'provider_media_id' => self::PREFIX.$n, 'name' => $file->name, 'content_id' => $file->contentId !== null ? mb_substr($file->contentId, 0, 190) : null,
            'inline' => $file->inline && ($size < self::PHOTO_BYTES || $path === null || self::repeated($message, $size)),
        ]);
    }

    /** El tipo que dice el correo no manda: un programa puede llamarse «factura.pdf». */
    private static function type(string $declared, string $bytes): string
    {
        $seen = InboxMedia::detect(null, $declared, $bytes);
        // Un documento de Office es un zip por dentro, y una tabla, texto: ahí el correo es más exacto.
        $vague = in_array($seen, ['application/zip', 'text/plain', ...InboxMedia::GENERIC_MIMES], true) && ! in_array($declared, InboxMedia::GENERIC_MIMES, true);

        return $vague ? $declared : $seen;
    }

    /** ¿Ya venía en otro correo de esa persona? Es el mismo logo, o la foto de antes que vuelve citada. */
    private static function repeated(Message $message, int $size): bool
    {
        return MessageAttachment::query()->where('size', $size)->whereNotNull('content_id')
            ->whereIn('message_id', Message::query()->where('conversation_id', $message->conversation_id)->where('direction', 'in')->where('id', '!=', $message->id)->select('id'))->exists();
    }

    private static function kind(string $mime): string
    {
        return match (true) {
            in_array($mime, self::SHOWN, true) => 'image',
            str_starts_with($mime, 'audio/') => 'audio',
            str_starts_with($mime, 'video/') => 'video',
            default => 'document',
        };
    }
}
