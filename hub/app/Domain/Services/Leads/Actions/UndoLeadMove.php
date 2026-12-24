<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Actions;

use App\Domain\Services\Leads\Close\StageFill;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadActivity;
use App\Domain\Services\Leads\Support\LeadEvents;
use App\Domain\Services\Leads\Support\LeadScorer;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * «Deshacer» después de mover un lead (0.84.0, modulos.md M18): queda como estaba antes, con su fecha, su valor y su pedido
 * (`before` de la actividad, que guarda `ChangeLeadStage`). Solo quien lo movió, en los `MINUTES` minutos siguientes y si nadie lo ha
 * movido después. No corre automatizaciones ni avisa a los anuncios: solo los sistemas conectados por webhook se enteran de la etapa
 * en la que quedó. En los reportes del embudo es como si no hubiera pasado (`stage_undone`). Los datos que se llenaron al moverlo (0.92.0,
 * `before.fill`) también vuelven a como estaban, menos lo que alguien cambió después.
 */
final class UndoLeadMove
{
    public const MINUTES = 10;

    public function __construct(private readonly LeadEvents $events) {}

    public function handle(Workspace $workspace, Lead $lead, string $userId): Lead
    {
        return DB::transaction(function () use ($workspace, $lead, $userId): Lead {
            ChangeLeadStage::reread($lead);
            $last = LeadActivity::query()->where('lead_id', $lead->id)->where('kind', 'stage')->orderByDesc('id')->first();
            $before = $last?->data['before'] ?? null;
            if ($last === null || ! is_array($before) || $last->actor !== $userId || ($last->data['to'] ?? null) !== $lead->stage || $last->created_at->lt(now()->subMinutes(self::MINUTES))) {
                throw ValidationException::withMessages(['stage' => __('Ya no se puede deshacer: muévelo tú a la etapa que quieras.')]);
            }
            $from = $lead->stage;
            $lead->setRawAttributes(array_merge($lead->getAttributes(), array_intersect_key($before, array_flip(ChangeLeadStage::STATE))));
            if (is_string($before['fill'] ?? null)) {
                StageFill::revert($workspace, $lead, $before['fill']);
            }
            $lead->last_activity_at = now();
            $lead->save();
            $last->forceFill(['kind' => 'stage_undone'])->save();
            if ($lead->isOpen()) {
                LeadScorer::mirror($lead);
            }
            $this->events->stageRestored($workspace, $lead, $from, (string) $last->id);

            return $lead;
        });
    }
}
