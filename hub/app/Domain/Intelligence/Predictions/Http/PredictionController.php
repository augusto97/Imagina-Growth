<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Predictions\Http;

use App\Domain\Intelligence\Predictions\Jobs\RunPredictionsJob;
use App\Domain\Intelligence\Predictions\Queries\PredictionsOverview;
use App\Domain\Intelligence\Predictions\Support\PresetSegments;
use App\Domain\Segments\Actions\SaveSegment;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\User;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** Pantalla Inteligencia → Predicciones (M17). Rutas en routes/api/predictions.php. */
final class PredictionController
{
    public function __construct(private readonly CurrentWorkspace $current) {}

    /** GET predictions */
    public function index(PredictionsOverview $overview): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');

        return response()->json($overview->handle($this->current->get(), Gate::allows('ws.viewAllContacts')));
    }

    /** POST predictions/run {train} — recalcula en la cola; `queued` false si ya se estaban calculando (0.84.0). */
    public function run(Request $request, RecordAuditLog $audit): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        $train = $request->boolean('train');
        $queued = RunPredictionsJob::start($this->current->id(), $train);
        if ($queued) {
            $audit->handle('predictions.run', null, ['train' => $train], $this->current->id());
        }

        return response()->json(['queued' => $queued], 202);
    }

    /** POST predictions/segments {preset} — crea el segmento con las condiciones de predicción, o devuelve el que ya existe. */
    public function segment(Request $request, SaveSegment $save): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        $data = $request->validate(['preset' => ['required', Rule::in(PresetSegments::KEYS)]]);
        $workspace = $this->current->get();
        $existing = PresetSegments::existing($workspace, $data['preset']);
        if ($existing !== null) {
            return response()->json(['id' => $existing->publicId(), 'name' => $existing->name, 'existing' => true]);
        }
        abort_unless(PresetSegments::ready($workspace, $data['preset']), 422, __('Todavía no hay predicciones para armar este grupo. Vuelve cuando estén listas.'));
        /** @var User $user */
        $user = $request->user();
        $segment = $save->handle(null, PresetSegments::definition($workspace, $data['preset']), $user);

        return response()->json(['id' => $segment->publicId(), 'name' => $segment->name, 'existing' => false], 201);
    }
}
