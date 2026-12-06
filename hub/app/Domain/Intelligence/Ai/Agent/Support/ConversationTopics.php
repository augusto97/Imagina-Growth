<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Intelligence\Ai\Agent\Models\ConversationScore;
use App\Domain\Intelligence\Ai\Agent\Models\ConversationTopic;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Los temas de las conversaciones (0.18.0, inteligencia.md §6.15). La IA nombra el tema de cada chat al calificarlo y
 * ve los que ya existen para reutilizarlos; aquí se reconoce el mismo tema escrito parecido («Costos de envío» =
 * «costo del envío», por `ConversationTopic::slugOf`, o uno muy parecido) y, con el tope de temas lleno, el nuevo cae
 * en el más parecido. El dueño puede unir dos (`merge`): los chats del tema unido pasan al otro.
 */
final class ConversationTopics
{
    /** Parecido mínimo (0 a 100, `similar_text` sobre el slug) para tratar dos nombres como el mismo tema. */
    public const SIMILAR = 80;

    /**
     * Los temas vivos (no unidos a otro), los más recientes primero: lo que se le muestra a la IA para reutilizar.
     *
     * @return list<string>
     */
    public static function names(string $workspaceId, int $limit): array
    {
        return array_values(array_map('strval', ConversationTopic::query()->where('workspace_id', $workspaceId)->whereNull('merged_into_id')
            ->orderByDesc('last_seen_at')->limit($limit)->pluck('name')->all()));
    }

    /** El tema con ese nombre (o uno igual o muy parecido); si no hay, uno nuevo. Null si el nombre viene vacío. */
    public static function resolve(string $workspaceId, string $name): ?ConversationTopic
    {
        $clean = ConversationTopic::cleanName($name);
        $slug = ConversationTopic::slugOf($clean);
        if ($clean === '' || $slug === '') {
            return null;
        }
        $topics = ConversationTopic::query()->where('workspace_id', $workspaceId)->whereNull('merged_into_id')->get(['id', 'name', 'slug', 'last_seen_at']);
        $match = $topics->first(fn (ConversationTopic $t) => $t->slug === $slug);
        if ($match === null) {
            $best = null;
            $bestScore = 0.0;
            foreach ($topics as $t) {
                similar_text($t->slug, $slug, $pct);
                if ($pct > $bestScore) {
                    [$best, $bestScore] = [$t, $pct];
                }
            }
            $full = $topics->count() >= (int) config('igr-ai.quality.max_topics', 60);
            if ($best !== null && ($bestScore >= self::SIMILAR || $full)) {
                $match = $best;
            }
        }
        if ($match === null) {
            // Un nombre que antes se unió a otro tema: va al tema al que se unió.
            $merged = ConversationTopic::query()->where('workspace_id', $workspaceId)->where('slug', $slug)->whereNotNull('merged_into_id')->first();
            $match = $merged !== null ? self::live($merged) : null;
        }
        $match ??= ConversationTopic::query()->create(['workspace_id' => $workspaceId, 'name' => $clean, 'slug' => $slug]);
        $match->forceFill(['last_seen_at' => Carbon::now()])->save();

        return $match;
    }

    /** Une `$from` a `$into`: las calificaciones de `$from` pasan a `$into` y `$from` queda como alias. */
    public static function merge(ConversationTopic $from, ConversationTopic $into): void
    {
        if ($from->id === $into->id) {
            return;
        }
        DB::transaction(function () use ($from, $into): void {
            ConversationScore::query()->where('workspace_id', $from->workspace_id)->where('topic_id', $from->id)->update(['topic_id' => $into->id]);
            // Los que ya estaban unidos a `$from` también apuntan a `$into`.
            ConversationTopic::query()->where('workspace_id', $from->workspace_id)->where('merged_into_id', $from->id)->update(['merged_into_id' => $into->id]);
            $from->forceFill(['merged_into_id' => $into->id])->save();
            $into->forceFill(['last_seen_at' => max($into->last_seen_at ?? Carbon::now(), $from->last_seen_at ?? Carbon::now())])->save();
        });
    }

    /** El tema vivo al que apunta (el mismo si no se unió a otro). */
    public static function live(ConversationTopic $topic): ConversationTopic
    {
        $seen = 0;
        while ($topic->merged_into_id !== null && $seen++ < 5) {
            $next = ConversationTopic::query()->find($topic->merged_into_id);
            if ($next === null) {
                break;
            }
            $topic = $next;
        }

        return $topic;
    }
}
