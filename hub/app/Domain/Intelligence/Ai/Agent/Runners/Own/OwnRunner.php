<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Runners\Own;

use App\Domain\Intelligence\Ai\Agent\Data\ActionCall;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Runners\ActionRunner;
use App\Domain\Intelligence\Ai\Agent\Runners\ShowsCall;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;

/**
 * Lo común de lo que el agente ya sabía hacer (0.90.0, `Support\OwnThings`): un cupón, un cobro, una cita. Sus datos los arma la
 * herramienta de siempre con lo que dicen la tienda, la lista de cobros o la agenda, no la IA; aquí se muestran, se revisan y se hacen
 * cuando el cliente confirma o el equipo autoriza. No es una llamada a otro sistema: no se prueba ni tiene salud.
 *
 * `cannot()` y `run()` buscan todo en el espacio de trabajo y para el contacto del chat: un dato guardado nunca abre lo de otra persona.
 */
abstract class OwnRunner implements ActionRunner, ShowsCall
{
    /** Ninguna de estas es una herramienta por su cuenta: la IA llama a la de siempre. */
    public function schema(AgentAction $action): array
    {
        return ['type' => 'object', 'properties' => (object) [], 'required' => [], 'additionalProperties' => false];
    }

    public function values(AgentAction $action, array $input): array
    {
        return [$input, null];
    }

    public function refuses(ActionCall $call): ?string
    {
        return null;
    }

    public function preview(ActionCall $call): array
    {
        return array_column($this->fields($call), 'text', 'label');
    }

    public function mustBeTested(AgentAction $action): bool
    {
        return false;
    }

    public function check(AgentAction $action): string
    {
        return '';
    }

    public function present(AgentAction $action): array
    {
        return [];
    }

    /**
     * Un dato que se lee en la tarjeta. `$type` solo importa si se puede cambiar.
     *
     * @return array{key: string, label: string, type: string, options: list<string>, value: mixed, text: string, required: bool, editable: bool}
     */
    protected static function field(string $key, string $label, string $text, ?string $type = null, mixed $value = null): array
    {
        return ['key' => $key, 'label' => $label, 'type' => $type ?? 'other', 'options' => [], 'value' => $value ?? $text, 'text' => $text, 'required' => true, 'editable' => $type !== null];
    }

    /** Siempre corre dentro de uno: la bandeja, el mensaje del cliente o el turno del agente. */
    protected static function workspace(): Workspace
    {
        return app(CurrentWorkspace::class)->get();
    }

    protected static function str(ActionCall $call, string $key): string
    {
        $value = $call->values[$key] ?? null;

        return is_scalar($value) ? (string) $value : '';
    }
}
