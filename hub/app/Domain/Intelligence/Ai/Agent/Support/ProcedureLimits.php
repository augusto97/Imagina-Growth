<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Billing\Contracts\Entitlements;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProcedure;
use App\Domain\Workspaces\Models\Workspace;

/**
 * Topes de los procedimientos del agente (0.17.0): el plan manda si define `agent_procedures` (Entitlements); si no, los
 * de `igr-ai.procedures`. Los activos tienen su propio tope (van en el índice del system en cada respuesta).
 */
final class ProcedureLimits
{
    public function __construct(private readonly Entitlements $entitlements) {}

    public function max(Workspace $workspace): int
    {
        return $this->entitlements->limit($workspace, 'agent_procedures') ?? (int) config('igr-ai.procedures.max', 60);
    }

    public static function maxActive(): int
    {
        return (int) config('igr-ai.procedures.max_active', 30);
    }

    /** @return array{count: int, active: int, max: int, max_active: int} */
    public function usage(Workspace $workspace): array
    {
        $rows = AgentProcedure::query()->where('workspace_id', $workspace->id)
            ->selectRaw("COUNT(*) as n, COALESCE(SUM(CASE WHEN status = 'active' AND pending_delete = 0 THEN 1 ELSE 0 END), 0) as a")->first();

        return [
            'count' => (int) ($rows?->getAttribute('n') ?? 0), 'active' => (int) ($rows?->getAttribute('a') ?? 0),
            'max' => $this->max($workspace), 'max_active' => self::maxActive(),
        ];
    }

    public function canAdd(Workspace $workspace, int $count = 1): bool
    {
        return AgentProcedure::query()->where('workspace_id', $workspace->id)->count() + $count <= $this->max($workspace);
    }

    /** ¿Cabe uno activo más? (sin contar el mismo si ya estaba activo) */
    public static function canActivate(string $workspaceId, ?string $exceptId = null): bool
    {
        return AgentProcedure::query()->where('workspace_id', $workspaceId)->where('status', 'active')->where('pending_delete', false)
            ->when($exceptId !== null, fn ($q) => $q->where('id', '!=', $exceptId))->count() < self::maxActive();
    }
}
