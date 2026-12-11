<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Insights\Detectors;

use App\Domain\Intelligence\Ai\Agent\Models\ConversationTopic;
use App\Domain\Intelligence\Insights\Detector;
use App\Domain\Intelligence\Insights\InsightCandidate;
use App\Domain\Intelligence\Insights\Money;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * #26 Temas que la IA siempre pasa a una persona (0.29.0, R7): por tema de los chats calificados de los últimos 30 días
 * en que participó la IA (`ai_conversation_scores`, la nota de cada chat de la 0.18.0), en cuántos la IA pasó el chat a
 * una persona por algo que se le puede enseñar (no cuando el cliente pidió una persona, estaba molesto, ya iba a comprar
 * o agendó).
 * Con 5 traspasos o más y 6 de cada 10 chats del tema, «Enséñale esto» lleva a lo que sabe la IA. Sin dinero: lo que
 * se mide es cuántos chats tuvo que tomar el equipo. Hasta 3 temas.
 */
final class AiHandoffTopicsDetector implements Detector
{
    /**
     * Traspasos por falta de conocimiento: la IA necesitaba algo que no sabe (`needs_person` de `AgentToolbox`) o no pudo
     * confirmar una cifra (`unverified_numbers`). No cuentan los demás: el cliente pidió una persona, estaba molesto, ya
     * compraba, agendó, un tema delicado o algo técnico.
     */
    private const TEACHABLE = ['needs_person', 'unverified_numbers'];

    private const MIN_HANDOFFS = 5;

    private const MIN_SHARE = 0.6;

    private const MAX_TOPICS = 3;

    public function key(): string
    {
        return 'ai_handoff_topics';
    }

    public function detect(Workspace $workspace, CarbonImmutable $now): array
    {
        $since = $now->subDays(30);
        $scores = DB::table('ai_conversation_scores')->where('workspace_id', $workspace->id)->where('latest', true)->where('ai_involved', true)
            ->whereNotNull('topic_id')->where('scored_at', '>=', $since->utc())->get(['conversation_id', 'topic_id']);
        if ($scores->count() < self::MIN_HANDOFFS) {
            return [];
        }
        $topicOf = [];
        foreach ($scores as $s) {
            $topicOf[(string) $s->conversation_id] = (string) $s->topic_id;
        }
        $handedOff = [];
        foreach (array_chunk(array_keys($topicOf), 500) as $chunk) {
            DB::table('conversation_events')->where('workspace_id', $workspace->id)->where('kind', 'handoff')->where('actor', 'ai')
                ->where('created_at', '>=', $since->utc())->whereIn('conversation_id', $chunk)->get(['conversation_id', 'data'])
                ->each(function ($e) use (&$handedOff): void {
                    $data = (array) json_decode((string) $e->data, true);
                    $reason = (string) ($data['reason'] ?? '');
                    if (in_array($reason, self::TEACHABLE, true)) {
                        $handedOff[(string) $e->conversation_id] = true;
                    }
                });
        }
        $byTopic = [];
        foreach ($topicOf as $conversation => $topic) {
            $byTopic[$topic] ??= ['chats' => 0, 'handoffs' => 0];
            $byTopic[$topic]['chats']++;
            if (isset($handedOff[$conversation])) {
                $byTopic[$topic]['handoffs']++;
            }
        }
        $byTopic = array_filter($byTopic, fn (array $t) => $t['handoffs'] >= self::MIN_HANDOFFS && $t['handoffs'] / $t['chats'] >= self::MIN_SHARE);
        if ($byTopic === []) {
            return [];
        }
        uasort($byTopic, fn (array $a, array $b) => $b['handoffs'] <=> $a['handoffs']);
        $byTopic = array_slice($byTopic, 0, self::MAX_TOPICS, true);
        $names = ConversationTopic::query()->whereIn('id', array_keys($byTopic))->pluck('name', 'id');

        $out = [];
        foreach ($byTopic as $topic => $t) {
            $name = (string) ($names[$topic] ?? '');
            if ($name === '') {
                continue;
            }
            $share = $t['handoffs'] / $t['chats'];
            $out[] = new InsightCandidate(
                fingerprint: 'topic:'.$topic,
                severity: $share >= 0.85 ? 'warning' : 'opportunity',
                title: __('La IA pasó a tu equipo :n de :total chats sobre «:topic»', ['n' => Money::number($t['handoffs']), 'total' => Money::number($t['chats']), 'topic' => $name]),
                facts: ['topic' => $name, 'topic_id' => PrefixedId::encode(ConversationTopic::ID_PREFIX, (string) $topic), 'handoffs' => $t['handoffs'], 'ai_chats' => $t['chats'],
                    'handoff_share' => round($share, 4), 'window_days' => 30],
                assumptions: [__('Cuenta los chats en que la IA pidió ayuda porque necesitaba algo que no sabe o no pudo confirmar una cifra; no los que el cliente pidió una persona, estaba molesto, ya iba a comprar o agendó.')],
                action: ['label' => __('Enséñale esto'), 'to' => 'bandeja/agente?seccion=conocimiento&parte=biblioteca', 'kind' => 'link'],
                periodStart: $since->toDateString(),
                periodEnd: $now->toDateString(),
                magnitude: (float) $t['handoffs'],
            );
        }

        return $out;
    }
}
