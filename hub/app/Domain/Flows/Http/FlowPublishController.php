<?php

declare(strict_types=1);

namespace App\Domain\Flows\Http;

use App\Domain\Flows\Actions\ChangeFlowStatus;
use App\Domain\Flows\Actions\PublishAndActivate;
use App\Domain\Flows\Actions\PublishFlow;
use App\Domain\Flows\Actions\SaveFlow;
use App\Domain\Flows\Graph\Graph;
use App\Domain\Flows\Graph\GraphValidator;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Support\FlowRules;
use App\Domain\Flows\Support\InvalidFlow;
use App\Domain\Flows\Support\ThresholdEntry;
use App\Domain\Flows\Support\WaitingForMeta;
use App\Domain\Flows\Watches\AlreadyWaiting;
use App\Domain\Flows\Watches\WatchList;
use App\Domain\Workspaces\Models\User;
use App\Support\EditRevision;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** Revisar, publicar, encender, pausar y archivar una automatización (modulos.md M09). Dentro de /api/w/{workspace}. */
final class FlowPublishController
{
    use FindsFlow;

    public function __construct(private readonly CurrentWorkspace $current) {}

    /** POST flows/{flow}/check {trigger, graph} (0.84.0): lo que le falta a lo que se está editando, sin guardarlo. */
    public function check(Request $request, string $flow, GraphValidator $validator, FlowRules $rules): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        $model = $this->find($flow);
        $data = $request->validate([
            'trigger' => ['required', 'array'],
            'graph' => ['required', 'array'],
            'graph.nodes' => ['required', 'array', 'max:120'],
            'graph.edges' => ['present', 'array', 'max:300'],
        ]);
        $graph = Graph::fromArray((array) $data['graph']);
        // Un comienzo a medio elegir («Cuando pasa algo», sin decir qué) dice lo suyo y no acusa a los mensajes de quedarse sin datos.
        $errors = [];
        try {
            $trigger = $rules->normalize(['trigger' => (array) $data['trigger']], $model)['trigger'];
        } catch (InvalidFlow $e) {
            $trigger = null;
            $errors = array_values(array_map(strval(...), $e->errors));
        }
        $issues = $validator->validate($graph, $model->workspace_id, $trigger);
        if ($errors !== []) {
            $start = $graph->triggerId() ?? '';
            $issues[$start] = [...$errors, ...($issues[$start] ?? [])];
        }

        return response()->json(['issues' => (object) $issues, 'waits_for_meta' => WaitingForMeta::isAllThatIsLeft($model->workspace_id, $graph->toArray(), $issues)]);
    }

    /** POST flows/{flow}/publish {migrate, only_new, activate, waiting}; con `activate`, la publica y la enciende en un paso (`PublishAndActivate`). */
    public function publish(Request $request, string $flow, PublishFlow $publish, PublishAndActivate $both, SaveFlow $save): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        $model = $this->find($flow);
        /** @var User $user */
        $user = $request->user();
        EditRevision::check($request->input('base_revision'), SaveFlow::revision($model));
        $onlyNew = $request->has('only_new') ? $request->boolean('only_new') : null;
        if ($request->boolean('activate') && ! $model->isActive()) {
            $activated = $this->run(fn () => $both->handle($model, $user->id, $onlyNew, self::waiting($request), $request->boolean('migrate')));

            return response()->json(FlowPresenter::detail($model->refresh(), $save->issues($model), true) + ['activated' => $activated]);
        }
        $result = $this->run(fn () => $publish->handle($model, $user->id, $request->boolean('migrate'), $onlyNew));

        return response()->json(FlowPresenter::detail($model->refresh(), $save->issues($model), true) + ['migrated' => $result['migrated']]);
    }

    /**
     * GET flows/{flow}/entry (0.78.0): lo que hay que saber antes de activarla o publicarla: `waiting`, quienes quedaron a
     * medias en la pausa y desde cuándo; `threshold`, quienes ya cumplen el umbral y entrarían de una vez, con su costo; `watch`
     * (0.93.0), lo que ya lleva su tiempo «Cuando algo no pasa»: no entra, salvo que la persona lo pida (`only_new` en false); y
     * `watch.dropped`, lo que miraba en el negocio de donde se copió y aquí quedó mirando todo (`WatchCopy`).
     */
    public function entry(string $flow, ThresholdEntry $threshold, WatchList $watches): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');
        $model = $this->find($flow);
        $trigger = (array) ($model->isActive() ? $model->editing()['trigger'] : $model->trigger);
        // En una activa solo cambia quién entra si el umbral que se va a publicar es otro.
        $changes = ! $model->isActive() || $trigger != $model->trigger;
        $draft = $model->isActive() || $model->current_version_id === null ? $model->draftVersion() : null;
        $graph = (array) ($draft ?? $model->currentVersion())?->graph;
        $already = $changes ? $watches->already($this->current->get(), $model->id, $trigger) : 0;
        $dropped = $changes ? array_values((array) ($trigger['dropped'] ?? [])) : [];

        return response()->json([
            'waiting' => ChangeFlowStatus::waiting($model),
            'threshold' => $changes ? $threshold->estimate($this->current->get(), $model, $trigger, $graph) : null,
            'watch' => $already > 0 || $dropped !== [] ? ['already' => $already] + ($dropped !== [] ? ['dropped' => $dropped] : []) : null,
        ]);
    }

    /** GET flows/{flow}/already?page= (0.93.0): lo que ya está así, uno por uno, para decidir si también entra (`entry.watch.already`). */
    public function already(Request $request, string $flow, AlreadyWaiting $waiting): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');
        Gate::authorize('ws.viewAssignedContacts');
        $model = $this->find($flow);

        return response()->json($waiting->handle($this->current->get(), $model->id, (array) ($model->isActive() ? $model->editing()['trigger'] : $model->trigger), (int) $request->query('page', '1')));
    }

    /** POST flows/{flow}/{activate|pause|archive|unarchive} {waiting: finish, only_new} */
    public function status(Request $request, string $flow, ChangeFlowStatus $status, SaveFlow $save): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        $model = $this->find($flow);
        if ($request->route('action') === 'unarchive') {
            $this->run(fn () => $status->unarchive($model));

            return response()->json(FlowPresenter::detail($model->refresh(), $save->issues($model), true));
        }
        $target = match ($request->route('action')) {
            'activate' => Flow::ACTIVE,
            'pause' => Flow::PAUSED,
            default => Flow::ARCHIVED,
        };
        // Al activar (0.78.0): con quienes quedaron a medias en la pausa y con quienes ya cumplen el umbral (`entry`).
        $this->run(fn () => $status->handle($model, $target, self::waiting($request), $request->has('only_new') ? $request->boolean('only_new') : null));

        return response()->json(FlowPresenter::detail($model->refresh(), $save->issues($model), true));
    }

    /** Qué hacer con quienes quedaron a medias en la pausa: terminar con ellas o, sin decirlo, seguir. */
    private static function waiting(Request $request): ?string
    {
        return $request->input('waiting') === ChangeFlowStatus::FINISH ? ChangeFlowStatus::FINISH : null;
    }
}
