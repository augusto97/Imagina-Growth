<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Actions;

use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProcedure;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConditions;
use App\Domain\Intelligence\Ai\Agent\Support\ProcedureLimits;
use App\Domain\Intelligence\Ai\Agent\Support\ProcedureTemplates;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Crea, cambia, prende, apaga y borra procedimientos del agente (0.17.0, inteligencia.md §6.14). Toda escritura pasa por
 * aquí (el estudio, las plantillas y las propuestas de la IA): la clave corta única, los topes, que no se active con
 * algo por completar entre [corchetes] y la auditoría.
 *
 * Borrador y publicar (`AgentConfig`): lo que se guarda desde el estudio queda en el borrador (la fila) y el agente sigue
 * con lo publicado hasta «Publicar»; borrar uno ya publicado lo marca `pending_delete`. Lo que se aprueba en «Por revisar»
 * (`accept`) se publica directo.
 */
final class SaveAgentProcedure
{
    public function __construct(private readonly ProcedureLimits $limits, private readonly RecordAuditLog $audit) {}

    /**
     * Las herramientas que puede nombrar un procedimiento (las de las habilidades del agente).
     *
     * @return list<string>
     */
    public static function toolChoices(): array
    {
        return array_values(array_unique(array_merge(...array_values(AgentSettings::SKILLS))));
    }

    /**
     * Las de las habilidades más las acciones propias del espacio de trabajo (0.22.0, `action_<key>`; las no borradas, así
     * pausar una no impide guardar el procedimiento que la nombra).
     *
     * @return list<string>
     */
    public static function toolChoicesFor(string $workspaceId): array
    {
        $actions = AgentAction::query()->where('workspace_id', $workspaceId)->orderBy('created_at')->pluck('key')
            ->map(fn ($key) => AgentAction::TOOL_PREFIX.$key)->all();

        return array_values(array_unique([...self::toolChoices(), ...$actions]));
    }

    /**
     * @param  array<string, mixed>  $data  name, key?, trigger, steps, cautions?, handoff?, tools?, conditions?, status?, example?
     */
    public function create(Workspace $workspace, array $data, string $origin, ?string $userId, ?string $templateKey = null, bool $reviewed = true): AgentProcedure
    {
        if (! $this->limits->canAdd($workspace)) {
            throw ValidationException::withMessages(['procedure' => __('Llegaste al tope de :max procedimientos. Borra los que no uses.', ['max' => $this->limits->max($workspace)])]);
        }
        $procedure = new AgentProcedure([
            'workspace_id' => $workspace->id, 'origin' => in_array($origin, AgentProcedure::ORIGINS, true) ? $origin : 'own',
            'template_key' => $templateKey, 'reviewed' => $reviewed, 'created_by' => $userId, 'status' => 'off', 'pending_delete' => false,
            'position' => (int) AgentProcedure::query()->where('workspace_id', $workspace->id)->max('position') + 1,
        ]);
        $this->fill($procedure, $data, $userId);
        $procedure->save();
        $this->audit->handle('agent.procedure_created', $procedure, ['procedure' => $procedure->publicId(), 'origin' => $procedure->origin, 'status' => $procedure->status],
            $workspace->id, null, $userId);

        return $procedure;
    }

    /** @param  array<string, mixed>  $data */
    public function update(Workspace $workspace, AgentProcedure $procedure, array $data, ?string $userId): AgentProcedure
    {
        $before = $procedure->snapshot();
        $this->fill($procedure, $data, $userId);
        $procedure->save();
        $this->audit->handle('agent.procedure_updated', $procedure, ['procedure' => $procedure->publicId(), 'before' => $before, 'after' => $procedure->snapshot()],
            $workspace->id, null, $userId);

        return $procedure;
    }

    public function setStatus(Workspace $workspace, AgentProcedure $procedure, string $status, ?string $userId): AgentProcedure
    {
        $this->fill($procedure, ['status' => $status], $userId);
        $procedure->save();
        $this->audit->handle('agent.procedure_status', null, ['procedure' => $procedure->publicId(), 'status' => $status], $workspace->id, null, $userId);

        return $procedure;
    }

    /**
     * Borra uno que nunca se publicó; uno publicado queda para borrarse al publicar (el agente lo sigue usando hasta
     * entonces y «Descartar cambios» lo devuelve).
     */
    public function delete(Workspace $workspace, AgentProcedure $procedure, ?string $userId): void
    {
        $this->audit->handle('agent.procedure_deleted', $procedure, ['procedure' => $procedure->publicId(), 'name' => $procedure->name, 'origin' => $procedure->origin],
            $workspace->id, null, $userId);
        if (is_array($procedure->published)) {
            $procedure->forceFill(['pending_delete' => true, 'updated_by' => $userId])->save();

            return;
        }
        $procedure->delete();
    }

    /** Deshace el «Borrar» de uno publicado antes de publicar. */
    public function restore(Workspace $workspace, AgentProcedure $procedure, ?string $userId): AgentProcedure
    {
        if ($procedure->pending_delete) {
            if ($procedure->status === 'active' && ! ProcedureLimits::canActivate($workspace->id, $procedure->id)) {
                $procedure->status = 'off';
            }
            $procedure->forceFill(['pending_delete' => false, 'updated_by' => $userId])->save();
        }

        return $procedure;
    }

    /**
     * Aprueba una propuesta de la IA desde «Por revisar» (con lo que el dueño le cambió): queda revisada y **publicada**
     * en el momento, activa si no le falta nada entre [corchetes] o apagada si así lo eligió.
     *
     * @param  array<string, mixed>  $data
     */
    public function accept(Workspace $workspace, AgentProcedure $procedure, array $data, bool $activate, ?string $userId): AgentProcedure
    {
        unset($data['status']);
        $this->fill($procedure, $data, $userId);
        $procedure->status = $activate && $procedure->placeholders() === [] && ProcedureLimits::canActivate($workspace->id, $procedure->id) ? 'active' : 'off';
        $procedure->reviewed = true;
        $procedure->published = $procedure->snapshot();
        $procedure->save();
        $this->audit->handle('agent.procedure_accepted', null, ['procedure' => $procedure->publicId(), 'status' => $procedure->status], $workspace->id, null, $userId);

        return $procedure;
    }

    /** Descarta una propuesta de la IA que esperaba en «Por revisar». */
    public function dismiss(Workspace $workspace, AgentProcedure $procedure, ?string $userId): void
    {
        $this->audit->handle('agent.procedure_dismissed', null, ['procedure' => $procedure->publicId(), 'origin' => $procedure->origin], $workspace->id, null, $userId);
        $procedure->delete();
    }

    /** Una plantilla de su tipo de negocio: queda apagada, con lo que hay que completar entre [corchetes]. */
    public function fromTemplate(Workspace $workspace, string $templateKey, ?string $userId): AgentProcedure
    {
        $template = ProcedureTemplates::find($templateKey) ?? throw ValidationException::withMessages(['template' => __('Esa plantilla no existe.')]);

        return $this->create($workspace, [
            'name' => $template['name'], 'key' => $template['key'], 'trigger' => $template['trigger'], 'steps' => $template['steps'],
            'cautions' => $template['cautions'], 'handoff' => $template['handoff'], 'tools' => $template['tools'], 'example' => $template['example'], 'status' => 'off',
        ], 'template', $userId, $template['key']);
    }

    /**
     * Pone los datos validando lo que la base no puede: la clave, las herramientas, la condición y el estado.
     *
     * @param  array<string, mixed>  $data
     */
    private function fill(AgentProcedure $procedure, array $data, ?string $userId): void
    {
        foreach (['name' => AgentProcedure::NAME_MAX, 'trigger' => AgentProcedure::TRIGGER_MAX, 'steps' => AgentProcedure::STEPS_MAX] as $field => $max) {
            if (array_key_exists($field, $data)) {
                $value = trim((string) $data[$field]);
                if ($value === '') {
                    throw ValidationException::withMessages([$field => __('Este campo es obligatorio.')]);
                }
                $procedure->setAttribute($field, mb_substr($value, 0, $max));
            }
        }
        if (array_key_exists('cautions', $data)) {
            $procedure->cautions = mb_substr(trim((string) $data['cautions']), 0, AgentProcedure::CAUTIONS_MAX) ?: null;
        }
        if (array_key_exists('handoff', $data)) {
            $procedure->handoff = mb_substr(trim((string) $data['handoff']), 0, AgentProcedure::HANDOFF_MAX) ?: null;
        }
        if (array_key_exists('example', $data)) {
            $procedure->example = mb_substr(trim((string) $data['example']), 0, AgentProcedure::EXAMPLE_MAX) ?: null;
        }
        if (array_key_exists('tools', $data)) {
            $procedure->tools = array_values(array_intersect(self::toolChoicesFor($procedure->workspace_id), array_map('strval', (array) $data['tools'])));
        }
        if (array_key_exists('conditions', $data)) {
            $conditions = AgentConditions::normalize($data['conditions']);
            $procedure->conditions = $conditions === AgentConditions::ALWAYS ? null : $conditions;
        }
        // Varios agentes (0.23.0): para qué agentes es (null = todos, como hasta hoy).
        if (array_key_exists('agents', $data)) {
            $procedure->agents = AgentProcedure::normalizeAgents($data['agents']);
        }
        if (array_key_exists('key', $data) || ! $procedure->exists) {
            $procedure->key = $this->key($procedure, (string) ($data['key'] ?? ''));
        }
        $procedure->updated_by = $userId;
        if (array_key_exists('status', $data)) {
            $status = (string) $data['status'];
            if (! in_array($status, AgentProcedure::STATUSES, true)) {
                throw ValidationException::withMessages(['status' => __('Elige si queda activo o apagado.')]);
            }
            if ($status === 'active') {
                $missing = $procedure->placeholders();
                if ($missing !== []) {
                    throw ValidationException::withMessages(['status' => __('Antes de activarlo, completa lo que está entre corchetes: :list.', ['list' => implode(', ', $missing)])]);
                }
                if ($procedure->status !== 'active' && ! ProcedureLimits::canActivate($procedure->workspace_id, $procedure->exists ? $procedure->id : null)) {
                    throw ValidationException::withMessages(['status' => __('Puedes tener hasta :max procedimientos activos. Apaga uno que no uses.', ['max' => ProcedureLimits::maxActive()])]);
                }
            }
            $procedure->status = $status;
        }
    }

    /**
     * La clave corta: la que pidió el dueño (válida y libre) o la que sale del nombre, con un número si ya existe.
     */
    private function key(AgentProcedure $procedure, string $wanted): string
    {
        $taken = fn (string $key): bool => AgentProcedure::query()->where('workspace_id', $procedure->workspace_id)->where('key', $key)
            ->when($procedure->exists, fn ($q) => $q->whereKeyNot($procedure->id))->exists();
        $wanted = trim($wanted);
        if ($wanted !== '') {
            if (preg_match(AgentProcedure::KEY, $wanted) !== 1) {
                throw ValidationException::withMessages(['key' => __('El nombre corto va en minúsculas, sin espacios ni tildes (por ejemplo, devoluciones).')]);
            }
            if ($taken($wanted)) {
                throw ValidationException::withMessages(['key' => __('Ya tienes un procedimiento con ese nombre corto.')]);
            }

            return $wanted;
        }
        if ($procedure->exists && $procedure->key !== '') {
            return $procedure->key;
        }
        $base = mb_substr(trim((string) preg_replace('/[^a-z0-9]+/', '_', Str::lower(Str::ascii((string) $procedure->name))), '_'), 0, 34) ?: 'procedimiento';
        $base = preg_match('/^[a-z0-9]/', $base) === 1 ? $base : 'p_'.$base;
        $key = $base;
        for ($n = 2; $taken($key); $n++) {
            $key = $base.'_'.$n;
        }

        return $key;
    }
}
