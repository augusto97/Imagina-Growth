<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Support\Undelivered;
use App\Domain\Knowledge\Support\SendableFile;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Support\Ids\PrefixedId;
use Carbon\CarbonInterface;

/**
 * Los archivos de la biblioteca que ya le llegaron a la persona en este chat (0.87.0), los haya mandado la IA o alguien del equipo
 * con «@»: el evento `message` guarda en `data.file` cuál fue y qué versión. El agente lo sabe antes de responder y no lo repite
 * en un día (`SendFileTools`). Uno que no salió no cuenta, y uno que reemplazaron es otro.
 */
final class SentFiles
{
    private const HOURS = 24;

    /** @return list<array{source: string, version: string, name: string, minutes: int}> los del último día, del más viejo al más nuevo */
    public static function for(AgentRun $run): array
    {
        return $run->sentFiles ??= $run->conversation !== null ? self::since($run->conversation, now()->subHours(self::HOURS)) : [];
    }

    /**
     * Lo que se guarda del archivo en el evento del mensaje.
     *
     * @return array{source: string, version: string, name: string}
     */
    public static function mark(SendableFile $file): array
    {
        return ['source' => $file->id, 'version' => $file->version, 'name' => $file->name];
    }

    /**
     * Cuántas veces está este archivo, tal como está ahora.
     *
     * @param  list<array{source: string, version: string, name: string, minutes: int}>  $sent
     */
    public static function times(array $sent, SendableFile $file): int
    {
        return count(array_filter($sent, fn (array $f): bool => $f['source'] === $file->id && $f['version'] === $file->version));
    }

    /**
     * Lo que lee el agente en el contexto del mensaje.
     *
     * @return list<string>
     */
    public static function lines(AgentRun $run): array
    {
        if ($run->sendableFiles === [] || ($sent = self::for($run)) === []) {
            return [];
        }
        $names = array_map(fn (array $f): string => '«'.$f['name'].'» (hace '.($f['minutes'] < 60 ? max(1, $f['minutes']).' min' : intdiv($f['minutes'], 60).' h').')', array_values(array_column($sent, null, 'source')));

        return ['Archivos que ya le llegaron en este chat: '.implode(', ', $names).'. Los tiene más arriba: no se los mandes otra vez, salvo que diga que no le llegó o lo vuelva a pedir.'];
    }

    /** @return list<array{source: string, version: string, name: string, minutes: int}> */
    public static function since(Conversation $conversation, CarbonInterface $since): array
    {
        $events = ConversationEvent::query()->where('conversation_id', $conversation->id)->where('created_at', '>=', $since)
            ->where('kind', 'message')->whereNotNull('data->file')->orderBy('id')->get(['data', 'message_id', 'created_at']);
        if ($events->isEmpty()) {
            return [];
        }
        $ids = $events->map(fn (ConversationEvent $e): ?string => PrefixedId::decode(Message::ID_PREFIX, (string) $e->getAttribute('message_id')))->filter()->all();
        $lost = Message::query()->whereIn('id', $ids)->whereIn('status', Undelivered::STATUSES)->pluck('id')->map(fn (mixed $id): string => PrefixedId::encode(Message::ID_PREFIX, (string) $id))->all();
        $out = [];
        foreach ($events as $event) {
            // Un correo (0.96.0) puede llevar varios: `file` es el primero y `files`, los demás.
            foreach ([$event->data['file'] ?? null, ...array_values((array) ($event->data['files'] ?? []))] as $file) {
                if (! is_array($file) || ! is_string($file['source'] ?? null) || in_array($event->getAttribute('message_id'), $lost, true)) {
                    continue;
                }
                $out[] = ['source' => $file['source'], 'version' => (string) ($file['version'] ?? ''), 'name' => (string) ($file['name'] ?? ''), 'minutes' => (int) $event->created_at?->diffInMinutes(now(), true)];
            }
        }

        return $out;
    }
}
