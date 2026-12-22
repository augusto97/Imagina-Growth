<?php

declare(strict_types=1);

namespace App\Domain\Agency\Queries;

use App\Domain\Billing\Contracts\Entitlements;
use App\Domain\Home\Queries\HomeConversations;
use App\Domain\Intelligence\Ai\Support\AiAvailability;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Queries\SetupStatus;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\RedisKey;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Cómo van las conversaciones de cada cliente en el panel de la agencia (0.31.0, A4). Sin reglas propias: cada dato sale
 * de donde ya se decide.
 *
 * - `whatsapp`: las cuentas de WhatsApp de todos los clientes en una consulta (`active`, `problem` —atiende, pero otra
 *   cuenta está caída o la calidad de Meta está en rojo—, `down` —ninguna activa— o `none`).
 * - `agent`: los ajustes de todos en una consulta y, si está prendido, `AiAvailability::reason` (`on`, `off`, `no_ai`
 *   con `ai_reason`, o `not_in_plan` si el plan no trae el agente).
 * - `waiting`: los chats que esperan a una persona con **la** regla de la bandeja (`HomeConversations::waitingQuery` sobre
 *   `Inbox\Support\WaitingChats`), cuántos y desde cuándo el más viejo, en una consulta por cliente.
 * - `setup`: el asistente de bienvenida de `SetupStatus::wizard`.
 * - `sales`: las ventas desde conversaciones del mes (`MoneyGenerated::fromConversations`), con la caché del Inicio.
 *
 * Lo que cuesta (los módulos del plan, la IA y el asistente) va en una caché corta por cliente (`CACHE_SECONDS`); los
 * chats que esperan se leen al momento.
 *
 * @phpstan-type Whatsapp array{state: string, accounts: int, active: int}
 * @phpstan-type Waiting array{count: int, oldest_since: string|null, minutes: int|null}
 * @phpstan-type Conversations array{whatsapp: Whatsapp, agent: array{state: string, mode: string, ai_reason: string|null},
 *     waiting: Waiting, setup: array{finished: bool, completed: int, total: int}|null, sales: array{currency: string, total: string, orders: int}}
 */
final class ClientConversations
{
    public const CACHE_SECONDS = 120;

    /** Estados de una cuenta que no atiende (como `StrategyContext::channels`). */
    private const DOWN = ['error', 'disconnected', 'paused'];

    public function __construct(
        private readonly MoneyGenerated $money,
        private readonly AiAvailability $availability,
        private readonly SetupStatus $setup,
        private readonly Entitlements $entitlements,
        private readonly CurrentWorkspace $current,
    ) {}

    /**
     * @param  array<int, Workspace>  $workspaces
     * @return array<string, Conversations> por ID interno del espacio de trabajo
     */
    public function forWorkspaces(array $workspaces): array
    {
        if ($workspaces === []) {
            return [];
        }
        $ids = array_values(array_map(fn (Workspace $w) => $w->id, $workspaces));
        $whatsapp = $this->whatsapp($ids);
        $agents = DB::table('ai_agent_settings')->whereIn('workspace_id', $ids)->get(['workspace_id', 'enabled', 'default_mode'])->keyBy('workspace_id');
        $out = [];
        foreach ($workspaces as $ws) {
            $agent = $agents->get($ws->id);
            $on = $agent !== null && (bool) $agent->enabled && in_array($agent->default_mode, ['assist', 'auto'], true);
            $out[$ws->id] = $this->current->run($ws, fn (): array => $this->one($ws, $whatsapp[$ws->id] ?? ['state' => 'none', 'accounts' => 0, 'active' => 0],
                $on, $on ? (string) $agent->default_mode : 'off'));
        }

        return $out;
    }

    /**
     * @param  Whatsapp  $whatsapp
     * @return Conversations
     */
    private function one(Workspace $ws, array $whatsapp, bool $agentOn, string $mode): array
    {
        $slow = Cache::remember(RedisKey::for($ws->id, 'agency:conversations'), self::CACHE_SECONDS, fn (): array => [
            'inbox' => $this->entitlements->allows($ws, 'inbox'),
            'agent' => $this->entitlements->allows($ws, 'inbox') && $this->entitlements->allows($ws, 'ai_agent'),
            'ai_reason' => $this->availability->reason($ws->id),
            'setup' => $this->setup->wizard($ws),
        ]);
        $aiReason = $agentOn ? $slow['ai_reason'] : null;
        $agentState = match (true) {
            $agentOn && $aiReason !== null => 'no_ai',
            $agentOn => 'on',
            ! $slow['agent'] => 'not_in_plan',
            default => 'off',
        };
        if (! $slow['inbox'] && $whatsapp['state'] === 'none') {
            $whatsapp['state'] = 'not_in_plan';
        }
        $sales = HomeConversations::monthSales($ws, $this->money);

        return [
            'whatsapp' => $whatsapp,
            'agent' => ['state' => $agentState, 'mode' => $mode, 'ai_reason' => $aiReason],
            'waiting' => $this->waiting($ws, $agentOn && $aiReason === null),
            'setup' => $slow['setup'] !== null ? ['finished' => (bool) $slow['setup']['finished'], 'completed' => (int) $slow['setup']['completed'], 'total' => (int) $slow['setup']['total']] : null,
            'sales' => ['currency' => (string) $sales['currency'], 'total' => (string) $sales['total'], 'orders' => (int) $sales['orders']],
        ];
    }

    /** @return Waiting */
    private function waiting(Workspace $ws, bool $aiAnswers): array
    {
        $row = HomeConversations::waitingQuery($ws->id, $aiAnswers)
            ->selectRaw('COUNT(*) AS total, MIN(COALESCE(conversations.awaiting_since, conversations.last_inbound_at)) AS oldest')->first();
        $count = (int) ($row->total ?? 0);
        $oldest = $count > 0 && $row?->oldest !== null ? CarbonImmutable::parse((string) $row->oldest) : null;

        return [
            'count' => $count,
            'oldest_since' => $oldest?->toIso8601String(),
            'minutes' => $oldest !== null ? (int) $oldest->diffInMinutes(now(), true) : null,
        ];
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, Whatsapp>
     */
    private function whatsapp(array $ids): array
    {
        $out = [];
        // Sin los números que quitó una persona en Conexiones (0.71.1): no son una falla.
        $rows = DB::table('channel_accounts')->whereIn('workspace_id', $ids)->where('channel', 'whatsapp')
            ->where(fn ($q) => $q->where('status', '!=', 'disconnected')->orWhereNull('removed_at'))->get(['workspace_id', 'status', 'quality_rating']);
        foreach ($rows->groupBy('workspace_id') as $workspaceId => $accounts) {
            $active = $accounts->whereIn('status', ChannelAccount::CONNECTED); // uno que Meta reconecta vuelve solo (0.75.0)
            $down = $accounts->whereIn('status', self::DOWN)->count();
            $red = $active->filter(fn ($a) => strtoupper((string) $a->quality_rating) === 'RED')->count();
            $out[(string) $workspaceId] = [
                'state' => match (true) {
                    $active->isEmpty() && $down > 0 => 'down',
                    $active->isEmpty() => 'none',
                    $down > 0 || $red > 0 => 'problem',
                    default => 'active',
                },
                'accounts' => $accounts->count(),
                'active' => $active->count(),
            ];
        }

        return $out;
    }
}
