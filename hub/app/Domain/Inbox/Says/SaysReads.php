<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Says;

use App\Domain\Messaging\Models\Conversation;
use Illuminate\Support\Facades\DB;

/**
 * Lo que ya se leyó de los mensajes (0.93.0, `message_condition_reads`): qué ideas dijo la persona en unos mensajes seguidos o en todo el chat
 * desde que se abrió, y si todavía se está leyendo.
 */
final class SaysReads
{
    public const YES = 'yes';

    public const NO = 'no';

    /** Se está leyendo (o le falta el turno). */
    public const PENDING = 'pending';

    /** Nadie ha preguntado esa idea en estos mensajes. */
    public const UNREAD = 'unread';

    /** Pasado este tiempo desde que llegó, un mensaje sin leer ya no se está leyendo: nadie lo va a leer. */
    private const FRESH_SECONDS = 90;

    public function __construct(private readonly PhraseList $phrases) {}

    /**
     * ¿Dijo esa idea en estos mensajes?
     *
     * @return array{answer: string, place: array{0: string, 1: int, 2: int}|null, failed: string|null}
     */
    public function answer(string $workspaceId, Burst $burst, string $key): array
    {
        $rows = self::rows($workspaceId, $burst->ids());
        foreach ($rows as $row) {
            if (isset($row['said'][$key])) {
                return ['answer' => self::YES, 'place' => $row['said'][$key], 'failed' => null];
            }
        }
        $last = $burst->key();
        $read = $last !== null ? ($rows[$last] ?? null) : null;
        $answer = match (true) {
            $last === null => $burst->waiting() ? self::PENDING : self::NO,       // solo saludó
            $read !== null && in_array($key, $read['asked'], true) => self::NO,
            $read !== null && $read['failed'] !== null => self::NO,               // la IA no contestó: «no», nunca se queda esperando
            $read !== null => self::UNREAD,
            isset($this->phrases->inUse($workspaceId)[$key]) && $burst->newest()->created_at?->greaterThan(now()->subSeconds(self::FRESH_SECONDS)) === true => self::PENDING,
            default => self::UNREAD,
        };

        return ['answer' => $answer, 'place' => null, 'failed' => $read['failed'] ?? null];
    }

    /**
     * Las ideas que dijo la persona en este chat desde que se abrió (o en el último día, si todavía no tiene hora de apertura).
     *
     * @return list<string> `phrase_key`
     */
    public function inChat(Conversation $conversation): array
    {
        $since = $conversation->opened_at ?? now()->subDay();
        $rows = DB::table('message_condition_reads as r')->join('messages as m', 'm.id', '=', 'r.message_id')->where('r.workspace_id', $conversation->workspace_id)
            ->where('m.conversation_id', $conversation->id)->where('m.direction', 'in')->where('m.created_at', '>=', $since)->orderByDesc('m.id')->limit(50)->pluck('r.said');
        $keys = [];
        foreach ($rows as $said) {
            $keys += (array) json_decode((string) $said, true);
        }

        return array_map(strval(...), array_keys($keys));
    }

    /**
     * @param  list<string>  $messageIds
     * @return array<string, array{asked: list<string>, said: array<string, array{0: string, 1: int, 2: int}>, failed: string|null}>
     */
    public static function rows(string $workspaceId, array $messageIds): array
    {
        $out = [];
        foreach ($messageIds === [] ? [] : DB::table('message_condition_reads')->where('workspace_id', $workspaceId)->whereIn('message_id', $messageIds)->get() as $row) {
            $said = [];
            foreach ((array) json_decode((string) $row->said, true) as $key => $place) {
                if (is_array($place) && count($place) === 3) {
                    $said[(string) $key] = [(string) $place[0], (int) $place[1], (int) $place[2]];
                }
            }
            $out[(string) $row->message_id] = [
                'asked' => array_values(array_map(strval(...), (array) json_decode((string) $row->asked, true))),
                'said' => $said,
                'failed' => $row->failed === null ? null : (string) $row->failed,
            ];
        }

        return $out;
    }
}
