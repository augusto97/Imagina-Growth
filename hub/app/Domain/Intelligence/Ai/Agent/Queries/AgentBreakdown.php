<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Queries;

use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Cases\Models\SupportCase;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProfile;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Models\ConversationScore;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConfig;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Resultados por agente (0.23.0, docs/diseno/varios-agentes.md §3.6): lo que suman «Desempeño» (`AgentPerformance`) y la
 * calidad (`ConversationQuality`) en `by_agent`. Por agente (el principal primero, `main`): chats atendidos (con turnos
 * del agente en el periodo), resueltos sin persona (atendidos y nunca pasados a una persona), los que terminaron en un caso (0.94.0: ni
 * resueltos ni en contra), pasados al equipo, pasados a otro agente, recibidos de otro agente, la nota media y las ventas
 * (`MoneyGenerated::fromConversations`, **la** consulta del dinero). Una consulta agrupada por dato, nunca una por agente; sin agentes
 * además del principal, vacío.
 *
 * `resolve()` y `filter()` son el filtro `agent` (clave o `main`) de las dos pantallas sobre una consulta con `ai_agent_id`.
 */
final class AgentBreakdown
{
    /** Los estados de un turno que cuentan como chat atendido (`AgentPerformance::conversations` y los grupos según los chats). */
    public const ATTENDED = ['replied', 'handoff', 'suggested', 'awaiting_approval'];

    public function __construct(private readonly MoneyGenerated $money) {}

    /**
     * @return list<array{key: string, name: string, avatar: string|null, chats: int, resolved: int, cases: int, handoffs: int, transfers_out: int,
     *     transfers_in: int, avg_score: float|null, revenue: string, orders: int}>
     */
    public function rows(Workspace $workspace, CarbonImmutable $from): array
    {
        $agents = AgentProfile::query()->where('workspace_id', $workspace->id)->orderBy('position')->orderBy('created_at')->get();
        if ($agents->isEmpty()) {
            return [];
        }
        $keys = $agents->pluck('key', 'id')->map(fn ($v) => (string) $v)->all();
        $key = fn (mixed $id): ?string => $id === null || $id === '' ? AgentProfile::MAIN : ($keys[(string) $id] ?? null);
        $live = fn () => AgentTurn::query()->where('workspace_id', $workspace->id)->where('is_test', false)->where('created_at', '>=', $from->utc());

        $handed = array_flip(array_map('strval', array_merge(
            ConversationEvent::query()->where('workspace_id', $workspace->id)->where('kind', 'handoff')->where('actor', 'ai')->where('created_at', '>=', $from->utc())
                ->pluck('conversation_id')->all(),
            $live()->where('status', 'handoff')->whereNotNull('conversation_id')->distinct()->pluck('conversation_id')->all(),
        )));
        $cases = array_flip(SupportCase::query()->where('workspace_id', $workspace->id)->endedChat($from)->pluck('conversation_id')->all());
        $count = [];
        $add = function (?string $k, string $field, int $n = 1) use (&$count): void {
            if ($k !== null) {
                $count[$k][$field] = ($count[$k][$field] ?? 0) + $n;
            }
        };
        foreach ($live()->whereNotNull('conversation_id')->whereIn('status', self::ATTENDED)->toBase()->distinct()->get(['ai_agent_id', 'conversation_id']) as $r) {
            $k = $key($r->ai_agent_id);
            $add($k, 'chats');
            if (isset($cases[(string) $r->conversation_id])) {
                $add($k, 'cases');
            } elseif (! isset($handed[(string) $r->conversation_id])) {
                $add($k, 'resolved');
            }
        }
        foreach ($live()->where('status', 'handoff')->whereNotNull('conversation_id')->toBase()->selectRaw('ai_agent_id, COUNT(DISTINCT conversation_id) AS c')->groupBy('ai_agent_id')->get() as $r) {
            $add($key($r->ai_agent_id), 'handoffs', (int) $r->c);
        }
        foreach ($live()->where('status', 'transferred')->toBase()->selectRaw('ai_agent_id, COUNT(*) AS c')->groupBy('ai_agent_id')->get() as $r) {
            $add($key($r->ai_agent_id), 'transfers_out', (int) $r->c);
        }
        foreach (ConversationEvent::query()->where('workspace_id', $workspace->id)->where('kind', 'agent_transferred')->where('created_at', '>=', $from->utc())->get(['data']) as $e) {
            $to = (string) (((array) $e->data)['to'] ?? '');
            $add($to === AgentProfile::MAIN || in_array($to, $keys, true) ? $to : null, 'transfers_in');
        }
        $scores = [];
        foreach (ConversationScore::query()->counted()->where('workspace_id', $workspace->id)->where('scored_at', '>=', $from->utc())->toBase()
            ->selectRaw('ai_agent_id, AVG(score) AS a')->groupBy('ai_agent_id')->get() as $r) {
            if (($k = $key($r->ai_agent_id)) !== null) {
                $scores[$k] = round((float) $r->a, 2);
            }
        }
        $money = (array) ($this->money->fromConversations($workspace, $from, CarbonImmutable::now()->addSecond())['agents'] ?? []);

        $briefs = [AgentConfig::mainBrief(AgentSettings::current($workspace->id)), ...array_map(fn (AgentProfile $a) => $a->brief(), $agents->all())];

        return array_map(fn (array $b) => $b + [
            'chats' => $count[$b['key']]['chats'] ?? 0,
            'resolved' => $count[$b['key']]['resolved'] ?? 0,
            'cases' => $count[$b['key']]['cases'] ?? 0,
            'handoffs' => $count[$b['key']]['handoffs'] ?? 0,
            'transfers_out' => $count[$b['key']]['transfers_out'] ?? 0,
            'transfers_in' => $count[$b['key']]['transfers_in'] ?? 0,
            'avg_score' => $scores[$b['key']] ?? null,
            'revenue' => (string) ($money[$b['key']]['revenue'] ?? '0.00'),
            'orders' => (int) ($money[$b['key']]['orders'] ?? 0),
        ], $briefs);
    }

    /**
     * El filtro `agent` (clave o `main`) de las pantallas: false = sin filtro, null = el principal y, si no, el ID interno
     * del agente (una clave que no existe da un ID que no trae nada).
     */
    public static function resolve(?string $agent, string $workspaceId): string|false|null
    {
        if ($agent === null || $agent === '') {
            return false;
        }
        if ($agent === AgentProfile::MAIN) {
            return null;
        }

        return (string) (AgentProfile::query()->where('workspace_id', $workspaceId)->where('key', $agent)->value('id') ?? '-');
    }

    /**
     * Aplica lo de `resolve()` a una consulta con `ai_agent_id`.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function filter(Builder $query, string|false|null $agentId): Builder
    {
        return match (true) {
            $agentId === false => $query,
            $agentId === null => $query->whereNull('ai_agent_id'),
            default => $query->where('ai_agent_id', $agentId),
        };
    }
}
