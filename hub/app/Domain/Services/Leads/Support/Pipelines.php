<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Support;

use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadPipeline;
use App\Domain\Services\Verticals\VerticalCatalog;
use App\Domain\Strategies\Support\StrategyContext;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Queries\WorkspaceFeatures;
use Illuminate\Support\Facades\DB;

/**
 * Pipelines de leads: el principal se crea solo la primera vez, con el embudo de la vertical que eligió el espacio de
 * trabajo (`workspaces.vertical`, VerticalCatalog) o, sin vertical, el simple. Corre con el espacio de trabajo activo.
 */
final class Pipelines
{
    public static function default(string $workspaceId): LeadPipeline
    {
        $found = self::existing();
        if ($found !== null) {
            return $found;
        }

        $workspace = Workspace::query()->find($workspaceId);
        $vertical = $workspace !== null ? self::vertical($workspace) : null;
        $stages = VerticalCatalog::stages($vertical);

        return DB::transaction(fn () => LeadPipeline::query()->create([
            'workspace_id' => $workspaceId,
            'name' => $stages !== null ? (string) VerticalCatalog::pipelineName($vertical) : __('Ventas'),
            'stages' => $stages ?? array_map(fn (array $s) => ['key' => $s['key'], 'label' => __($s['label']), 'kind' => $s['kind']], LeadDefaults::STAGES),
            'is_default' => true,
        ]));
    }

    /** El principal, si ya hay uno: para leer sin crearle un embudo a un negocio que todavía no lo usa (0.92.0). */
    public static function existing(): ?LeadPipeline
    {
        return LeadPipeline::query()->where('is_default', true)->orderBy('created_at')->first()
            ?? LeadPipeline::query()->orderBy('created_at')->first();
    }

    /**
     * El embudo de un lead nuevo (0.78.0): el primero de los propios cuya regla de entrada lo pide (servicio u origen) o,
     * si ninguno, el principal.
     */
    public static function forNew(string $workspaceId, string $origin, ?string $service): LeadPipeline
    {
        $main = self::default($workspaceId);
        foreach (LeadPipeline::query()->whereKeyNot($main->id)->whereNotNull('intake')->orderBy('created_at')->orderBy('id')->get() as $pipeline) {
            if ($pipeline->takes($origin, $service)) {
                return $pipeline;
            }
        }

        return $main;
    }

    /**
     * La vertical del embudo de fábrica: la que eligió la persona o, en una tienda que no eligió (0.41.0), la de la tienda
     * («Posibles compradores»): la que lo dijo en el asistente o la que tiene una tienda en su web y nada de servicios. Sin datos,
     * el simple.
     */
    private static function vertical(Workspace $workspace): ?string
    {
        $saved = VerticalCatalog::saved($workspace);
        if ($saved !== null) {
            return $saved;
        }
        $declared = StrategyContext::for($workspace)->declaredBusinessType();
        if ($declared !== null) {
            return $declared === 'store' ? 'store' : null;
        }
        $caps = app(WorkspaceFeatures::class)->for($workspace)['capabilities'];

        return $caps['store'] === true && $caps['services'] !== true ? 'store' : null;
    }

    public static function for(Lead $lead): LeadPipeline
    {
        $pipeline = $lead->pipeline_id !== null ? LeadPipeline::query()->find($lead->pipeline_id) : null;

        return $pipeline ?? self::default($lead->workspace_id);
    }

    /** Primera etapa abierta del pipeline (donde entra un lead nuevo o reabierto). */
    public static function firstOpen(LeadPipeline $pipeline): string
    {
        foreach ($pipeline->stages as $stage) {
            if ($stage['kind'] === 'open') {
                return $stage['key'];
            }
        }

        return 'new';
    }

    /** Etapa del tipo pedido (won | lost), la primera que exista. */
    public static function firstOfKind(LeadPipeline $pipeline, string $kind): ?string
    {
        foreach ($pipeline->stages as $stage) {
            if ($stage['kind'] === $kind) {
                return $stage['key'];
            }
        }

        return null;
    }
}
