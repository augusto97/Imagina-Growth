<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Email\Mailbox;

use App\Domain\Inbox\Media\InboxMedia;
use App\Domain\Inbox\Models\MessageAttachment;
use App\Domain\Messaging\Email\Inbound\MailHtml;
use App\Domain\Messaging\Models\InboundEmail;
use App\Domain\Messaging\Models\Message;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Throwable;

/**
 * «Ver el correo original» y «Descargar el correo» (0.96.0, docs/diseno/correo-que-entra.md §4): la página como venía, limpia (`MailHtml`), con
 * las imágenes que traía adentro; o el correo como un archivo `.eml`. También el que mandó el negocio, para ver lo que recibió el cliente.
 *
 * El `.eml` no es el que llegó: ese se borra apenas entra al chat (docs/cumplimiento.md §10.22). Se arma con lo que se guardó, para abrirlo en
 * otro programa o archivarlo.
 */
final class MailOriginal
{
    /** Las imágenes de adentro que se pintan en la página, en total. */
    private const PICTURES_MAX = 12 * 1024 * 1024;

    /** @return array{html: string|null, text: string|null, outside: int}|null null si no se guardó cómo venía */
    public static function view(Message $message, bool $images = false): ?array
    {
        if ($message->direction === 'out') {
            $payload = (array) $message->payload;
            $html = $payload['html'] ?? null;
            // El que se escribió en un chat, con la firma y lo citado: lo mismo que recibió la persona.
            if (is_string($html) && isset($payload['mail'])) {
                $html = MailLetter::whole(Workspace::query()->findOrFail($message->workspace_id), $payload, $html, null)['html'];
            }

            return is_string($html) && $html !== '' ? MailHtml::page($html, images: $images, marks: false) + ['text' => null] : null;
        }
        $content = self::email($message)?->content();
        if ($content === null) {
            return null;
        }
        if ($content['html'] === null) {
            return ['html' => null, 'text' => $content['text'] ?? '', 'outside' => 0];
        }

        return MailHtml::page($content['html'], self::pictures($message), $images) + ['text' => null];
    }

    /** ¿Se puede bajar? No, si llegó como spam o traía algo que puede hacer daño. */
    public static function downloadable(Message $message): bool
    {
        $mail = ((array) $message->payload)['mail'] ?? [];

        return $message->direction === 'in' && ($mail['other'] ?? null) !== 'spam'
            && ! self::files($message)->contains(fn (MessageAttachment $f): bool => MailFiles::missing($f) === 'unsafe');
    }

    public static function eml(Message $message): ?string
    {
        $stored = self::email($message);
        $content = $stored?->content();
        $from = $stored?->envelope['from'] ?? null;
        if ($stored === null || $content === null || ! is_string($from) || ! self::downloadable($message)) {
            return null;
        }
        $email = (new Email)->from(new Address($from, (string) ($stored->envelope['from_name'] ?? '')))->subject((string) $stored->subject)->date($stored->received_at->toImmutable());
        foreach (['to', 'cc'] as $field) {
            foreach ((array) $stored->envelope[$field] as $address) {
                rescue(fn () => $field === 'to' ? $email->addTo((string) $address) : $email->addCc((string) $address), null, false);
            }
        }
        $id = (string) ($stored->envelope['message_id'] ?? '');
        if ($id !== '') {
            rescue(fn () => $email->getHeaders()->addIdHeader('Message-ID', $id), null, false);
        }
        $content['html'] !== null ? $email->html($content['html']) : $email->text($content['text'] ?? '');
        foreach (self::files($message) as $file) {
            $bytes = self::bytes($file);
            if ($bytes === null) {
                continue;
            }
            $cid = (string) $file->getAttribute('content_id');
            $name = $file->name ?? 'archivo'.InboxMedia::extension($file->mime);
            // Una imagen del texto lleva el nombre con el que la llama la página; Symfony le pone otro, así que se cambia allá.
            if ($cid !== '' && $content['html'] !== null && stripos($content['html'], 'cid:'.$cid) !== false) {
                $email->embed($bytes, $cid, $file->mime);
            } else {
                $email->attach($bytes, $name, $file->mime);
            }
        }
        try {
            return $email->toString();
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    private static function email(Message $message): ?InboundEmail
    {
        return InboundEmail::query()->where('message_id', $message->id)->first();
    }

    /** @return Collection<int, MessageAttachment> */
    private static function files(Message $message): Collection
    {
        return MessageAttachment::query()->where('message_id', $message->id)->orderBy('id')->get()->toBase();
    }

    /** @return array<string, string> las que el texto llama «cid:…», como `data:` */
    private static function pictures(Message $message): array
    {
        $out = [];
        $left = self::PICTURES_MAX;
        foreach (self::files($message) as $file) {
            $cid = (string) $file->getAttribute('content_id');
            $mime = InboxMedia::bare($file->mime);
            $size = (int) $file->getAttribute('size');
            if ($cid === '' || $file->kind !== 'image' || $size > $left || ($bytes = self::bytes($file)) === null) {
                continue;
            }
            $left -= $size;
            $out[$cid] = 'data:'.$mime.';base64,'.base64_encode($bytes);
        }

        return $out;
    }

    private static function bytes(MessageAttachment $file): ?string
    {
        $path = $file->getAttribute('disk_path');

        return is_string($path) ? Storage::disk(InboxMedia::DISK)->get($path) : null;
    }
}
