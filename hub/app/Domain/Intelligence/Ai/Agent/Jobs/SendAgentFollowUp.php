<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Jobs;

use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Intelligence\Ai\Agent\FollowUp\FollowUpPlan;
use App\Domain\Intelligence\Ai\Agent\FollowUp\FollowUpRoute;
use App\Domain\Intelligence\Ai\Agent\FollowUp\FollowUpSchedule;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\SalesAgent;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConfig;
use App\Domain\Intelligence\Ai\Agent\Support\AgentFollowUp;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;

/**
 * Un seguimiento del agente (0.10.0): vuelve a revisar que el chat lo siga necesitando (el cliente pudo responder
 * mientras esperaba en la cola), elige por dónde sale (`FollowUpRoute`) y le pide a la IA el mensaje
 * (`SalesAgent::followUp`). Con el mismo candado que las respuestas del chat, para no escribir dos veces a la vez.
 *
 * Si todavía no se puede (es de noche, domingo o festivo, o ya recibió su mensaje de hoy) queda para cuando se pueda; si
 * no hay por dónde (sin permiso y pasadas las 24 horas), no se llama a la IA.
 */
final class SendAgentFollowUp implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Cuántas veces se intenta un seguimiento que el canal rechaza. */
    private const MAX_UNSENT = 3;

    public int $tries = 1;

    public int $timeout = 150;

    public function __construct(public string $workspaceIdValue, public string $conversationId)
    {
        $this->onQueue('ai');
    }

    public function workspaceId(): string
    {
        return $this->workspaceIdValue;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new SetWorkspaceContext];
    }

    public function handle(SalesAgent $agent): void
    {
        try {
            Cache::lock('igr-agent:conversation:'.$this->conversationId, 170)->block(30, function () use ($agent): void {
                $conversation = Conversation::query()->find($this->conversationId);
                $workspace = Workspace::query()->find($this->workspaceIdValue);
                if ($conversation === null || $workspace === null) {
                    return;
                }
                $rules = AgentFollowUp::rules(AgentConfig::published($workspace->id), $conversation);
                $now = CarbonImmutable::now();
                $plan = FollowUpPlan::for($workspace, $conversation, $rules, $now);
                if (! $plan->due($now) || $plan->contact === null) {
                    return;
                }
                $day = FollowUpSchedule::daytime($now, FollowUpPlan::timezone($workspace, $plan->contact));
                if ($day->greaterThan($now)) {
                    AgentFollowUp::later($conversation, $rules, $day, $now);

                    return;
                }
                $route = FollowUpRoute::pick($workspace, $conversation, $plan->contact, $rules, $now);
                if ($route->via === null || $route->until !== null) {
                    AgentFollowUp::later($conversation, $rules, $route->until ?? $now->addHours(6), $now);

                    return;
                }
                $turn = $agent->followUp($conversation, $plan, $route, $route->asksPermission($workspace, $conversation, $plan, $rules, $now));
                if ($turn->handoff_reason === 'follow_up_denied') {
                    $this->unsent($conversation, $rules, $now);
                }
            });
        } catch (LockTimeoutException) {
            // El chat está respondiendo ahora: el seguimiento ya no hace falta.
        }
    }

    /**
     * La IA lo escribió y no salió (el canal lo rechazó). Se intenta otra vez más tarde; a la tercera se detiene, para no
     * gastar una respuesta de la IA cada pocas horas en un chat al que no se puede escribir.
     *
     * @param  array<string, mixed>  $rules
     */
    private function unsent(Conversation $conversation, array $rules, CarbonImmutable $now): void
    {
        $tries = AgentTurn::query()->where('conversation_id', $conversation->id)->where('handoff_reason', 'follow_up_denied')
            ->where('created_at', '>=', $conversation->last_outbound_at ?? $now->subWeek())->count();
        if ($tries >= self::MAX_UNSENT) {
            ConversationEvent::record($conversation->workspace_id, $conversation->id, FollowUpPlan::OFF, 'ai', ['reason' => 'unsent']);

            return;
        }
        AgentFollowUp::later($conversation, $rules, $now->addHours(6), $now);
    }
}
