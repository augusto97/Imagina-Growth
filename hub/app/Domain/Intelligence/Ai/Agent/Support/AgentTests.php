<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Intelligence\Ai\Agent\Jobs\TellCorrectionResult;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTestCase;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTestResult;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTestRun;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Las corridas de los casos de prueba (0.18.0): cómo van (`refresh`, después de cada caso), cuándo se dan por perdidas
 * (`expireStale`) y cómo se muestran. En «Probar antes de publicar» (`compare`) las cifras de la corrida son las del
 * borrador y una **regresión** es un caso que pasa con lo publicado y falla con el borrador.
 */
final class AgentTests
{
    /** Minutos sin terminar después de los cuales una corrida se da por perdida (un trabajo que murió). */
    public const STALE_MINUTES = 30;

    /** Cuántos casos caben en una corrida. */
    public static function perRun(): int
    {
        return max(1, (int) config('igr-ai.tests.max_cases', 25));
    }

    /** Lo que cuentan las cifras de la corrida: el borrador en `compare`, si no el único que se probó. */
    public static function primaryTarget(AgentTestRun $run): string
    {
        return $run->target === 'compare' ? 'draft' : $run->target;
    }

    /** Recalcula las cifras de la corrida con sus resultados y la cierra si ya están todos. Al terminar de comprobar una corrección, avisa si salió mal. */
    public static function refresh(string $runId): void
    {
        $closed = DB::transaction(function () use ($runId): ?AgentTestRun {
            $run = AgentTestRun::query()->whereKey($runId)->lockForUpdate()->first();
            if ($run === null) {
                return null;
            }
            $open = ! $run->finished();
            $results = AgentTestResult::query()->where('run_id', $run->id)->get(['case_id', 'target', 'status', 'cost_usd']);
            $primary = self::primaryTarget($run);
            $mine = $results->where('target', $primary);
            $regressions = 0;
            if ($run->target === 'compare') {
                foreach ($mine as $r) {
                    $before = $results->first(fn (AgentTestResult $x) => $x->case_id === $r->case_id && $x->target === 'published');
                    if ($r->status === 'fail' && $before?->status === 'pass') {
                        $regressions++;
                    }
                }
            }
            $done = $results->count() >= $run->cases_total * count($run->targets());
            $run->forceFill([
                'passed' => $mine->where('status', 'pass')->count(), 'failed' => $mine->where('status', 'fail')->count(),
                'errors' => $mine->where('status', 'error')->count(), 'regressions' => $regressions,
                'cost_usd' => round((float) $results->sum(fn (AgentTestResult $r) => (float) ($r->cost_usd ?? 0)), 6),
                'status' => $done ? 'done' : 'running', 'started_at' => $run->started_at ?? Carbon::now(), 'finished_at' => $done ? Carbon::now() : null,
            ])->save();

            return $open && $done ? $run : null;
        });
        if ($closed?->purpose === AgentTestRun::CORRECTION) {
            TellCorrectionResult::dispatch($closed->workspace_id, $closed->id)->delay(TellCorrectionResult::WAIT_SECONDS);
        }
    }

    /**
     * Cómo salió cada caso la última vez con lo que atiende de verdad (0.87.0), antes de un momento: con eso se sabe si un cambio
     * empeoró algo o si ya fallaba. Una corrida del borrador cuenta si no había nada sin publicar. Un error de la IA no cuenta.
     *
     * @param  list<string>  $caseIds
     * @return array<string, array{status: string, at: string|null}> por ID de caso
     */
    public static function lastResults(string $workspaceId, array $caseIds, Carbon $before): array
    {
        if ($caseIds === []) {
            return [];
        }
        $last = DB::table('ai_agent_test_results as r')->join('ai_agent_test_runs as u', 'u.id', '=', 'r.run_id')
            ->where('r.workspace_id', $workspaceId)->whereIn('r.case_id', $caseIds)->whereIn('r.status', ['pass', 'fail'])->where('u.created_at', '<', $before)
            ->where(fn ($q) => $q->where('r.target', 'published')->orWhere('u.draft_changes', 0))
            ->groupBy('r.case_id')->selectRaw('max(r.id) as id')->pluck('id')->all();
        $out = [];
        foreach (AgentTestResult::query()->where('workspace_id', $workspaceId)->whereIn('id', $last)->get(['case_id', 'status', 'created_at']) as $r) {
            $out[$r->case_id] = ['status' => $r->status, 'at' => $r->created_at?->toIso8601String()];
        }

        return $out;
    }

    /** Una corrida que no terminó en `STALE_MINUTES` queda `failed` (lo que alcanzó a correr se conserva). */
    public static function expireStale(AgentTestRun $run): void
    {
        if (! $run->finished() && $run->created_at !== null && $run->created_at->lt(Carbon::now()->subMinutes(self::STALE_MINUTES))) {
            $run->forceFill(['status' => 'failed', 'finished_at' => Carbon::now()])->save();
        }
    }

    /** @return array<string, mixed> */
    public static function presentRun(AgentTestRun $run): array
    {
        return [
            'id' => $run->publicId(), 'target' => $run->target, 'purpose' => $run->purpose, 'status' => $run->status,
            'cases_total' => $run->cases_total, 'passed' => $run->passed, 'failed' => $run->failed, 'errors' => $run->errors, 'regressions' => $run->regressions,
            'version_number' => $run->version_number, 'draft_changes' => $run->draft_changes,
            'created_at' => $run->created_at?->toIso8601String(), 'finished_at' => $run->finished_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public static function presentCase(AgentTestCase $case): array
    {
        return [
            'id' => $case->publicId(), 'name' => $case->name, 'messages' => array_values((array) $case->messages),
            'criteria' => array_values((array) ($case->criteria ?? [])), 'situation' => (object) ($case->situation ?? []),
            'expect' => $case->expectations(), 'status' => $case->status, 'origin' => $case->origin,
            'from_chat' => $case->source_conversation_id !== null,
            'last_result' => $case->last_result, 'last_run_at' => $case->last_run_at?->toIso8601String(),
            'updated_at' => $case->updated_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public static function presentResult(AgentTestResult $result): array
    {
        return [
            'target' => $result->target, 'status' => $result->status, 'error' => $result->error,
            'transcript' => array_values((array) ($result->transcript ?? [])), 'verdicts' => array_values((array) ($result->verdicts ?? [])),
            'checks' => array_values((array) ($result->checks ?? [])), 'summary' => (object) ($result->summary ?? []),
        ];
    }
}
