<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Http;

use App\Domain\Services\Leads\Models\LeadPipeline;
use App\Domain\Services\Leads\Support\StageRules;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\User;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * «Configurar etapa» del embudo (0.46.0, modulos.md M18): lo que hace la IA en esa etapa, sus preguntas en orden,
 * cuándo pasa a ella, a los cuántos días un lead está quieto y si es la etapa de lead calificado para Meta. Solo etapas
 * abiertas y con `manageServices`, como el resto del embudo.
 */
final class LeadStageRulesController
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly RecordAuditLog $audit) {}

    /** PUT leads/pipelines/{pipeline}/stages/{stage} */
    public function update(Request $request, string $pipeline, string $stage): JsonResponse
    {
        Gate::authorize('ws.manageServices');
        $p = LeadPipeline::findByPublicId($pipeline) ?? abort(404);
        $found = $p->stage($stage) ?? abort(404);
        if ($found['kind'] !== 'open') {
            throw ValidationException::withMessages(['stage' => __('Ganado y perdido no llevan reglas: ahí la IA no trabaja la venta.')]);
        }
        $data = $request->validate([
            'goal' => ['nullable', 'string', 'max:'.StageRules::GOAL_MAX],
            'questions' => ['nullable', 'array', 'max:'.StageRules::QUESTIONS_MAX],
            'questions.*' => ['nullable', 'string', 'max:'.StageRules::QUESTION_MAX],
            'advance_when' => ['nullable', 'string', 'max:'.StageRules::ADVANCE_MAX],
            'stale_days' => ['nullable', 'integer', 'min:1', 'max:'.StageRules::STALE_MAX],
            'qualified' => ['nullable', 'boolean'],
        ]);
        $qualified = array_key_exists('qualified', $data) && $data['qualified'] !== null ? (bool) $data['qualified'] : null;
        $rule = StageRules::rule($data);
        DB::transaction(function () use ($p, $stage, $rule, $qualified): void {
            /** @var LeadPipeline $locked */
            $locked = LeadPipeline::query()->whereKey($p->id)->lockForUpdate()->firstOrFail();
            $locked->forceFill(['stage_rules' => StageRules::withStage($locked, $stage, $rule, $qualified)])->save();
            $p->setRawAttributes($locked->getAttributes(), true);
        });
        /** @var User $user */
        $user = $request->user();
        $this->audit->handle('lead.stage_rules_saved', $p, [
            'stage' => $stage,
            'goal' => $rule['goal'] !== null,
            'questions' => count($rule['questions']),
            'advance_when' => $rule['advance_when'] !== null,
            'stale_days' => $rule['stale_days'],
            'qualified' => StageRules::qualifiedStage($p) === $stage,
        ], $this->current->id(), null, $user->id);

        return response()->json([
            'stage' => $stage,
            'rules' => StageRules::present($p, $stage),
            'qualified_stage' => StageRules::qualifiedStage($p),
        ]);
    }
}
