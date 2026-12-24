<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Queries;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Quality\ScoreSight;
use App\Domain\Inbox\Queries\InboxQuery;
use App\Domain\Intelligence\Ai\Agent\Models\ConversationScore;
use App\Domain\Intelligence\Ai\Agent\Models\ConversationTopic;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * La calidad de la atención (0.18.0, «Desempeño» del estudio y el correo del lunes; inteligencia.md §6.15), con las
 * calificaciones de `ScoreConversation`: la nota promedio con su tendencia, cuánto resolvió la IA sola, la distribución,
 * los peores chats (solo los que la persona puede abrir) y los temas con su cambio frente a la semana anterior. Todo en
 * consultas agrupadas, nunca una por fila.
 *
 * Varios agentes (0.23.0): `overview` acepta `agent` (clave o `main`: las notas del agente del último turno calificado,
 * `ai_agent_id`) y suma `by_agent` (`AgentBreakdown`, vacío sin agentes además del principal).
 *
 * «Esta nota no cuenta» (0.88.0): lo que juzgó la IA en ese chat (la nota, si se resolvió y cómo quedó el cliente) sale de todas las cifras;
 * las ventas y cuántos chats hubo de cada tema son hechos y se quedan.
 */
final class ConversationQuality
{
    public function __construct(private readonly InboxQuery $inbox, private readonly AgentBreakdown $breakdown) {}

    /**
     * @return array{days: int, scored: int, average: float|null, previous_average: float|null, previous_scored: int, ai_rate: float|null, team_rate: float|null,
     *     unresolved_rate: float|null, negative_rate: float|null, low: int, sales: int, revenue: string, distribution: array<int, int>,
     *     daily: list<array{date: string, average: float, chats: int}>, worst: list<array<string, mixed>>, agent: string|null, by_agent: list<array<string, mixed>>}
     */
    public function overview(string $workspaceId, int $days, string $userId, bool $seesAll, ?string $agent = null): array
    {
        $now = CarbonImmutable::now();
        $from = $now->subDays($days)->startOfDay();
        $prevFrom = $from->subDays($days);
        $agentId = AgentBreakdown::resolve($agent, $workspaceId);
        $base = fn (): Builder => AgentBreakdown::filter(ConversationScore::query()->where('workspace_id', $workspaceId), $agentId);
        $cur = self::totals($base()->where('scored_at', '>=', $from));
        $prev = self::totals($base()->where('scored_at', '>=', $prevFrom)->where('scored_at', '<', $from));
        $distribution = array_fill(1, 5, 0);
        foreach ($base()->counted()->where('scored_at', '>=', $from)->toBase()->selectRaw('score, COUNT(*) as c')->groupBy('score')->get() as $r) {
            $distribution[(int) $r->score] = (int) $r->c;
        }
        $daily = $base()->counted()->where('scored_at', '>=', $from)->toBase()->selectRaw('DATE(scored_at) as d, AVG(score) as a, COUNT(*) as c')->groupBy('d')->orderBy('d')->get()
            ->map(fn ($r) => ['date' => (string) $r->d, 'average' => round((float) $r->a, 2), 'chats' => (int) $r->c])->values()->all();
        $daily = array_values($daily);

        $visible = $this->inbox->visible(Conversation::query(), $userId, $seesAll)->select('id');
        $worst = ScoreSight::current()->apply($base())->counted()->where('latest', true)->where('scored_at', '>=', $from)->where('score', '<=', 3)->whereIn('conversation_id', $visible)
            ->orderBy('score')->orderByDesc('scored_at')->limit(8)->get();

        return [
            'days' => $days, 'scored' => $cur['n'], 'average' => $cur['average'], 'previous_average' => $prev['average'], 'previous_scored' => $prev['n'],
            'ai_rate' => $cur['ai_rate'], 'team_rate' => $cur['team_rate'], 'unresolved_rate' => $cur['unresolved_rate'], 'negative_rate' => $cur['negative_rate'],
            'low' => $cur['low'], 'sales' => $cur['sales'], 'revenue' => $cur['revenue'], 'distribution' => $distribution, 'daily' => $daily,
            'worst' => $this->present(array_values($worst->all())),
            'agent' => $agent,
            'by_agent' => ($workspace = Workspace::query()->find($workspaceId)) !== null ? $this->breakdown->rows($workspace, $from) : [],
        ];
    }

    /**
     * La nota promedio de los chats calificados en un periodo (0.29.0, R1: el bloque de ventas desde conversaciones de
     * Resultados), con la misma cuenta de «Desempeño». `to` excluido.
     *
     * @return array{scored: int, average: float|null}
     */
    public function average(string $workspaceId, CarbonInterface $from, CarbonInterface $to): array
    {
        $cur = self::totals(ConversationScore::query()->where('workspace_id', $workspaceId)->where('scored_at', '>=', $from)->where('scored_at', '<', $to));

        return ['scored' => $cur['n'], 'average' => $cur['average']];
    }

    /**
     * Los temas de los últimos 7 días frente a los 7 anteriores (o de la semana que empieza en `$weekStart`): chats, cuánto
     * resolvió la IA, la nota promedio, las ventas y el cambio. Los más conversados primero.
     *
     * @return list<array{id: string, name: string, chats: int, previous: int, change: int, ai_rate: float|null, average: float|null, sales: int, revenue: string}>
     */
    public function topics(string $workspaceId, ?CarbonInterface $weekStart = null, int $limit = 20): array
    {
        [$start, $end] = self::week($weekStart);
        $prev = $start->subDays(7);
        $rows = ConversationScore::query()->where('workspace_id', $workspaceId)->whereNotNull('topic_id')->where('scored_at', '>=', $prev)->where('scored_at', '<', $end)
            ->toBase()->selectRaw("topic_id, CASE WHEN scored_at >= ? THEN 1 ELSE 0 END as cur, COUNT(*) as n, SUM(excluded_at IS NULL) as counted,
                AVG(CASE WHEN excluded_at IS NULL THEN score END) as a, SUM(excluded_at IS NULL AND resolution = 'ai') as ai,
                SUM(outcome = 'sale') as sales, COALESCE(SUM(CASE WHEN outcome = 'sale' THEN outcome_value_ws END), 0) as revenue", [$start])
            ->groupBy('topic_id', 'cur')->get();
        $by = [];
        foreach ($rows as $r) {
            $by[(string) $r->topic_id][(int) $r->cur === 1 ? 'cur' : 'prev'] = $r;
        }
        $names = ConversationTopic::query()->whereIn('id', array_keys($by))->pluck('name', 'id')->all();
        $out = [];
        foreach ($by as $id => $pair) {
            $c = $pair['cur'] ?? null;
            $p = $pair['prev'] ?? null;
            $n = (int) ($c->n ?? 0);
            $before = (int) ($p->n ?? 0);
            if ($n === 0 && $before === 0) {
                continue;
            }
            $judged = (int) ($c->counted ?? 0);
            $out[] = [
                'id' => ConversationTopic::ID_PREFIX.'_'.$id, 'name' => (string) ($names[$id] ?? ''), 'chats' => $n, 'previous' => $before, 'change' => $n - $before,
                'ai_rate' => $c !== null && $judged > 0 ? round((int) $c->ai / $judged, 4) : null, 'average' => $c !== null && $judged > 0 ? round((float) $c->a, 2) : null,
                'sales' => (int) ($c->sales ?? 0), 'revenue' => number_format((float) ($c->revenue ?? 0), 2, '.', ''),
            ];
        }
        usort($out, fn (array $a, array $b) => [$b['chats'], $b['previous']] <=> [$a['chats'], $a['previous']]);

        return array_slice($out, 0, $limit);
    }

    /**
     * Los hechos de una semana para «Qué cambió esta semana» (en el estudio y en el correo del lunes): totales de la semana
     * y de la anterior, y los temas que más subieron, los nuevos y los de peor nota. Solo cifras y nombres de temas.
     *
     * @return array<string, mixed>
     */
    public function weekFacts(string $workspaceId, ?CarbonInterface $weekStart = null): array
    {
        [$start, $end] = self::week($weekStart);
        $base = fn (): Builder => ConversationScore::query()->where('workspace_id', $workspaceId);
        $cur = self::totals($base()->where('scored_at', '>=', $start)->where('scored_at', '<', $end));
        $prev = self::totals($base()->where('scored_at', '>=', $start->subDays(7))->where('scored_at', '<', $start));
        $topics = $this->topics($workspaceId, $weekStart, 40);
        $rising = array_values(array_filter($topics, fn (array $t) => $t['change'] > 0 && $t['chats'] >= 2));
        usort($rising, fn (array $a, array $b) => $b['change'] <=> $a['change']);
        $worst = array_values(array_filter($topics, fn (array $t) => $t['chats'] >= 2 && $t['average'] !== null && $t['average'] < 3.5));
        usort($worst, fn (array $a, array $b) => $a['average'] <=> $b['average']);

        return [
            'from' => $start->toDateString(), 'to' => $start->addDays(6)->toDateString(),
            'week' => $cur, 'previous' => $prev,
            'top' => array_slice($topics, 0, 5),
            'rising' => array_slice($rising, 0, 3),
            'new' => array_slice(array_values(array_filter($topics, fn (array $t) => $t['previous'] === 0 && $t['chats'] >= 2)), 0, 3),
            'worst' => array_slice($worst, 0, 3),
        ];
    }

    /**
     * La semana pedida (lunes a domingo, sin incluir el lunes siguiente) o los últimos 7 días hasta ahora (incluido).
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private static function week(?CarbonInterface $weekStart): array
    {
        if ($weekStart !== null) {
            $start = CarbonImmutable::parse($weekStart);

            return [$start, $start->addDays(7)];
        }
        $now = CarbonImmutable::now();

        return [$now->subDays(7), $now->addSecond()];
    }

    /**
     * @param  Builder<ConversationScore>  $query
     * @return array{n: int, average: float|null, ai_rate: float|null, team_rate: float|null, unresolved_rate: float|null, negative_rate: float|null, low: int, sales: int, revenue: string}
     */
    private static function totals(Builder $query): array
    {
        $r = $query->toBase()->selectRaw("SUM(excluded_at IS NULL) as n, AVG(CASE WHEN excluded_at IS NULL THEN score END) as a, SUM(excluded_at IS NULL AND resolution = 'ai') as ai,
            SUM(excluded_at IS NULL AND resolution = 'team') as team, SUM(excluded_at IS NULL AND resolution = 'unresolved') as unresolved,
            SUM(excluded_at IS NULL AND sentiment = 'negative') as negative, SUM(excluded_at IS NULL AND score <= ?) as low, SUM(outcome = 'sale') as sales,
            COALESCE(SUM(CASE WHEN outcome = 'sale' THEN outcome_value_ws END), 0) as revenue", [ConversationScore::LOW])->first();
        $n = (int) ($r->n ?? 0);
        $rate = fn (mixed $v): ?float => $n > 0 ? round((int) $v / $n, 4) : null;

        return [
            'n' => $n, 'average' => $n > 0 ? round((float) ($r->a ?? 0), 2) : null, 'ai_rate' => $rate($r->ai ?? 0), 'team_rate' => $rate($r->team ?? 0),
            'unresolved_rate' => $rate($r->unresolved ?? 0), 'negative_rate' => $rate($r->negative ?? 0), 'low' => (int) ($r->low ?? 0),
            'sales' => (int) ($r->sales ?? 0), 'revenue' => number_format((float) ($r->revenue ?? 0), 2, '.', ''),
        ];
    }

    /**
     * Calificaciones listas para la pantalla, con el chat, el nombre del contacto y el tema (en lote).
     *
     * @param  list<ConversationScore>  $scores
     * @return list<array<string, mixed>>
     */
    public function present(array $scores): array
    {
        if ($scores === []) {
            return [];
        }
        $conversations = Conversation::query()->whereIn('id', array_map(fn (ConversationScore $s) => $s->conversation_id, $scores))->get(['id', 'contact_id', 'channel_account_id'])->keyBy('id');
        $contacts = Contact::query()->whereIn('id', $conversations->pluck('contact_id')->filter()->all())->get()->keyBy('id');
        $topics = ConversationTopic::query()->whereIn('id', array_values(array_filter(array_map(fn (ConversationScore $s) => $s->topic_id, $scores))))->pluck('name', 'id')->all();

        return array_map(function (ConversationScore $s) use ($conversations, $contacts, $topics): array {
            $c = $conversations->get($s->conversation_id);
            $contact = $c !== null ? $contacts->get($c->contact_id) : null;

            return self::row($s, $topics[$s->topic_id ?? ''] ?? null) + [
                'conversation' => $c !== null ? ['id' => $c->publicId(), 'contact' => $contact !== null ? InboxQuery::name($contact) : null] : null,
            ];
        }, $scores);
    }

    /** @return array<string, mixed> una calificación sin el chat (la bandeja la pone en su encabezado) */
    public static function row(ConversationScore $s, ?string $topicName): array
    {
        return [
            'id' => $s->publicId(), 'score' => $s->score, 'reason' => $s->reason, 'resolution' => $s->resolution, 'sentiment' => $s->sentiment,
            'topic' => $s->topic_id !== null && $topicName !== null ? ['id' => ConversationTopic::ID_PREFIX.'_'.$s->topic_id, 'name' => $topicName] : null,
            'outcome' => $s->outcome, 'outcome_value' => $s->outcome_value_ws, 'ai_involved' => $s->ai_involved, 'low' => $s->isLow(),
            'flagged_message_id' => $s->flagged_message_id !== null ? PrefixedId::encode(Message::ID_PREFIX, $s->flagged_message_id) : null,
            'review_status' => $s->review_status, 'scored_at' => $s->scored_at->toIso8601String(),
        ];
    }
}
