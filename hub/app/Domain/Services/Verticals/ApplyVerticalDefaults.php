<?php

declare(strict_types=1);

namespace App\Domain\Services\Verticals;

use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadPipeline;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Deja los valores por defecto del vertical elegido (modulos.md M18 «Verticales»). Idempotente: se puede llamar
 * cada vez que se elige o se vuelve a elegir el vertical.
 *
 * - **Embudo de leads:** si el espacio de trabajo no tiene pipeline, crea el del vertical como principal. Si ya tiene
 *   uno principal de fábrica (el simple o el de otro vertical, sin cambios del usuario), lo cambia por el del
 *   vertical, salvo que haya leads en etapas que el nuevo no tiene (`kept_in_use`). Un pipeline que el usuario
 *   personalizó no se toca (`kept_custom`).
 * - **Industria de las plantillas:** si está vacía, la del vertical (la copia de la biblioteca sale en su idioma).
 * - Deja la marca `settings.vertical_defaults` ({vertical, pipeline, industry, applied_at}) y la auditoría.
 *
 * No guarda `vertical` ni `business_type` (los guarda el asistente) ni activa estrategias.
 */
final class ApplyVerticalDefaults
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly RecordAuditLog $audit) {}

    /** @return array{vertical: string, pipeline: string, pipeline_id: string|null, industry: string} */
    public function handle(Workspace $workspace, string $vertical): array
    {
        if (! VerticalCatalog::exists($vertical)) {
            throw new InvalidArgumentException(__('Ese tipo de negocio no existe.'));
        }

        return $this->current->run($workspace, function () use ($workspace, $vertical): array {
            return DB::transaction(function () use ($workspace, $vertical): array {
                [$pipeline, $pipelineId] = $this->pipeline($workspace, $vertical);
                $industry = $this->industry($workspace, $vertical);
                $result = ['vertical' => $vertical, 'pipeline' => $pipeline, 'pipeline_id' => $pipelineId, 'industry' => $industry];

                $settings = (array) ($workspace->settings ?? []);
                $previous = (array) ($settings['vertical_defaults'] ?? []);
                $settings['vertical_defaults'] = ['vertical' => $vertical, 'pipeline' => $pipeline, 'industry' => $industry, 'applied_at' => now()->toIso8601String()];
                $workspace->forceFill(['settings' => $settings])->save();
                if (($previous['vertical'] ?? null) !== $vertical || in_array($pipeline, ['created', 'updated'], true) || $industry === 'set') {
                    $this->audit->handle('workspace.vertical_defaults_applied', $workspace, ['vertical' => $vertical, 'pipeline' => $pipeline, 'industry' => $industry], $workspace->id);
                }

                return $result;
            });
        });
    }

    /** @return array{0: string, 1: string|null} resultado y ID público del pipeline */
    private function pipeline(Workspace $workspace, string $vertical): array
    {
        $stages = VerticalCatalog::stages($vertical);
        if ($stages === null) {
            return ['not_applicable', null];
        }
        // El de su oficio (0.89.0) mejora el de su tipo de negocio: volver a guardar el tipo no lo devuelve.
        $current = self::main();
        if ($current !== null) {
            foreach (VerticalCatalog::kitPipelines($vertical) as $kit) {
                if (self::sameStages($current->stages, $kit['stages'])) {
                    return ['unchanged', $current->publicId()];
                }
            }
        }

        return $this->setPipeline($workspace, (string) VerticalCatalog::pipelineName($vertical), $stages);
    }

    /**
     * Deja esas etapas en el embudo principal, si se puede (`outcome`). También las de un oficio (0.89.0, `Onboarding\Kits`).
     *
     * @param  list<array{key: string, label: string, kind: string}>  $stages
     * @return array{0: string, 1: string|null} resultado y ID público del pipeline
     */
    public function setPipeline(Workspace $workspace, string $name, array $stages): array
    {
        $default = self::main(lock: true);
        $outcome = self::outcome($default, $stages);
        if ($outcome === 'created') {
            $created = LeadPipeline::query()->create(['workspace_id' => $workspace->id, 'name' => $name, 'stages' => $stages, 'is_default' => true]);

            return ['created', $created->publicId()];
        }
        if ($outcome === 'updated' && $default !== null) {
            $presetName = false;
            foreach (VerticalCatalog::presets() as $preset) {
                $presetName = $presetName || in_array($default->name, $preset['name'], true);
            }
            $default->forceFill(['stages' => $stages, 'is_default' => true] + ($presetName ? ['name' => $name] : []))->save();
        }

        return [$outcome, $default?->publicId()];
    }

    /** El embudo principal del espacio de trabajo activo, o null si todavía no tiene ninguno. */
    public static function main(bool $lock = false): ?LeadPipeline
    {
        $first = fn (bool $default): ?LeadPipeline => LeadPipeline::query()->when($default, fn ($q) => $q->where('is_default', true))->orderBy('created_at')
            ->when($lock, fn ($q) => $q->lockForUpdate())->first();

        return $first(true) ?? $first(false);
    }

    /**
     * Qué pasaría con ese embudo al poner esas etapas, sin cambiar nada: `created`, `unchanged`, `kept_custom`, `kept_in_use` o
     * `updated`.
     *
     * @param  list<array{key: string, label: string, kind: string}>  $stages
     * @param  list<string>|null  $used  las etapas donde hay alguien, si ya se leyeron (`usedStages`)
     */
    public static function outcome(?LeadPipeline $default, array $stages, ?array $used = null): string
    {
        if ($default === null) {
            return 'created';
        }
        if (self::sameStages($default->stages, $stages)) {
            return 'unchanged';
        }
        if (! self::isPreset($default->stages)) {
            return 'kept_custom';
        }

        // Un lead en una etapa que el embudo nuevo no tiene quedaría perdido: se deja el que está.
        return array_diff($used ?? self::usedStages($default), array_column($stages, 'key')) !== [] ? 'kept_in_use' : 'updated';
    }

    /** @return list<string> las etapas del embudo donde hay alguien (los leads sin embudo son del principal) */
    public static function usedStages(LeadPipeline $pipeline): array
    {
        return array_values(Lead::query()->where(fn ($q) => $q->where('pipeline_id', $pipeline->id)->orWhereNull('pipeline_id'))
            ->distinct()->pluck('stage')->map(fn ($v): string => (string) $v)->all());
    }

    private function industry(Workspace $workspace, string $vertical): string
    {
        $industry = VerticalCatalog::industry($vertical);
        $current = $workspace->getAttributes()['industry'] ?? null;
        if ($industry === null) {
            return 'not_applicable';
        }
        if (is_string($current) && $current !== '') {
            return $current === $industry ? 'unchanged' : 'kept';
        }
        $workspace->forceFill(['industry' => $industry]);

        return 'set';
    }

    /** @param list<array{key: string, label: string, kind: string}> $stages */
    public static function isPreset(array $stages): bool
    {
        foreach (VerticalCatalog::presets() as $preset) {
            foreach ($preset['stages'] as $candidate) {
                if (self::sameStages($stages, $candidate)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  list<array{key: string, label: string, kind: string}>  $a
     * @param  list<array{key: string, label: string, kind: string}>  $b
     */
    public static function sameStages(array $a, array $b): bool
    {
        $norm = fn (array $stages) => array_map(fn (array $s) => [(string) ($s['key'] ?? ''), trim((string) ($s['label'] ?? '')), (string) ($s['kind'] ?? '')], array_values($stages));

        return $norm($a) === $norm($b);
    }
}
