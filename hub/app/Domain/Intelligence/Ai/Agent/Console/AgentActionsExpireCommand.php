<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Console;

use App\Domain\Inbox\Actions\UpdateConversation;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Intelligence\Ai\Agent\Actions\DecideApproval;
use App\Domain\Intelligence\Ai\Agent\Models\AgentActionRun;
use App\Domain\Intelligence\Ai\Agent\Models\TeamQuestion;
use App\Domain\Intelligence\Ai\Agent\Support\AiServiceMessage;
use App\Domain\Intelligence\Ai\Agent\Support\TeamQuestions;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Console\Command;
use Throwable;

/**
 * Cada 5 minutos (0.22.0, docs/diseno/acciones-revisor.md §3.2): las acciones que cambian algo y esperaban la
 * confirmación del cliente pasan a `expired` al vencer (`igr-ai.actions.confirm_minutes`). Un «sí» que llega después ya
 * no llama al sistema del negocio (`ActionConfirmationReply` también lo revisa por la hora).
 *
 * Y las que el cliente **sí** confirmó, o las que el agente hace solo (0.90.0), y se quedaron sin resultado (0.81.0, el servidor se cortó a mitad de la llamada):
 * quedan `failed` con `no_result` y el chat pasa al equipo. No se repiten: pudieron haber llegado al otro sistema. Si la autorizó
 * alguien del equipo (0.90.0), el chat pasa primero a esa persona.
 */
final class AgentActionsExpireCommand extends Command
{
    /** Una llamada tarda segundos (`ActionCaller`, y su trabajo como mucho un minuto): con esto ya no va a terminar. */
    private const STUCK_MINUTES = 5;

    protected $signature = 'igr:agent:actions-expire';

    protected $description = 'Vence las confirmaciones que nadie respondió y pasa al equipo las acciones confirmadas que quedaron sin resultado';

    public function handle(CurrentWorkspace $current, AiServiceMessage $messages, UpdateConversation $update): int
    {
        $total = 0;
        do {
            $ids = AgentActionRun::withoutWorkspaceScope()->where('status', 'awaiting_confirmation')->where('expires_at', '<=', now())
                ->orderBy('expires_at')->limit(500)->pluck('id')->all();
            if ($ids !== []) {
                $total += AgentActionRun::withoutWorkspaceScope()->whereIn('id', $ids)->where('status', 'awaiting_confirmation')
                    ->update(['status' => 'expired', 'updated_at' => now()]);
            }
        } while (count($ids) === 500);
        $this->line("Confirmaciones vencidas: {$total}");

        $stuck = 0;
        $runs = AgentActionRun::withoutWorkspaceScope()->where('status', 'confirmed')->where('confirmed_at', '<=', now()->subMinutes(self::STUCK_MINUTES))
            ->orderBy('confirmed_at')->limit(200)->get();
        foreach ($runs->groupBy('workspace_id') as $workspaceId => $mine) {
            $workspace = Workspace::query()->find($workspaceId);
            if ($workspace === null) {
                continue;
            }
            $current->run($workspace, function () use ($mine, $messages, $update, &$stuck): void {
                foreach ($mine as $run) {
                    try {
                        $stuck += $this->giveUp($run, $messages, $update) ? 1 : 0;
                    } catch (Throwable $e) {
                        report($e);
                    }
                }
            });
        }
        $this->line("Confirmadas sin resultado: {$stuck}");

        return self::SUCCESS;
    }

    private function giveUp(AgentActionRun $run, AiServiceMessage $messages, UpdateConversation $update): bool
    {
        // Condicionado al estado: si la llamada alcanzó a terminar, manda lo que ella dejó.
        $taken = AgentActionRun::query()->whereKey($run->id)->where('status', 'confirmed')->update(['status' => 'failed', 'error' => 'no_result', 'updated_at' => now()]);
        $conversation = $taken > 0 && $run->conversation_id !== null ? Conversation::query()->find($run->conversation_id) : null;
        if ($conversation === null) {
            return $taken > 0;
        }
        $run->refresh();
        ConversationEvent::record($conversation->workspace_id, $conversation->id, 'action', $run->decided_by ?? 'ai', AgentActionRun::eventData($run));
        // La autorizó alguien del equipo (0.90.0): la petición deja de decir que se está haciendo.
        $asked = $run->decided_by !== null ? TeamQuestion::query()->where('run_id', $run->id)->where('outcome', 'doing')->first() : null;
        if ($asked !== null) {
            $asked->forceFill(['outcome' => 'closed', 'answer' => __('No supimos si quedó hecho.'), 'proposal' => ['unsure' => true] + (array) $asked->proposal])->save();
            TeamQuestions::record($asked, 'team_answered', (string) $run->decided_by);
        }
        // Las de días atrás solo quedan anotadas: al actualizar no se le escribe a nadie por algo viejo.
        if ($run->confirmed_at === null || $run->confirmed_at->lt(now()->subDay())) {
            return true;
        }
        if ($asked !== null) {
            DecideApproval::unsure($conversation, $run, (string) ($asked->proposal['system'] ?? __('tu sistema')), $messages, $update);
            TeamQuestions::updated($conversation);

            return true;
        }
        $messages->send($conversation, __('No pude comprobar si quedó hecho; una persona del equipo lo revisa y te escribe.'), 'agent:act:stuck:'.$run->id);
        $update->handoff($conversation, 'action_failed', 'ai', $run->confirmation_message_id !== null
            ? __('El cliente confirmó «:action» y no supimos si quedó hecho. Revísalo en tu sistema antes de repetirlo: pudo haber llegado.', ['action' => $run->action_name])
            : __('El agente iba a hacer «:action» y no supimos si quedó hecho. Revísalo en tu sistema antes de repetirlo: pudo haber llegado.', ['action' => $run->action_name]));

        return true;
    }
}
