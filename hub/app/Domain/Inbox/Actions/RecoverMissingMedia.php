<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Actions;

use App\Domain\Inbox\Jobs\StoreInboundMedia;
use App\Domain\Inbox\Models\MessageAttachment;
use App\Domain\Messaging\Models\Message;

/**
 * Pide otra vez los archivos del chat que nunca se bajaron (0.79.0): los que el equipo envió desde la app del celular antes de
 * esta versión y los de un trabajo que se perdió. Un archivo que ya falló dice por qué en el chat (`media_problem`) y no se
 * repite solo. WhatsApp guarda los archivos unos días, así que solo se miran los de las últimas dos semanas.
 */
final class RecoverMissingMedia
{
    public const DAYS = 14;

    /** Los de hace un momento pueden estar bajando (`StoreInboundMedia::backoff` suma unos 8 minutos). */
    private const FRESH_MINUTES = 20;

    private const KINDS = ['image', 'audio', 'video', 'document', 'sticker'];

    /** Corre con el espacio de trabajo activo. Devuelve cuántos pidió. */
    public function handle(string $workspaceId, int $limit = 200): int
    {
        $rows = MessageAttachment::query()->whereNull('disk_path')->whereIn('kind', self::KINDS)
            ->whereBetween('created_at', [now()->subDays(self::DAYS), now()->subMinutes(self::FRESH_MINUTES)])
            ->orderByDesc('id')->limit(2000)->get(['id', 'message_id']);
        $count = 0;
        foreach ($rows->chunk(200) as $chunk) {
            $messages = Message::query()->whereIn('id', $chunk->pluck('message_id')->all())->get(['id', 'payload'])->keyBy('id');
            foreach ($chunk as $attachment) {
                $payload = (array) ($messages->get($attachment->message_id)->payload ?? []);
                if (! is_array($payload['media'] ?? null) || isset($payload['media_problem']) || ! empty($payload['revoked'])) {
                    continue;
                }
                StoreInboundMedia::dispatch($workspaceId, $attachment->id);
                if (++$count >= $limit) {
                    return $count;
                }
            }
        }

        return $count;
    }
}
