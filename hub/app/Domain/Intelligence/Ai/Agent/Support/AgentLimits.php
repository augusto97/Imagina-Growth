<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Billing\Contracts\Entitlements;
use App\Domain\Billing\Models\Plan;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProfile;
use App\Domain\Workspaces\Models\Workspace;

/**
 * El tope de agentes además del principal (0.23.0, docs/diseno/varios-agentes.md §3.1): el límite `ai_agents` del plan
 * (`Entitlements`) y, como techo, `igr-ai.agents.max` (10). Cuentan los agentes **activos** (en pausa no atienden): con
 * el tope bajado, `EnforceAgentLimit` pausa los de más. Las filas en total (activos y en pausa) tampoco pasan del techo.
 */
final class AgentLimits
{
    /** El techo de la instalación. */
    public static function ceiling(): int
    {
        return max(0, (int) config('igr-ai.agents.max', 10));
    }

    /** Cuántos agentes activos permite el plan (sin límite en el plan: el techo). */
    public static function max(Workspace $workspace): int
    {
        $limit = app(Entitlements::class)->limit($workspace, 'ai_agents');

        return $limit === null ? self::ceiling() : max(0, min($limit, self::ceiling()));
    }

    /** Los agentes activos del borrador (los que cuentan para el tope). */
    public static function used(string $workspaceId): int
    {
        return AgentProfile::query()->where('workspace_id', $workspaceId)->where('pending_delete', false)->where('status', 'active')->count();
    }

    /** Todas las filas (activas y en pausa, sin las que se borran al publicar). */
    public static function rows(string $workspaceId): int
    {
        return AgentProfile::query()->where('workspace_id', $workspaceId)->where('pending_delete', false)->count();
    }

    /** ¿Se puede sumar (o reanudar) un agente activo? */
    public static function canActivate(Workspace $workspace): bool
    {
        return self::used($workspace->id) < self::max($workspace);
    }

    /**
     * El plan público más barato que da más agentes que el actual y cobra por lo mismo (pedidos o contactos, la misma
     * regla de `WorkspaceFeatures::upgradePlans`): a un negocio de servicios no se le ofrece un plan de tienda. Null si
     * no hay (el estudio dice «Ver los planes») o si ya tiene el techo.
     */
    public static function upgradePlan(Workspace $workspace): ?string
    {
        $current = self::max($workspace);
        if ($current >= self::ceiling()) {
            return null;
        }
        $planId = app(Entitlements::class)->planFor($workspace);
        $metric = $planId === null ? null : Plan::query()->whereKey($planId)->value('metric');
        foreach (Plan::query()->where('public', true)->whereNull('archived_at')->orderBy('price_usd')->get(['name', 'metric', 'limits']) as $plan) {
            if (is_string($metric) && $metric !== '' && (string) $plan->metric !== $metric) {
                continue;
            }
            $limits = (array) ($plan->limits ?? []);
            $agents = array_key_exists('ai_agents', $limits) ? (int) $limits['ai_agents'] : self::ceiling();
            if ($agents > $current) {
                return (string) $plan->name;
            }
        }

        return null;
    }

    /** @return array{max: int, used: int, upgrade_plan: string|null} lo que muestra el estudio */
    public static function summary(Workspace $workspace): array
    {
        return ['max' => self::max($workspace), 'used' => self::used($workspace->id), 'upgrade_plan' => self::upgradePlan($workspace)];
    }
}
