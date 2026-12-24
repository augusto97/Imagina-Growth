<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Runners;

use App\Domain\Intelligence\Ai\Agent\Data\ActionCall;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Support\ActionTemplate;
use App\Domain\Intelligence\Ai\Agent\Support\ActionValues;

/**
 * Lo común de las acciones que piden datos sueltos (`AgentAction::fieldList()`): la llamada propia y las hojas (0.90.0).
 */
abstract class FieldsRunner implements ActionRunner, TakesFromProfile
{
    /** Todos los campos en `required` (modo estricto) y los opcionales admiten null. */
    public function schema(AgentAction $action): array
    {
        $properties = [];
        foreach ($action->fieldList() as $f) {
            $type = match ($f['type']) {
                'number' => 'number', 'integer' => 'integer', 'boolean' => 'boolean', default => 'string',
            };
            $description = $f['label'].($f['description'] !== null ? ': '.$f['description'] : '')
                .($f['type'] === 'date' ? ' (AAAA-MM-DD)' : '')
                .($f['from_customer'] ? ' (tal cual lo escribió el cliente; si no lo ha dicho, pídeselo)' : '');
            $property = ['type' => $f['required'] ? $type : [$type, 'null'], 'description' => mb_substr($description, 0, 400)];
            if ($f['type'] === 'enum') {
                $property['enum'] = $f['required'] ? $f['options'] : [...$f['options'], null];
            }
            $properties[$f['key']] = $property;
        }

        return ['type' => 'object', 'properties' => (object) $properties, 'required' => array_keys($properties), 'additionalProperties' => false];
    }

    public function values(AgentAction $action, array $input): array
    {
        return ActionValues::coerce($action, $input);
    }

    public function refuses(ActionCall $call): ?string
    {
        return null;
    }

    /** Lo que nombran su llamada y sus textos con `{{contacto.…}}` (0.90.0). */
    public function takesFromProfile(AgentAction $action): array
    {
        $text = (string) json_encode([$action->request, $action->confirm_template, $action->done_template]);

        return array_keys(array_filter(['phone' => 'contacto.telefono', 'email' => 'contacto.correo', 'name' => 'contacto.nombre'], fn (string $v): bool => str_contains($text, $v)));
    }

    /** El resumen que escribió el negocio; sin él, el nombre de la acción y los datos que lleva. */
    public function summary(ActionCall $call): string
    {
        $written = ActionTemplate::text((string) $call->action->confirm_template, $call->vars);
        if ($written !== '') {
            return $written;
        }
        $data = [];
        foreach ($call->action->fieldList() as $f) {
            $value = trim(ActionTemplate::scalar($call->values[$f['key']] ?? null));
            if ($value !== '') {
                $data[] = $f['label'].': '.$value;
            }
        }

        return $call->action->name.($data === [] ? '' : '. '.implode(', ', $data));
    }

    public function mustBeTested(AgentAction $action): bool
    {
        return true;
    }

    public function present(AgentAction $action): array
    {
        return [];
    }
}
