<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Email\Mailbox;

use App\Domain\Inbox\Media\InboxMedia;
use App\Domain\Inbox\Models\MessageAttachment;
use App\Domain\Intelligence\Insights\Money;
use App\Domain\Messaging\Channels\Drivers\MailboxDriver;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Models\Workspace;
use InvalidArgumentException;

/**
 * Un correo que una persona escribió en un chat (0.96.0, docs/diseno/correo-que-entra.md §4): lo que va además del texto. En WhatsApp cada
 * archivo es un mensaje; aquí todo sale en un solo correo, con sus archivos y su copia.
 */
final readonly class MailDraft
{
    public const MAX_FILES = 10;

    /** Los archivos de un correo, entre todos. Al viajar pesan un tercio más, y casi ningún buzón recibe más de 25 MB. */
    public const MAX_BYTES = 15 * 1024 * 1024;

    /**
     * @param  list<array{id: string, name: string, kind: string, mime: string, size: int, voice: bool, path: string, library?: array{source: string, version: string, name: string}}>  $files
     * @param  list<array{email: string, name?: string}>  $cc
     */
    private function __construct(public array $files, public array $cc) {}

    /**
     * @param  array<string, mixed>  $input  como en `SendInboxMessage::handle`: `upload_id`, `files` (más subidos) y `cc`
     *
     * @throws InvalidArgumentException con lo que hay que corregir
     */
    public static function of(Conversation $conversation, array $input, string $text): self
    {
        $over = mb_strlen($text) - MailboxDriver::MAX_TEXT;
        if ($over > 0) {
            throw new InvalidArgumentException(trans_choice('{1} Es muy largo: sobra :n letra.|[2,*] Es muy largo: sobran :n letras. Mándalo mejor como un archivo.', $over, ['n' => Money::number($over)]));
        }
        $files = [];
        foreach (self::ids($input) as $id) {
            $files[] = InboxMedia::pending($conversation->workspace_id, $conversation->id, $id) ?? throw new InvalidArgumentException(__('El archivo ya no está: vuelve a adjuntarlo.'));
        }
        if (count($files) > self::MAX_FILES) {
            throw new InvalidArgumentException(__('Un correo lleva hasta :max archivos.', ['max' => self::MAX_FILES]));
        }
        if (array_sum(array_column($files, 'size')) > self::MAX_BYTES) {
            throw new InvalidArgumentException(__('Los archivos de un correo pesan hasta 15 MB entre todos. Manda uno por correo o comparte un enlace.'));
        }

        return new self($files, MailCopies::read(Workspace::query()->findOrFail($conversation->workspace_id), $input['cc'] ?? null));
    }

    /**
     * Los archivos que nombra la pantalla: el de siempre (`upload_id`) y los demás (`files`).
     *
     * @param  array<string, mixed>  $input
     * @return list<string>
     */
    public static function ids(array $input): array
    {
        return array_values(array_unique(array_filter([$input['upload_id'] ?? null, ...(is_array($input['files'] ?? null) ? $input['files'] : [])], fn (mixed $id): bool => is_string($id) && $id !== '')));
    }

    /**
     * Lo que el despachador necesita (`OutboundMessage::$context['letter']`).
     *
     * @return array{cc: list<array{email: string, name?: string}>, files: list<array{path: string, name: string, mime: string}>}
     */
    public function letter(): array
    {
        return ['cc' => $this->cc, 'files' => array_map(fn (array $f): array => ['path' => $f['path'], 'name' => $f['name'], 'mime' => $f['mime']], $this->files)];
    }

    /** Los archivos quedan con su mensaje, cada uno con su nombre. */
    public function attach(Conversation $conversation, string $messageId): void
    {
        foreach ($this->files as $file) {
            MessageAttachment::query()->create([
                'workspace_id' => $conversation->workspace_id, 'message_id' => $messageId, 'kind' => $file['kind'], 'mime' => $file['mime'], 'size' => $file['size'],
                'disk_path' => $file['path'], 'name' => $file['name'], 'created_at' => now(),
            ]);
            InboxMedia::forget($conversation->workspace_id, $conversation->id, $file['id']);
        }
    }
}
