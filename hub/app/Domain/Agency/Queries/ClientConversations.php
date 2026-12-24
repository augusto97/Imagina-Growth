<?php

declare(strict_types=1);

namespace App\Domain\Agency\Queries;

use App\Domain\Agency\Support\ClientFigures;
use App\Domain\Home\Queries\HomeConversations;
use App\Domain\Inbox\Support\WaitingChats;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Cómo van las conversaciones de cada cliente en el panel de la agencia (0.31.0, A4). Sin reglas propias: cada dato sale
 * de donde ya se decide.
 *
 * - `whatsapp`: las cuentas de WhatsApp de todos los clientes en una consulta (`active`, `problem` —atiende, pero otra
 *   cuenta está caída, una no puede enviar (0.87.0) o la calidad de Meta está en rojo—, `down` —ninguna activa— o `none`).
 * - `agent`: los ajustes de todos en una consulta y, si está prendido, `AiAvailability::reason` (`on`, `off`, `no_ai`
 *   con `ai_reason`, o `not_in_plan` si el plan no trae el agente).
 * - `waiting`: los chats que esperan a una persona con **la** regla de la bandeja (`HomeConversations::waitingQuery` sobre
 *   `Inbox\Support\WaitingChats`), cuántos y desde cuándo el más viejo. Una consulta dice quién podría tener alguno; solo a
 *   esos se les pregunta uno por uno.
 * - `setup`: el asistente de bienvenida de `SetupStatus::wizard`.
 * - `sales`: las ventas desde conversaciones del mes (`MoneyGenerated::fromConversations`), con la caché del Inicio.
 *
 * Lo que cuesta (los módulos del plan, la IA, el asistente y las ventas) viene ya calculado de `ClientFigures` (0.84.0); lo
 * que cambia de un momento a otro (WhatsApp, el agente y los chats que esperan) se lee aquí.
 *
 * @phpstan-import-type Figures from ClientFigures
 *
 * @phpstan-type Whatsapp array{state: string, accounts: int, active: int}
 * @phpstan-type Waiting array{count: int, oldest_since: string|null, minutes: int|null}
 * @phpstan-type Conversations array{whatsapp: Whatsapp, agent: array{state: string, mode: string, ai_reason: string|null},
 *     waiting: Waiting, setup: array{finished: bool, completed: int, total: int}|null, sales: array{currency: string, total: string, orders: int}|null}
 */
final class ClientConversations
{
    /** Estados de una cuenta que no atiende (como `StrategyContext::channels`). */
    private const DOWN = ['error', 'disconnected', 'paused'];

    public function __construct(private readonly CurrentWorkspace $current) {}

    /**
     * @param  array<int, Workspace>  $workspaces
     * @param  array<string, Figures|null>  $figures  lo de `ClientFigures`; null: todavía no se calcula
     * @return array<string, Conversations> por ID interno del espacio de trabajo
     */
    public function forWorkspaces(array $workspaces, array $figures): array
    {
        if ($workspaces === []) {
            return [];
        }
        $ids = array_values(array_map(fn (Workspace $w) => $w->id, $workspaces));
        $whatsapp = $this->whatsapp($ids);
        $agents = DB::table('ai_agent_settings')->whereIn('workspace_id', $ids)->get(['workspace_id', 'enabled', 'default_mode'])->keyBy('workspace_id');
        // Quién podría tener a alguien esperando (0.84.0): los demás no preguntan uno por uno.
        $maybe = array_flip(WaitingChats::unattended(DB::table('conversations')->whereIn('workspace_id', $ids)->where('status', 'open'), now(), WaitingChats::asking($ids))
            ->distinct()->pluck('workspace_id')->all());
        $out = [];
        foreach ($workspaces as $ws) {
            $agent = $agents->get($ws->id);
            $on = $agent !== null && (bool) $agent->enabled && in_array($agent->default_mode, ['assist', 'auto'], true);
            $out[$ws->id] = $this->one($ws, $whatsapp[$ws->id] ?? ['state' => 'none', 'accounts' => 0, 'active' => 0],
                $on, $on ? (string) $agent->default_mode : 'off', $figures[$ws->id] ?? null, isset($maybe[$ws->id]));
        }

        return $out;
    }

    /**
     * @param  Whatsapp  $whatsapp
     * @param  Figures|null  $figures
     * @return Conversations
     */
    private function one(Workspace $ws, array $whatsapp, bool $agentOn, string $mode, ?array $figures, bool $maybeWaiting): array
    {
        $aiReason = $agentOn ? ($figures['ai_reason'] ?? null) : null;
        $agentState = match (true) {
            $agentOn && $aiReason !== null => 'no_ai',
            $agentOn => 'on',
            // Sin saber qué trae su plan no se le reclama lo que quizás no tiene.
            ! ($figures['agent'] ?? false) => 'not_in_plan',
            default => 'off',
        };
        if (! ($figures['inbox'] ?? false) && $whatsapp['state'] === 'none') {
            $whatsapp['state'] = 'not_in_plan';
        }

        return [
            'whatsapp' => $whatsapp,
            'agent' => ['state' => $agentState, 'mode' => $mode, 'ai_reason' => $aiReason],
            'waiting' => $maybeWaiting ? $this->current->run($ws, fn (): array => $this->waiting($ws, $agentOn && $aiReason === null)) : ['count' => 0, 'oldest_since' => null, 'minutes' => null],
            'setup' => $figures['setup'] ?? null,
            'sales' => $figures['sales'] ?? null,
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
            ->where(fn ($q) => $q->where('status', '!=', 'disconnected')->orWhereNull('removed_at'))->get(['workspace_id', 'status', 'quality_rating', 'problem']);
        foreach ($rows->groupBy('workspace_id') as $workspaceId => $accounts) {
            $active = $accounts->whereIn('status', ChannelAccount::CONNECTED); // uno que Meta reconecta vuelve solo (0.75.0)
            $down = $accounts->whereIn('status', self::DOWN)->count();
            // La calidad de Meta en rojo, o un número que sigue conectado y no puede enviar (0.87.0, `ChannelHealth`).
            $weak = $active->filter(fn ($a) => $a->problem !== null || strtoupper((string) $a->quality_rating) === 'RED')->count();
            $out[(string) $workspaceId] = [
                'state' => match (true) {
                    $active->isEmpty() && $down > 0 => 'down',
                    $active->isEmpty() => 'none',
                    $down > 0 || $weak > 0 => 'problem',
                    default => 'active',
                },
                'accounts' => $accounts->count(),
                'active' => $active->count(),
            ];
        }

        return $out;
    }
}
