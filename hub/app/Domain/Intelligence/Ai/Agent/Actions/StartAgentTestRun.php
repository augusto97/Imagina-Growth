<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Actions;

use App\Domain\Intelligence\Ai\Agent\Jobs\RunAgentTestCaseJob;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTestCase;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTestRun;
use App\Domain\Intelligence\Ai\Agent\Models\AgentVersion;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConfig;
use App\Domain\Intelligence\Ai\Contracts\AiGateway;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * «Correr todos», «Correr este caso» y «Probar antes de publicar» (0.18.0, inteligencia.md §6.15): arma la corrida y
 * encola un trabajo por caso en la cola `ai` (`RunAgentTestCaseJob`). Topes: `igr-ai.tests.max_cases` casos por corrida
 * y `igr-ai.tests.daily_runs` corridas al día por espacio de trabajo; el gasto va a `ai_usage` y respeta el tope mensual.
 *
 * Al comprobar una corrección hecha en el chat (0.87.0, `CorrectReply`), los casos corren en el orden en que llegan (primero el de esa
 * respuesta) y la corrida guarda cómo había salido cada uno antes (`$baseline`). Los casos sueltos de `CheckFriction` (0.89.0) corren igual y
 * cuentan en las corridas del día.
 */
final class StartAgentTestRun
{
    public function __construct(private readonly AiGateway $ai, private readonly RecordAuditLog $audit) {}

    /**
     * @param  list<string>|null  $casePublicIds  null = todos los activos
     * @param  array<string, array{status: string, at: string|null}>|null  $baseline
     */
    public function handle(Workspace $workspace, string $target, ?array $casePublicIds, string $purpose, ?string $userId, ?array $baseline = null): AgentTestRun
    {
        if (! in_array($target, AgentTestRun::TARGETS, true)) {
            throw ValidationException::withMessages(['target' => __('Elige qué probar: el borrador, lo publicado o los dos.')]);
        }
        if (! $this->ai->available($workspace->id)) {
            throw ValidationException::withMessages(['target' => __('La IA no está disponible ahora. Inténtalo en un rato.')]);
        }
        $daily = (int) config('igr-ai.tests.daily_runs', 20);
        $today = AgentTestRun::query()->where('workspace_id', $workspace->id)->where('created_at', '>=', Carbon::now()->subDay())->count();
        if ($today >= $daily) {
            throw ValidationException::withMessages(['target' => __('Ya corriste las pruebas :max veces en las últimas 24 horas. Vuelve a intentarlo más tarde.', ['max' => $daily])]);
        }
        $query = AgentTestCase::query()->where('workspace_id', $workspace->id);
        $ids = [];
        if ($casePublicIds !== null) {
            $ids = array_values(array_filter(array_map(fn (string $id) => AgentTestCase::findByPublicId($id)?->id, $casePublicIds)));
            $query->whereIn('id', $ids)->where('status', '!=', 'suggested');
        } else {
            $query->where('status', 'active');
        }
        $max = (int) config('igr-ai.tests.max_cases', 25);
        // Con más casos que el tope, primero los que nunca corrieron y los que llevan más sin probarse (0.78.0): antes corrían
        // siempre los más viejos y los nuevos nunca. Así, corrida a corrida, se prueban todos sin gastar más en cada una.
        $cases = $query->orderByRaw('last_run_at is null desc')->orderBy('last_run_at')->orderBy('created_at')->orderBy('id')->limit($max)->pluck('id')->map(fn ($id) => (string) $id)->values()->all();
        if ($cases === []) {
            throw ValidationException::withMessages(['cases' => __('No hay casos de prueba activos para correr. Crea uno o acepta uno sugerido.')]);
        }

        if ($purpose === AgentTestRun::CORRECTION) {
            $cases = array_values(array_intersect($ids, $cases));
        }

        $run = DB::transaction(function () use ($workspace, $target, $purpose, $cases, $userId, $baseline): AgentTestRun {
            return AgentTestRun::query()->create([
                'workspace_id' => $workspace->id, 'target' => $target, 'purpose' => in_array($purpose, AgentTestRun::PURPOSES, true) ? $purpose : 'manual',
                'status' => 'queued', 'case_ids' => $cases, 'baseline' => $baseline, 'cases_total' => count($cases),
                'version_number' => AgentVersion::latestFor($workspace->id)?->number, 'draft_changes' => count(AgentConfig::changes($workspace->id)),
                'started_by' => $userId,
            ]);
        });
        foreach ($cases as $caseId) {
            RunAgentTestCaseJob::dispatch($workspace->id, $run->id, $caseId);
        }
        $this->audit->handle('agent.tests_started', null, ['run' => $run->publicId(), 'target' => $target, 'cases' => count($cases)], $workspace->id, null, $userId);

        return $run;
    }
}
