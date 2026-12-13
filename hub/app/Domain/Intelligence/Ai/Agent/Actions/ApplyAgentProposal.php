<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Actions;

use App\Domain\Intelligence\Ai\Agent\Models\AgentProposal;
use App\Domain\Intelligence\Ai\Agent\Support\KnowledgeInventory;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * El dueño elige una opción de lo que el agente propuso para ordenar lo que sabe (0.14.0, inteligencia.md §6.11) y se
 * aplica junta, en una transacción: primero lo que se borra, después lo que se cambia y al final lo que se crea. Si algo
 * de lo que toca cambió desde que se propuso, no se aplica (`stale`): el dueño vuelve a revisar.
 *
 * Lo que se cambia pasa por ApplyKnowledgeChanges (las mismas acciones de siempre: SaveKnowledgeSource, SaveAgentLesson
 * y la ficha con su tope de palabras). Lo que cambia la revisión no dispara otra revisión: la huella de lo revisado se
 * pone al día. Desde la 0.38.0 también llegan aquí los cambios que manda a revisión quien entrena al agente sin
 * administrar la bandeja (`taught`).
 */
final class ApplyAgentProposal
{
    public function __construct(
        private readonly ApplyKnowledgeChanges $changes,
        private readonly RecordAuditLog $audit,
    ) {}

    public function apply(Workspace $workspace, AgentProposal $proposal, int $option, string $userId): AgentProposal
    {
        if ($proposal->status !== 'pending') {
            throw ValidationException::withMessages(['proposal' => __('Esta propuesta ya no está pendiente.')]);
        }
        if (! ReviewAgentKnowledge::stillValid($workspace, $proposal)) {
            $proposal->forceFill(['status' => 'stale'])->save();
            throw ValidationException::withMessages(['proposal' => __('Algo de esto cambió desde que lo revisé. Vuelve a revisar para ver lo que queda por ordenar.')]);
        }
        $chosen = $proposal->options[$option] ?? throw ValidationException::withMessages(['option' => __('Elige una opción.')]);
        $before = KnowledgeInventory::fingerprint($workspace);
        $changes = array_values((array) ($chosen['changes'] ?? []));
        // Lo que se manda a revisión desde «Entrenar» (0.38.0) crea sus reglas como de entrenamiento.
        $this->changes->handle($workspace, $changes, $userId, $proposal->kind === 'taught' ? 'training' : 'review');

        $proposal->forceFill(['status' => 'applied', 'chosen' => $option, 'resolved_by' => $userId, 'resolved_at' => Carbon::now()])->save();
        TrainAgent::proposalResolved($proposal);
        // Lo que se cambió aquí ya está revisado: no hace falta otra revisión solo por esto.
        if (Cache::get(ReviewAgentKnowledge::fingerprintKey($workspace->id)) === $before) {
            Cache::forever(ReviewAgentKnowledge::fingerprintKey($workspace->id), KnowledgeInventory::fingerprint($workspace));
        }
        $this->audit->handle('agent.proposal_applied', null, ['proposal' => $proposal->publicId(), 'kind' => $proposal->kind, 'option' => $option, 'changes' => count($changes)],
            $workspace->id, null, $userId);

        return $proposal;
    }

    public function dismiss(Workspace $workspace, AgentProposal $proposal, string $userId): AgentProposal
    {
        if (! in_array($proposal->status, ['pending', 'stale'], true)) {
            return $proposal;
        }
        $proposal->forceFill(['status' => 'dismissed', 'resolved_by' => $userId, 'resolved_at' => Carbon::now()])->save();
        TrainAgent::proposalResolved($proposal);
        $this->audit->handle('agent.proposal_dismissed', null, ['proposal' => $proposal->publicId(), 'kind' => $proposal->kind], $workspace->id, null, $userId);

        return $proposal;
    }
}
