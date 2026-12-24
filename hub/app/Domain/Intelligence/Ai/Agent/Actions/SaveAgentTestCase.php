<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Actions;

use App\Domain\Intelligence\Ai\Agent\Models\AgentProcedure;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProfile;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTestCase;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConditions;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Crear, cambiar y borrar casos de prueba del agente (0.18.0, inteligencia.md §6.15). Un caso necesita al menos una frase
 * de éxito («Debe…» / «No debe…») o algo que se revise exacto (traspaso, procedimiento o herramientas): si no, siempre
 * pasaría. Tope de casos guardados: `igr-ai.tests.max_saved`. Los sugeridos por la IA se aceptan (`active`) o se
 * descartan (se borran).
 */
final class SaveAgentTestCase
{
    public function __construct(private readonly RecordAuditLog $audit) {}

    /**
     * Las reglas de validación de un caso (las mismas al crear y al cambiar; al cambiar, todo es opcional).
     *
     * @return array<string, mixed>
     */
    public static function rules(bool $partial = false): array
    {
        $req = $partial ? 'sometimes' : 'required';

        return [
            'name' => [$req, 'string', 'min:2', 'max:'.AgentTestCase::NAME_MAX],
            'messages' => [$req, 'array', 'min:1', 'max:'.AgentTestCase::MESSAGES_MAX],
            'messages.*' => ['required', 'string', 'min:1', 'max:'.AgentTestCase::MESSAGE_MAX],
            'criteria' => ['sometimes', 'array', 'max:'.AgentTestCase::CRITERIA_MAX],
            'criteria.*.kind' => ['required', Rule::in(['must', 'must_not'])],
            'criteria.*.text' => ['required', 'string', 'min:3', 'max:'.AgentTestCase::CRITERION_MAX],
            'situation' => ['sometimes', 'nullable', 'array'],
            'situation.hours' => ['sometimes', 'nullable', Rule::in(['open', 'closed'])],
            'situation.customer' => ['sometimes', 'nullable', Rule::in(['new', 'returning'])],
            'situation.channel' => ['sometimes', 'nullable', Rule::in(AgentConditions::CHANNELS)],
            'situation.source' => ['sometimes', 'nullable', Rule::in(['ad', 'other'])],
            // Con varios agentes, con cuál se prueba (0.87.0): el que atendió el chat del que salió.
            'situation.agent' => ['sometimes', 'nullable', 'string', 'regex:'.AgentProfile::KEY],
            'expect' => ['sometimes', 'nullable', 'array'],
            'expect.handoff' => ['sometimes', 'nullable', 'boolean'],
            'expect.procedure' => ['sometimes', 'nullable', 'string', 'regex:'.AgentProcedure::KEY],
            'expect.tools' => ['sometimes', 'array', 'max:6'],
            'expect.tools.*' => ['string', Rule::in(SaveAgentProcedure::toolChoices())],
            'status' => ['sometimes', Rule::in(['active', 'off'])],
        ];
    }

    /**
     * @param  array<string, mixed>  $data  validado con `rules()`
     */
    public function create(Workspace $workspace, array $data, string $origin, ?string $userId, ?string $conversationId = null, string $status = 'active'): AgentTestCase
    {
        $max = (int) config('igr-ai.tests.max_saved', 100);
        if (AgentTestCase::query()->where('workspace_id', $workspace->id)->count() >= $max) {
            throw ValidationException::withMessages(['name' => __('Ya tienes :max casos de prueba. Borra los que ya no uses para agregar otro.', ['max' => $max])]);
        }
        $case = new AgentTestCase(['workspace_id' => $workspace->id, 'origin' => in_array($origin, AgentTestCase::ORIGINS, true) ? $origin : 'own',
            'source_conversation_id' => $conversationId, 'created_by' => $userId, 'status' => $status]);
        $this->fill($case, $data, $userId);
        $case->save();
        $this->audit->handle('agent.test_case_created', null, ['case' => $case->publicId(), 'origin' => $case->origin], $workspace->id, null, $userId);

        return $case;
    }

    /** @param  array<string, mixed>  $data  validado con `rules(true)` */
    public function update(AgentTestCase $case, array $data, ?string $userId): AgentTestCase
    {
        $this->fill($case, $data, $userId);
        $case->save();

        return $case;
    }

    /**
     * Aceptar uno sugerido por la IA (con lo que el dueño le cambió).
     *
     * @param  array<string, mixed>  $data  validado con `rules(true)`
     */
    public function accept(AgentTestCase $case, array $data, ?string $userId): AgentTestCase
    {
        $this->fill($case, $data + ['status' => 'active'], $userId);
        $case->save();
        $this->audit->handle('agent.test_case_accepted', null, ['case' => $case->publicId()], $case->workspace_id, null, $userId);

        return $case;
    }

    public function delete(AgentTestCase $case, ?string $userId): void
    {
        $this->audit->handle('agent.test_case_deleted', null, ['case' => $case->publicId()], $case->workspace_id, null, $userId);
        $case->delete();
    }

    /** @param  array<string, mixed>  $data */
    private function fill(AgentTestCase $case, array $data, ?string $userId): void
    {
        Validator::make($data, self::rules(true))->validate();
        if (array_key_exists('name', $data)) {
            $case->name = trim((string) $data['name']);
        }
        if (array_key_exists('messages', $data)) {
            $case->messages = array_values(array_filter(array_map(fn ($m) => mb_substr(trim((string) $m), 0, AgentTestCase::MESSAGE_MAX), (array) $data['messages']), fn (string $m) => $m !== ''));
        }
        if (array_key_exists('criteria', $data)) {
            $case->criteria = array_values(array_map(fn (array $c) => ['kind' => $c['kind'] === 'must_not' ? 'must_not' : 'must', 'text' => trim((string) $c['text'])],
                array_filter((array) $data['criteria'], fn ($c) => is_array($c) && trim((string) ($c['text'] ?? '')) !== '')));
        }
        if (array_key_exists('situation', $data)) {
            $situation = array_filter((array) ($data['situation'] ?? []), fn ($v) => is_string($v) && $v !== '');
            $case->situation = $situation !== [] ? $situation : null;
        }
        if (array_key_exists('expect', $data)) {
            $e = (array) ($data['expect'] ?? []);
            $case->expect = [
                'handoff' => is_bool($e['handoff'] ?? null) ? $e['handoff'] : null,
                'procedure' => is_string($e['procedure'] ?? null) && $e['procedure'] !== '' ? $e['procedure'] : null,
                'tools' => array_values(array_unique(array_map('strval', (array) ($e['tools'] ?? [])))),
            ];
        }
        if (array_key_exists('status', $data) && in_array($data['status'], AgentTestCase::STATUSES, true)) {
            $case->status = (string) $data['status'];
        }
        if ((array) ($case->messages ?? []) === []) {
            throw ValidationException::withMessages(['messages' => __('Escribe al menos un mensaje del cliente.')]);
        }
        $expect = $case->expectations();
        if ((array) ($case->criteria ?? []) === [] && $expect['handoff'] === null && $expect['procedure'] === null && $expect['tools'] === []) {
            throw ValidationException::withMessages(['criteria' => __('Escribe al menos una frase de lo que esperas («Debe…» o «No debe…») o elige algo que revisar.')]);
        }
        $case->updated_by = $userId;
    }
}
