<?php

declare(strict_types=1);

namespace App\Domain\Cases\Chat;

use App\Domain\Cases\Models\SupportCase;
use App\Domain\Cases\Models\SupportCaseFile;
use App\Domain\Cases\Support\CaseFiles;
use App\Domain\Inbox\Media\InboxMedia;
use App\Domain\Inbox\Models\MessageAttachment;
use App\Domain\Inbox\Outcomes\OutcomeFacts;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use Illuminate\Support\Facades\Storage;

/**
 * Las fotos y los documentos que la persona mandó en el chat y sirven de prueba para su caso (0.92.0, docs/diseno/casos-pqr-ayuda.md §3): los de
 * esta vez, lo mismo que «Abrir un caso» deja marcado en el panel (`CaseNew`). Uno que no se puede copiar (venció, pesa demasiado, no alcanzó a
 * bajar) no está: por una foto nadie se queda sin su caso.
 */
final class ChatFiles
{
    private const MESSAGES = 60;

    /** Para sumarle algo a uno que ya existe: lo que llegó después de abrirlo o, si la IA lo pide enseguida, lo de hace un momento. */
    private const JUST_NOW = 30;

    /**
     * @param  SupportCase|null  $for  el caso al que se le suman: sin las que ya tiene
     * @return list<MessageAttachment> en el orden en que llegaron, hasta las que caben en un envío
     */
    public static function of(Conversation $chat, ?SupportCase $for = null): array
    {
        $since = OutcomeFacts::since($chat);
        if ($for !== null) {
            $opened = $for->created_at ?? now();
            $since = max($since, min($opened, now()->subMinutes(self::JUST_NOW)));
        }
        $messages = Message::query()->where('conversation_id', $chat->id)->where('direction', 'in')->where('created_at', '>=', $since)
            ->orderByDesc('created_at')->orderByDesc('id')->limit(self::MESSAGES)->pluck('id')->all();
        if ($messages === []) {
            return [];
        }
        $has = $for === null ? [] : SupportCaseFile::query()->where('case_id', $for->id)->get(['mime', 'size'])->map(fn (SupportCaseFile $f): string => $f->mime.':'.$f->size)->all();
        $order = array_flip($messages);

        return array_values(MessageAttachment::query()->whereIn('message_id', $messages)->whereNotNull('disk_path')->where('kind', '!=', 'sticker')->get()
            ->filter(function (MessageAttachment $a) use ($has): bool {
                $size = self::size($a);

                return $size !== null && ! in_array(InboxMedia::bare($a->mime).':'.$size, $has, true);
            })->sortBy(fn (MessageAttachment $a): int => $order[$a->message_id])->take(CaseFiles::MAX)->reverse()->all());
    }

    /** Cuánto pesa; null si no sirve de prueba o ya no se puede copiar. */
    private static function size(MessageAttachment $file): ?int
    {
        $path = $file->getAttribute('disk_path');
        if (! in_array(InboxMedia::bare($file->mime), CaseFiles::TYPES, true) || ! is_string($path) || ! Storage::disk(InboxMedia::DISK)->exists($path)) {
            return null;
        }
        $size = (int) Storage::disk(InboxMedia::DISK)->size($path);

        return $size <= InboxMedia::MAX_BYTES ? $size : null;
    }
}
