<?php

declare(strict_types=1);

namespace App\Domain\Segments\Actions;

use App\Domain\Segments\Definition\DefinitionValidator;
use App\Domain\Segments\Definition\InvalidDefinition;
use App\Domain\Segments\Jobs\RecomputeSegmentJob;
use App\Domain\Segments\Models\Segment;
use App\Domain\Segments\Support\DependencyIndex;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\User;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Validation\ValidationException;

/**
 * Crea o actualiza un segmento dinámico y lo manda a recalcular. Quienes ya cumplen al crearlo o al cambiar sus condiciones
 * quedan en el grupo sin arrancar automatizaciones, salvo que se pida (`$enterNow`).
 */
final class SaveSegment
{
    public function __construct(
        private readonly DefinitionValidator $validator,
        private readonly CurrentWorkspace $current,
        private readonly RecordAuditLog $audit,
    ) {}

    /**
     * @param  array{name?: string, description?: string|null, folder?: string|null, definition?: array<mixed>}  $data
     * @param  bool  $enterNow  quienes entran o salen por el cambio de condiciones arrancan las automatizaciones (0.84.0): solo si la
     *                          persona lo pidió al guardar, después de ver a cuántas les llega
     */
    public function handle(?Segment $segment, array $data, User $user, bool $enterNow = false): Segment
    {
        if ($segment !== null && $segment->is_system && isset($data['definition'])) {
            throw ValidationException::withMessages(['definition' => __('Los grupos del sistema no se pueden editar. Duplícalo para cambiarlo.')]);
        }
        if ($segment !== null && $segment->kind === Segment::KIND_STATIC && isset($data['definition'])) {
            throw ValidationException::withMessages(['definition' => __('Una lista fija de personas no tiene condiciones.')]);
        }

        $definition = null;
        if (isset($data['definition'])) {
            try {
                $definition = $this->validator->validate($data['definition'], $segment?->id);
            } catch (InvalidDefinition $e) {
                throw $e->toValidationException();
            }
        }

        $isNew = $segment === null;
        $segment ??= new Segment([
            'workspace_id' => $this->current->id(),
            'kind' => Segment::KIND_DYNAMIC,
            'is_system' => false,
            'created_by' => $user->id,
        ]);
        $segment->fill(array_filter([
            'name' => isset($data['name']) ? trim($data['name']) : null,
            'description' => array_key_exists('description', $data) ? ($data['description'] ?? '') : null,
            'folder' => array_key_exists('folder', $data) ? ($data['folder'] ?? '') : null,
        ], fn ($v) => $v !== null));
        if (array_key_exists('description', $data) && $data['description'] === null) {
            $segment->description = null;
        }
        if (array_key_exists('folder', $data) && ($data['folder'] ?? '') === '') {
            $segment->folder = null;
        }
        $definitionChanged = $definition !== null && $definition !== $segment->definition;
        if ($definition !== null) {
            $segment->definition = $definition;
        }
        $segment->save();

        DependencyIndex::forget($this->current->id());
        $enterNow = $enterNow && ! $isNew && $definitionChanged;
        $this->audit->handle($isNew ? 'segment.created' : 'segment.updated', $segment, ['name' => $segment->name] + ($enterNow ? ['enter_now' => true] : []), $this->current->id(), null, $user->id);

        if ($segment->isDynamic() && ($isNew || $definitionChanged)) {
            RecomputeSegmentJob::request($this->current->id(), $segment->id, $enterNow);
        }

        return $segment;
    }
}
