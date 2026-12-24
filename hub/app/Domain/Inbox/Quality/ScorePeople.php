<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Quality;

use App\Domain\Messaging\Models\Message;
use App\Support\Ids\PrefixedId;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * **La** regla de quién es la nota de un chat (0.88.0, docs/diseno/equipo-en-orden.md §7): de la persona del equipo que más escribió en ese
 * tramo y, si empatan, de la que escribió de último. De nadie, si solo contestaron la IA, otro asistente o un mensaje automático.
 *
 * Tampoco es de nadie si el chat salió mal (`POOR` o menos) por un mensaje que no escribió una persona: a quien llegó a arreglar lo que
 * contestó mal la IA no se le carga esa nota.
 *
 * Sale de los eventos `message` del chat, sin IA: la misma cuenta sirve al calificar (`ScoreConversation`) y para las notas de antes
 * (`igr:quality:people`). A estas también les deja la frase que las explica, si la IA ya había señalado dónde se torció el chat.
 */
final class ScorePeople
{
    /** Las notas de antes que se completan en una corrida. */
    public const PER_RUN = 20_000;

    private const BATCH = 500;

    /** Hasta esta nota, el chat salió a medias o mal. */
    private const POOR = 3;

    /**
     * Las notas que todavía no se sabe de quién son, por tandas: las de todos los negocios o las de uno.
     *
     * @return int cuántas quedaron completas
     */
    public static function old(int $limit, ?string $workspaceId = null): int
    {
        $done = 0;
        while ($done < $limit) {
            $rows = DB::table('ai_conversation_scores')->whereNull('people_at')->when($workspaceId !== null, fn ($q) => $q->where('workspace_id', $workspaceId))
                ->orderBy('id')->limit(min(self::BATCH, $limit - $done))->get(['id', 'workspace_id']);
            foreach ($rows->groupBy('workspace_id') as $owner => $mine) {
                self::complete((string) $owner, array_values($mine->map(fn (stdClass $r): string => (string) $r->id)->all()));
            }
            $done += $rows->count();
            if ($rows->count() < self::BATCH) {
                break;
            }
        }

        return $done;
    }

    /**
     * Le pone dueño a esas notas de un mismo negocio.
     *
     * @param  list<string>  $ids  IDs internos de `ai_conversation_scores`
     */
    public static function complete(string $workspaceId, array $ids): void
    {
        if ($ids === []) {
            return;
        }
        $owners = self::owners($workspaceId, $ids);
        $groups = [];
        foreach ($ids as $id) {
            $groups[$owners[$id] ?? ''][] = $id;
        }
        foreach ($groups as $user => $mine) {
            DB::table('ai_conversation_scores')->where('workspace_id', $workspaceId)->whereIn('id', $mine)->update([
                'user_id' => $user !== '' ? (string) $user : null, 'people_at' => now(),
                'evidence_message_id' => DB::raw('COALESCE(evidence_message_id, flagged_message_id)'),
            ]);
        }
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, string> por nota, el ID interno de la persona; las que no son de nadie no salen
     */
    private static function owners(string $workspaceId, array $ids): array
    {
        $best = [];
        // De la nota a los eventos de ese chat y de ahí al mensaje por su ID (`message_id` es el público): así nunca recorre los de todo el
        // negocio. La hora del evento solo acota: la que cuenta es la del mensaje.
        $rows = DB::table('ai_conversation_scores as s')
            ->join('conversation_events as e', fn (JoinClause $j) => $j->on('e.conversation_id', '=', 's.conversation_id')->on('e.workspace_id', '=', 's.workspace_id')->where('e.kind', 'message')
                ->on('e.created_at', '>=', DB::raw('s.window_from - INTERVAL 1 HOUR'))->on('e.created_at', '<=', DB::raw('s.window_until + INTERVAL 1 HOUR')))
            ->join('messages as m', fn (JoinClause $j) => $j->on('m.id', '=', DB::raw('SUBSTRING(e.message_id, '.(strlen(Message::ID_PREFIX) + 2).')'))->on('m.workspace_id', '=', 's.workspace_id')
                ->on('m.conversation_id', '=', 's.conversation_id')->on('m.created_at', '>=', 's.window_from')->on('m.created_at', '<=', 's.window_until')->where('m.direction', 'out'))
            ->where('s.workspace_id', $workspaceId)->whereIn('s.id', $ids)->groupBy('s.id', 'e.actor')
            ->get(['s.id', 'e.actor', DB::raw('COUNT(DISTINCT m.id) AS n'), DB::raw('MAX(m.id) AS last_id')]);
        foreach ($rows as $r) {
            $rank = [(int) $r->n, (string) $r->last_id];
            if (PrefixedId::isUlid((string) $r->actor) && $rank > ($best[(string) $r->id]['rank'] ?? [0, ''])) {
                $best[(string) $r->id] = ['user' => (string) $r->actor, 'rank' => $rank];
            }
        }

        return array_diff_key(array_map(fn (array $b): string => $b['user'], $best), self::notTheirs($workspaceId, array_keys($best)));
    }

    /**
     * Las que salieron mal por un mensaje que no escribió una persona del equipo.
     *
     * @param  list<string>  $ids
     * @return array<string, true>
     */
    private static function notTheirs(string $workspaceId, array $ids): array
    {
        $flagged = DB::table('ai_conversation_scores as s')
            ->join('messages as m', fn (JoinClause $j) => $j->on('m.id', '=', 's.flagged_message_id')->on('m.workspace_id', '=', 's.workspace_id')->where('m.direction', 'out'))
            ->where('s.workspace_id', $workspaceId)->whereIn('s.id', $ids)->where('s.score', '<=', self::POOR)->pluck('s.flagged_message_id', 's.id')->all();
        $written = self::authors($workspaceId, array_values(array_map('strval', $flagged)));

        return array_fill_keys(array_keys(array_filter($flagged, fn (mixed $m): bool => ! PrefixedId::isUlid($written[(string) $m] ?? ''))), true);
    }

    /**
     * Quién escribió cada mensaje: el ID interno de la persona, `ai`…; los que no salen no los escribió nadie del equipo desde la app.
     *
     * @param  list<string>  $ids  IDs internos de mensajes
     * @return array<string, string>
     */
    public static function authors(string $workspaceId, array $ids): array
    {
        $public = array_map(fn (string $id): string => PrefixedId::encode(Message::ID_PREFIX, $id), array_values(array_unique($ids)));
        $found = [];
        foreach ($public === [] ? [] : DB::table('conversation_events')->where('workspace_id', $workspaceId)->where('kind', 'message')->whereIn('message_id', $public)->get(['actor', 'message_id']) as $e) {
            $found[(string) PrefixedId::decode(Message::ID_PREFIX, (string) $e->message_id)] = (string) $e->actor;
        }

        return $found;
    }
}
