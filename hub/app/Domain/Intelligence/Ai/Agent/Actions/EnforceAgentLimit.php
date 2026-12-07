<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Actions;

use App\Domain\Intelligence\Ai\Agent\Models\AgentProfile;
use App\Domain\Intelligence\Ai\Agent\Support\AgentLimits;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;

/**
 * Con el tope de agentes bajado (0.23.0, docs/diseno/varios-agentes.md §3.1: cambio de plan o plan editado), pausa los
 * agentes activos de más, los más nuevos primero, y avisa a quien administra la bandeja (aviso `agent.limit`). Sus chats
 * los atiende el principal desde el siguiente mensaje (`AgentRouter` y `SalesAgent` no usan un agente en pausa). Nunca
 * borra ni reactiva nada: subir el tope deja a la persona reanudar los que quiera.
 */
final class EnforceAgentLimit
{
    public function __construct(private readonly RecordAuditLog $audit) {}

    /**
     * @return list<string> las claves que quedaron en pausa
     */
    public function handle(Workspace $workspace): array
    {
        return app(CurrentWorkspace::class)->run($workspace, function () use ($workspace): array {
            $max = AgentLimits::max($workspace);
            $active = AgentProfile::query()->where('workspace_id', $workspace->id)->where('pending_delete', false)->where('status', 'active')
                ->orderByDesc('created_at')->orderByDesc('id')->get();
            $extra = $active->count() - $max;
            if ($extra <= 0) {
                return [];
            }
            $paused = $active->take($extra);
            AgentProfile::query()->where('workspace_id', $workspace->id)->whereIn('id', $paused->pluck('id')->all())->update(['status' => 'paused', 'updated_at' => now()]);
            $keys = array_values(array_map('strval', $paused->pluck('key')->all()));
            $this->audit->handle('agent.profiles_paused_by_plan', null, ['agents' => $keys, 'max' => $max], $workspace->id);
            self::notify($workspace, array_values(array_map('strval', $paused->pluck('name')->all())), $max);

            return $keys;
        });
    }

    /**
     * Revisa los espacios de trabajo con agentes activos de esas cuentas (null = todas: se editó el plan por defecto o el
     * de la plataforma).
     *
     * @param  list<string>|null  $accountIds
     */
    public function forAccounts(?array $accountIds): void
    {
        if ($accountIds === []) {
            return;
        }
        $query = DB::table('ai_agents')->join('workspaces', 'workspaces.id', '=', 'ai_agents.workspace_id')
            ->where('ai_agents.status', 'active')->where('ai_agents.pending_delete', false);
        if ($accountIds !== null) {
            $query->whereIn('workspaces.account_id', $accountIds);
        }
        $ids = $query->distinct()->pluck('ai_agents.workspace_id')->map(fn ($v) => (string) $v)->all();
        foreach (Workspace::query()->whereIn('id', $ids)->get() as $workspace) {
            $this->handle($workspace);
        }
    }

    /** @param  list<string>  $names */
    private static function notify(Workspace $workspace, array $names, int $max): void
    {
        $admins = DB::table('workspace_user')->where('workspace_id', $workspace->id)->get(['user_id', 'role'])
            ->filter(fn ($r) => WorkspaceRole::tryFrom((string) $r->role)?->can('manageInbox') === true)
            ->pluck('user_id')->map(fn ($v) => (string) $v)->values()->all();
        if ($admins === []) {
            return;
        }
        $count = count($names);
        $replace = ['count' => $count, 'max' => $max, 'names' => implode(', ', $names)];
        DeliverTeamNotice::for($workspace, new TeamNotice(
            kind: 'agent.limit', group: 'conversations',
            title: trans_choice('agents.limit.notice_title', $count, $replace),
            body: (string) __($max > 0 ? 'agents.limit.notice_body' : 'agents.limit.notice_body_none', $replace),
            path: 'bandeja/agente?seccion=agentes',
            dedupe: 'agent-limit:'.$workspace->id.':'.now()->format('YmdHi'), userIds: array_values($admins),
        ));
    }
}
