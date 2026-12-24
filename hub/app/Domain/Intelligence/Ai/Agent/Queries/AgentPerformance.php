<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Queries;

use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Intelligence\Ai\Agent\FollowUp\FollowUpResults;
use App\Domain\Intelligence\Ai\Agent\Models\AgentLesson;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProcedure;
use App\Domain\Intelligence\Ai\Agent\Models\AgentQuestion;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Support\ActionHealth;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConfig;
use App\Domain\Intelligence\Ai\Agent\Support\AgentFollowUp;
use App\Domain\Knowledge\Models\KnowledgeGap;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;

/**
 * El desempeño del agente con IA en el estudio (0.10.0, «Resumen»): cuántos chats atendió, cuántos resolvió sin pasar
 * a una persona, por qué pasó los demás, cuánto vendió (`sales`: los pedidos pagados en el periodo que cerró la IA
 * —carritos que armó o enlaces de sus mensajes—, la misma cifra del Inicio y de la bandeja, `MoneyGenerated::aiSales`,
 * 0.26.1), cuánto tardó, cuánto costó y qué
 * falta enseñarle (respuestas marcadas y preguntas sin responder). Solo turnos reales (sin «Pruébalo»). Desde la 0.12.0,
 * lo que aprendió (`learning`: lecciones activas, por aprobar y nuevas del periodo); desde la 0.13.0, las preguntas que le
 * hizo al dueño y esperan respuesta (`learning.questions`). Desde la 0.17.0, los procedimientos que más usó en el periodo
 * (`procedures`: chats, traspasos y ventas de cada uno, con `ProcedureStats`). Desde la 0.22.0, `reviews` suma lo del
 * revisor: cuántas respuestas esperaron aprobación y cómo terminaron, y la mediana de minutos hasta aprobarlas.
 *
 * Varios agentes (0.23.0): `agent` (clave o `main`) filtra lo que sale de los turnos y de los traspasos (chats, respuestas,
 * motivos, ventas, revisiones, el día a día); lo demás (lo que aprendió, las preguntas, los procedimientos) es del negocio.
 * `by_agent` reparte el periodo por agente (`AgentBreakdown`; vacío sin agentes además del principal).
 *
 * Desde la 0.32.0 (C5), `previous` trae el periodo anterior del mismo largo (chats, resueltos solos, traspasos y ventas)
 * para comparar cada cifra, con las mismas reglas (`conversations` y `MoneyGenerated::aiSales`).
 *
 * Desde la 0.73.0, `follow_up` dice si el seguimiento automático está prendido, lo que logró en el periodo y, apagado,
 * cuántos chats se quedaron sin respuesta del cliente (la invitación a prenderlo).
 *
 * Desde la 0.87.0, `team_questions` cuenta lo que le preguntó al equipo (`TeamQuestionResults`) y `actions_failing`, las acciones que
 * fallan porque el sistema del negocio no contesta bien (`ActionHealth`).
 */
final class AgentPerformance
{
    public function __construct(private readonly AgentBreakdown $breakdown, private readonly MoneyGenerated $money, private readonly FollowUpResults $followUps,
        private readonly TeamQuestionResults $teamQuestions) {}

    /**
     * Los chats que atendió la IA en el periodo (respondió, sugirió o pasó a una persona; sin «Pruébalo»), los que pasó
     * a una persona y los que resolvió sola (atendidos y nunca pasados). Lo usan el «Resumen» del estudio y el Inicio
     * (0.15.0: hoy, «Mientras no estabas» y el embudo del mes). Dentro del espacio de trabajo actual.
     *
     * Con `$agent` (0.23.0: clave o `main`), solo los turnos de ese agente y los traspasos a una persona que hizo él.
     *
     * @return array{attended: list<string>, handed: list<string>, alone: list<string>, replies: int}
     */
    public function conversations(CarbonImmutable $from, ?CarbonImmutable $to = null, ?string $agent = null, string|false|null $agentId = false): array
    {
        $live = function () use ($from, $to, $agentId) {
            $q = AgentBreakdown::filter(AgentTurn::query()->where('is_test', false)->where('created_at', '>=', $from->utc()), $agentId);

            return $to !== null ? $q->where('created_at', '<', $to->utc()) : $q;
        };
        $events = ConversationEvent::query()->where('kind', 'handoff')->where('actor', 'ai')->where('created_at', '>=', $from->utc());
        if ($to !== null) {
            $events->where('created_at', '<', $to->utc());
        }
        $attended = array_values(array_map('strval', $live()->whereNotNull('conversation_id')->whereIn('status', AgentBreakdown::ATTENDED)
            ->distinct()->pluck('conversation_id')->all()));
        $handedEvents = $agentId === false
            ? $events->pluck('conversation_id')->map(fn ($v) => (string) $v)->all()
            : $events->get(['conversation_id', 'data'])->filter(fn ($e) => (string) (((array) $e->data)['agent'] ?? 'main') === $agent)->map(fn ($e) => (string) $e->conversation_id)->values()->all();
        $handed = array_values(array_unique(array_merge($handedEvents,
            $live()->where('status', 'handoff')->whereNotNull('conversation_id')->distinct()->pluck('conversation_id')->map(fn ($v) => (string) $v)->all())));

        return [
            'attended' => $attended,
            'handed' => $handed,
            'alone' => array_values(array_diff($attended, $handed)),
            'replies' => $live()->where('status', 'replied')->count(),
        ];
    }

    /**
     * Las mismas cifras de `conversations` contadas en SQL, sin traer los IDs (el Inicio, el resumen diario, los informes
     * y el estudio solo muestran cuántos): `attended` y `handed` son chats distintos y `alone` los atendidos que nunca se
     * pasaron. Usa `conversations` solo cuando hacen falta los IDs (la hoja de detalle del Inicio).
     *
     * @return array{attended: int, handed: int, alone: int, replies: int}
     */
    public function counts(CarbonImmutable $from, ?CarbonImmutable $to = null, ?string $agent = null, string|false|null $agentId = false): array
    {
        $live = function () use ($from, $to, $agentId) {
            $q = AgentBreakdown::filter(AgentTurn::query()->where('is_test', false)->where('created_at', '>=', $from->utc()), $agentId);

            return $to !== null ? $q->where('created_at', '<', $to->utc()) : $q;
        };
        $attended = $live()->whereNotNull('conversation_id')->whereIn('status', AgentBreakdown::ATTENDED)->select('conversation_id')->distinct()->toBase();
        $events = ConversationEvent::query()->where('kind', 'handoff')->where('actor', 'ai')->where('created_at', '>=', $from->utc())
            ->when($to !== null, fn ($q) => $q->where('created_at', '<', $to?->utc()))
            // Con un agente, solo los traspasos que hizo él (`data.agent`; sin agente es el principal).
            ->when($agentId !== false, fn ($q) => $q->whereRaw("COALESCE(JSON_VALUE(data, '$.agent'), 'main') = ?", [$agent]))
            ->select('conversation_id')->toBase();
        // UNION quita los repetidos: cada chat pasado a una persona una vez.
        $handed = $events->union($live()->where('status', 'handoff')->whereNotNull('conversation_id')->select('conversation_id')->toBase());
        $row = DB::query()->fromSub($attended, 'a')->leftJoinSub($handed, 'h', 'h.conversation_id', '=', 'a.conversation_id')
            ->selectRaw('COUNT(DISTINCT a.conversation_id) AS attended, COUNT(DISTINCT CASE WHEN h.conversation_id IS NULL THEN a.conversation_id END) AS alone')
            ->first();

        return [
            'attended' => (int) ($row->attended ?? 0),
            'handed' => DB::query()->fromSub($handed, 'h')->count(),
            'alone' => (int) ($row->alone ?? 0),
            'replies' => $live()->where('status', 'replied')->count(),
        ];
    }

    /**
     * @param  string|null  $agent  varios agentes (0.23.0): la clave de un agente o `main`; null = todos
     * @return array<string, mixed>
     */
    public function handle(Workspace $workspace, int $days, ?string $agent = null): array
    {
        $from = now()->subDays($days)->startOfDay();
        $agentId = AgentBreakdown::resolve($agent, $workspace->id);
        $live = fn () => AgentBreakdown::filter(AgentTurn::query()->where('is_test', false)->where('created_at', '>=', $from), $agentId);
        $byStatus = $live()->selectRaw('status, count(*) as c')->groupBy('status')->pluck('c', 'status')->map(fn ($v) => (int) $v)->all();
        $chats = $this->counts(CarbonImmutable::instance($from), null, $agent, $agentId);
        $alone = $chats['alone'];
        $handed = ConversationEvent::query()->where('kind', 'handoff')->where('actor', 'ai')->where('created_at', '>=', $from)->get(['data']);
        $reasons = [];
        foreach ($handed as $e) {
            if ($agentId !== false && (string) ($e->data['agent'] ?? 'main') !== $agent) {
                continue;
            }
            $reason = (string) ($e->data['reason'] ?? 'other');
            $reasons[$reason] = ($reasons[$reason] ?? 0) + 1;
        }
        arsort($reasons);
        // Lo que vendió la IA (0.26.1, E10): la misma cifra del Inicio y de la bandeja, nunca otra cuenta con los carritos.
        $sales = $this->money->aiSales($workspace, CarbonImmutable::instance($from), CarbonImmutable::now()->addSecond(), $agent);
        $stats = $live()->toBase()->selectRaw('coalesce(sum(cost_usd), 0) as cost, avg(case when status = \'replied\' then latency_ms end) as latency, sum(flagged) as flagged')->first();
        $reviews = $live()->whereNotNull('review_status')->selectRaw('review_status, count(*) as c')->groupBy('review_status')->pluck('c', 'review_status')->map(fn ($v) => (int) $v)->all();
        // El revisor (0.22.0): las respuestas que esperaron la aprobación de una persona y cómo terminaron.
        $approvals = $live()->whereNotNull('approval_status')->selectRaw('approval_status, count(*) as c')->groupBy('approval_status')->pluck('c', 'approval_status')->map(fn ($v) => (int) $v)->all();
        $daily = $live()->toBase()->selectRaw("DATE(created_at) as d, sum(status = 'replied') as replied, sum(status = 'handoff') as handoffs")
            ->groupBy('d')->orderBy('d')->get()->map(fn ($r) => ['date' => (string) $r->d, 'replied' => (int) $r->replied, 'handoffs' => (int) $r->handoffs])->values()->all();
        $personal = ContactRelationship::nonBusinessIds();
        $previous = $this->previous($workspace, CarbonImmutable::instance($from), $days, $agent, $agentId);
        $followUps = ConversationEvent::query()->where('kind', 'follow_up')->where('created_at', '>=', $from)
            ->whereNotIn('conversation_id', Conversation::query()->whereIn('contact_id', $personal)->select('id'))->count();

        return [
            'days' => $days,
            'conversations' => $chats['attended'],
            'resolved_alone' => $alone,
            'resolved_rate' => $chats['attended'] > 0 ? round($alone / $chats['attended'], 4) : null,
            'handoffs' => $chats['handed'],
            'handoff_reasons' => array_map(fn (string $reason, int $count) => ['reason' => $reason, 'count' => $count], array_keys($reasons), array_values($reasons)),
            'replies' => $byStatus['replied'] ?? 0,
            'suggestions' => $byStatus['suggested'] ?? 0,
            'failed' => ($byStatus['failed'] ?? 0) + ($byStatus['blocked'] ?? 0),
            'follow_ups' => $followUps,
            'follow_up' => $this->followUp($workspace, CarbonImmutable::instance($from), $followUps > 0),
            'sales' => ['orders' => $sales['orders'], 'revenue' => $sales['revenue'], 'currency' => $workspace->currency],
            'avg_latency_ms' => $stats?->latency !== null ? (int) round((float) $stats->latency) : null,
            'cost_usd' => round((float) ($stats->cost ?? 0), 4),
            'flagged' => (int) ($stats->flagged ?? 0),
            'reviews' => ['ok' => $reviews['ok'] ?? 0, 'wrong' => $reviews['wrong'] ?? 0, 'needs_fix' => $reviews['needs_fix'] ?? 0,
                'requested' => array_sum($approvals), 'approved' => $approvals['approved'] ?? 0, 'edited' => $approvals['edited'] ?? 0,
                'discarded' => $approvals['discarded'] ?? 0, 'expired' => $approvals['expired'] ?? 0, 'median_minutes' => self::approvalMinutes($from)],
            'gaps_open' => KnowledgeGap::query()->where('status', 'open')->count(),
            'team_questions' => $this->teamQuestions->handle($workspace, CarbonImmutable::instance($from), $agentId),
            // Las acciones que fallan porque el sistema del negocio no contesta bien (0.87.0).
            'actions_failing' => ActionHealth::failing(),
            'learning' => [
                'active' => AgentLesson::query()->where('status', 'active')->count(),
                'pending' => AgentLesson::query()->where('status', 'pending')->count(),
                'learned' => AgentLesson::query()->where('created_at', '>=', $from)->whereIn('status', ['active', 'pending'])->count(),
                'questions' => AgentQuestion::query()->where('status', 'pending')->count(),
            ],
            'procedures' => self::procedures($workspace->id, $days),
            'daily' => $daily,
            'agent' => $agent,
            'by_agent' => $this->breakdown->rows($workspace, CarbonImmutable::instance($from)),
            'previous' => $previous,
        ];
    }

    /**
     * El periodo anterior del mismo largo (`[$from - $days días, $from)`), con las reglas del actual: los chats de
     * `conversations` y las ventas de `MoneyGenerated::aiSales`.
     *
     * @return array{conversations: int, resolved_alone: int, resolved_rate: float|null, handoffs: int, sales: array{orders: int, revenue: string}}
     */
    private function previous(Workspace $workspace, CarbonImmutable $from, int $days, ?string $agent, string|false|null $agentId): array
    {
        $prevFrom = $from->subDays($days);
        $chats = $this->counts($prevFrom, $from, $agent, $agentId);
        $sales = $this->money->aiSales($workspace, $prevFrom, $from, $agent);
        $attended = $chats['attended'];

        return [
            'conversations' => $attended,
            'resolved_alone' => $chats['alone'],
            'resolved_rate' => $attended > 0 ? round($chats['alone'] / $attended, 4) : null,
            'handoffs' => $chats['handed'],
            'sales' => ['orders' => $sales['orders'], 'revenue' => $sales['revenue']],
        ];
    }

    /** @return array{enabled: bool, waiting: int|null, results: array{sent: int, chats: int, replied: int, reply_rate: float|null, orders: int, revenue: string, currency: string}|null} */
    private function followUp(Workspace $workspace, CarbonImmutable $from, bool $sent): array
    {
        $config = AgentConfig::published($workspace->id);
        $enabled = AgentFollowUp::enabled($config);

        return [
            'enabled' => $enabled,
            'waiting' => $enabled || ! $config->settings->enabled ? null : FollowUpResults::waiting(),
            'results' => $sent ? $this->followUps->handle($workspace, $from, CarbonImmutable::now()) : null,
        ];
    }

    /** La mediana, en minutos, de lo que tardó una persona en aprobar una respuesta retenida por el revisor (0.22.0). */
    private static function approvalMinutes(DateTimeInterface $from): ?float
    {
        $seconds = AgentTurn::query()->where('is_test', false)->where('created_at', '>=', $from)->whereIn('approval_status', ['approved', 'edited'])
            ->whereNotNull('approved_at')->latest('id')->limit(2000)->toBase()->selectRaw('TIMESTAMPDIFF(SECOND, created_at, approved_at) as s')->pluck('s')
            ->map(fn ($v) => max(0, (int) $v))->sort()->values()->all();
        $n = count($seconds);
        if ($n === 0) {
            return null;
        }
        $median = $n % 2 === 1 ? $seconds[intdiv($n, 2)] : ($seconds[$n / 2 - 1] + $seconds[$n / 2]) / 2;

        return round($median / 60, 1);
    }

    /**
     * Los procedimientos que abrió en los chats del periodo, de más a menos usado (hasta 8), con su nombre de hoy.
     *
     * @return list<array{key: string, name: string, chats: int, handoffs: int, orders: int, revenue: string}>
     */
    private static function procedures(string $workspaceId, int $days): array
    {
        $stats = ProcedureStats::for($workspaceId, $days);
        if ($stats === []) {
            return [];
        }
        $names = AgentProcedure::query()->whereIn('key', array_map('strval', array_keys($stats)))->pluck('name', 'key')->all();
        $out = [];
        foreach ($stats as $key => $row) {
            $out[] = ['key' => (string) $key, 'name' => (string) ($names[$key] ?? $key)] + $row;
        }
        usort($out, fn (array $a, array $b) => $b['chats'] <=> $a['chats'] ?: strcmp($a['name'], $b['name']));

        return array_slice($out, 0, 8);
    }
}
