<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Actions;

use App\Domain\Intelligence\Ai\Agent\Data\ActionCall;
use App\Domain\Intelligence\Ai\Agent\Data\ActionOutcome;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Models\AgentActionRun;
use App\Domain\Intelligence\Ai\Agent\Runners\ActionRunners;
use App\Domain\Intelligence\Ai\Agent\Support\ActionHealth;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * «Probar» una acción desde el estudio (0.22.0, docs/diseno/acciones-revisor.md §3.1): llama con los valores de ejemplo
 * (a `test_url` si existe y se pide) y guarda `test_result` (sin datos del cliente: `ok`, `http_status`, `ms`, `error` y
 * el comienzo de la respuesta), `tested_hash` y `tested_at`. Sin una prueba que pase con la llamada de ahora, la acción no
 * se activa. Queda una ejecución `is_test` en el historial. Hasta `igr-ai.actions.tests_per_hour` pruebas por hora y
 * espacio de trabajo.
 *
 * Una prueba que falla no cuenta para la salud de la acción; una que sale bien contra el sistema de verdad (no contra
 * `test_url`) recupera la que estaba pausada porque falló (0.87.0, `ActionHealth`).
 */
final class TestAgentAction
{
    private const PREVIEW_SAVED = 300;

    public function __construct(private readonly ActionRunners $runners, private readonly ActionHealth $health) {}

    /**
     * @param  array<string, mixed>  $values  los valores de ejemplo de los campos
     */
    public function handle(Workspace $workspace, AgentAction $action, array $values, bool $useTestUrl = true, ?string $userId = null): ActionOutcome
    {
        $runner = $this->runners->for($action) ?? throw ValidationException::withMessages(['type' => __('Esta versión no sabe hacer esta acción. Actualiza la app.')]);
        $limit = max(1, (int) config('igr-ai.actions.tests_per_hour', 20));
        $key = 'ws:'.$workspace->id.':action-tests';
        if (RateLimiter::tooManyAttempts($key, $limit)) {
            throw new ThrottleRequestsException(__('Hiciste muchas pruebas en la última hora. Espera un poco y vuelve a probar.'));
        }
        [$typed, $problem] = $runner->values($action, $values);
        if ($problem !== null) {
            throw ValidationException::withMessages(['values.'.$problem['field'] => $problem['message']]);
        }
        RateLimiter::hit($key, 3600);
        $run = AgentActionRun::query()->create([
            'workspace_id' => $workspace->id, 'action_id' => $action->id, 'action_key' => $action->key, 'action_name' => $action->name, 'kind' => $action->kind,
            'status' => 'confirmed', 'input' => $typed, 'is_test' => true,
        ]);
        $outcome = $runner->run(ActionCall::sample($action, $typed, $run->id, $useTestUrl));
        $run->forceFill([
            'status' => $outcome->ok ? 'succeeded' : 'failed', 'output' => AgentActionRun::clip($outcome->values), 'http_status' => $outcome->httpStatus,
            'ms' => $outcome->ms, 'error' => $outcome->error, 'executed_at' => now(),
        ])->save();
        $action->forceFill([
            'tested_hash' => $action->version_hash, 'tested_at' => now(),
            'test_result' => ['ok' => $outcome->ok, 'http_status' => $outcome->httpStatus, 'ms' => $outcome->ms, 'error' => $outcome->error,
                'preview' => $outcome->preview !== null ? mb_substr($outcome->preview, 0, self::PREVIEW_SAVED) : null],
        ])->save();
        if ($outcome->ok && (! $useTestUrl || $action->requestSpec()['test_url'] === null)) {
            $this->health->proven($action, $userId);
        }

        return $outcome;
    }
}
