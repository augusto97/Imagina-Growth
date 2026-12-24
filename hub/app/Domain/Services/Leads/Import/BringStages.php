<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Import;

use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadImport;
use App\Domain\Services\Leads\Models\LeadPipeline;
use App\Domain\Services\Leads\Support\StageRules;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;

/**
 * Crea los embudos y las etapas que se eligió crear, antes de traer la primera venta (0.92.0). Queda anotado cuáles creó, para quitarlos
 * si se deshace, y a dónde va cada etapa del archivo.
 */
final class BringStages
{
    /** Guarda los cambios en la importación, sin guardarla: va con la hora de llegada en la misma transacción. */
    public function handle(LeadImport $import, Workspace $workspace): void
    {
        $choices = Choices::from($import->choices);
        if ($import->created_stages !== null || $choices === null) {
            return;
        }
        Proposal::pipelines($workspace); // el de fábrica, si todavía no había ninguno
        $live = LeadPipeline::query()->orderByDesc('is_default')->orderBy('created_at')->orderBy('id')->lockForUpdate()->get();
        $plan = StagePlan::build($choices, $live);
        $ids = [];
        $created = ['pipelines' => [], 'stages' => []];
        foreach ($plan->targets as $key => $target) {
            if ($target['id'] === null) {
                $pipeline = LeadPipeline::query()->create(['workspace_id' => $workspace->id, 'name' => $target['name'], 'stages' => $target['stages'], 'is_default' => false]);
                $ids[$key] = $pipeline->id;
                $created['pipelines'][] = $pipeline->id;
            } elseif ($target['created'] !== []) {
                $pipeline = $live->firstOrFail('id', $target['id']);
                $pipeline->forceFill(['stages' => $target['stages'], 'stage_rules' => StageRules::keepFor($pipeline, $target['stages'])])->save();
                foreach ($target['created'] as $stage) {
                    $created['stages'][] = ['pipeline' => $pipeline->id, 'key' => $stage];
                }
            }
        }
        $import->forceFill(['created_stages' => $created, 'facts' => ['placed' => $plan->on($ids, LeadPipeline::query()->orderByDesc('is_default')->orderBy('created_at')->orderBy('id')->get())->place()] + (array) $import->facts]);
    }

    /**
     * Quita las etapas y los embudos que creó, si están vacíos. Los que ya tienen algo se quedan.
     *
     * @return array{removed: int, kept: list<string>} cuántos quitó y cómo se llaman los que dejó
     */
    public function undo(LeadImport $import): array
    {
        $created = $import->created_stages ?? [];

        return DB::transaction(function () use ($created): array {
            $removed = 0;
            $kept = [];
            $live = LeadPipeline::query()->lockForUpdate()->get()->keyBy('id');
            $used = fn (string $pipeline, ?string $stage = null): bool => Lead::query()->where('pipeline_id', $pipeline)->when($stage !== null, fn ($q) => $q->where('stage', $stage))->exists();
            foreach ($created['pipelines'] ?? [] as $id) {
                $pipeline = $live[$id] ?? null;
                if ($pipeline === null) {
                    continue;
                }
                if ($pipeline->is_default || $used($id)) {
                    $kept[] = $pipeline->name;

                    continue;
                }
                $pipeline->delete();
                $removed++;
            }
            foreach ($created['stages'] ?? [] as ['pipeline' => $id, 'key' => $key]) {
                $pipeline = $live[$id] ?? null;
                $stage = $pipeline?->stage($key);
                if ($pipeline === null || $stage === null) {
                    continue;
                }
                $left = array_values(array_filter($pipeline->stages, fn (array $s) => $s['key'] !== $key));
                // Con ventas o con instrucciones para la IA ya es del negocio; y un embudo no puede quedarse sin una etapa abierta.
                if ($used($id, $key) || StageRules::for($pipeline, $key) !== StageRules::blank() || array_filter($left, fn (array $s) => $s['kind'] === 'open') === []) {
                    $kept[] = $stage['label'];

                    continue;
                }
                $pipeline->forceFill(['stages' => $left, 'stage_rules' => StageRules::keepFor($pipeline, $left)])->save();
                $removed++;
            }

            return ['removed' => $removed, 'kept' => $kept];
        });
    }
}
