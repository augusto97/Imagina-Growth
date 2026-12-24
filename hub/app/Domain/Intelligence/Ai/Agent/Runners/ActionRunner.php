<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Runners;

use App\Domain\Intelligence\Ai\Agent\Data\ActionCall;
use App\Domain\Intelligence\Ai\Agent\Data\ActionOutcome;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;

/**
 * Quien sabe hacer un tipo de acción del agente (0.90.0, docs/diseno/conexiones-abiertas.md §10): una llamada, un resultado. Hay uno por
 * `AgentAction::TYPES` y se registra con `$this->app->tag([MiRunner::class], ActionRunner::TAG)`. Los que piden datos sueltos heredan de
 * `FieldsRunner`.
 *
 * Lo que es igual para todas no va aquí: los topes, a quién se le pregunta (`ActionTools`), dejarlo anotado, la salud
 * (`ActionHealth`), que se haga una sola vez y que lo que contesta otro sistema no dé órdenes (`UntrustedResults`).
 */
interface ActionRunner
{
    public const TAG = 'igr.agent.action_runner';

    /** El tipo de acción que hace (`AgentAction::TYPES`). */
    public function type(): string;

    /**
     * Lo que la IA debe llenar: un JSON Schema estricto (todos los campos en `required`; los opcionales admiten null).
     *
     * @return array<string, mixed>
     */
    public function schema(AgentAction $action): array;

    /**
     * Los datos con su tipo y, si falta uno o no vale, cuál y por qué.
     *
     * @param  array<string, mixed>  $input
     * @return array{0: array<string, mixed>, 1: array{field: string, message: string, missing: bool}|null}
     */
    public function values(AgentAction $action, array $input): array;

    /** Por qué no se puede hacer con estos datos, **antes** de preguntarle a nadie: una clave de `ActionOutcome::ERRORS`, o null. */
    public function refuses(ActionCall $call): ?string;

    /** Lo que se va a hacer, en palabras, para quien confirma o autoriza. Nunca vacío. */
    public function summary(ActionCall $call): string;

    /**
     * Lo que se mandaría, para «Pruébalo» y para quien autoriza. Nunca una clave.
     *
     * @return array<string, mixed>
     */
    public function preview(ActionCall $call): array;

    /** Hace la acción **una** vez. Nunca lanza: una falla es un resultado con su motivo. */
    public function run(ActionCall $call): ActionOutcome;

    /** ¿Hay que probarla antes de encenderla? Una herramienta que cambia algo en otra app no se puede probar sin cambiarlo. */
    public function mustBeTested(AgentAction $action): bool;

    /** Con quién habla, como lo conoce la persona: «api.mitienda.com», «Google Sheets», «Zapier». */
    public function system(AgentAction $action): string;

    /** Qué revisar cuando falla (`$action->fail_error`), en palabras de quien no maneja sistemas. */
    public function check(AgentAction $action): string;

    /**
     * Lo propio de este tipo para el estudio (la hoja y sus columnas, la app y su herramienta). Nunca una clave.
     *
     * @return array<string, mixed>
     */
    public function present(AgentAction $action): array;
}
