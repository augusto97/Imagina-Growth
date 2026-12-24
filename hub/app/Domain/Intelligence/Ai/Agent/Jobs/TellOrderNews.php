<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Jobs;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Actions\UpdateConversation;
use App\Domain\Inbox\Jobs\RunConversationAgent;
use App\Domain\Intelligence\Ai\Agent\Actions\HandOverOrderCheck;
use App\Domain\Intelligence\Ai\Agent\FollowUp\FollowUpPlan;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\OrderCheck;
use App\Domain\Intelligence\Ai\Agent\Orders\OrderChecks;
use App\Domain\Intelligence\Ai\Agent\Orders\OrderCheckTimes;
use App\Domain\Intelligence\Ai\Agent\Orders\OrderNews;
use App\Domain\Intelligence\Ai\Agent\SalesAgent;
use App\Domain\Intelligence\Ai\Agent\Support\AgentAttention;
use App\Domain\Intelligence\Ai\Agent\Support\AgentNews;
use App\Domain\Intelligence\Ai\Agent\Support\AiServiceMessage;
use App\Domain\Intelligence\Ai\Support\AiAvailability;
use App\Domain\Intelligence\Ai\Support\AiDeadline;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;

/**
 * El agente le cuenta a la persona la novedad del pedido que quedó de avisarle (0.87.0, cola `ai:live`,
 * docs/diseno/agente-pregunta-equipo.md §3). Lo manda `igr:agent:order-checks` cuando la hay.
 *
 * Con el mismo candado que las respuestas del chat, para que no reciba dos veces lo mismo. Si acaba de escribir, le contesta el turno
 * de su mensaje, que ya lleva la novedad. Si la IA no está, no tiene cupo o no lo escribe bien, sale un texto fijo con los datos de la
 * tienda: la novedad es cierta y no necesita que nadie la redacte. Si no se le puede escribir, le queda a una persona
 * (`HandOverOrderCheck`). Si algo falla a mitad de camino, la siguiente revisión lo vuelve a intentar.
 */
final class TellOrderNews implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = 150;

    public int $backoff = 10;

    /** Mientras tanto la revisión no manda otro. */
    public const BUSY_MINUTES = 15;

    private const AI_SECONDS = 130;

    /** Con otra respuesta de este chat en curso, o si la persona acaba de escribir: en cuántos segundos vuelve a mirar. */
    private const WAIT_SECONDS = 8;

    /** Cuántas veces vuelve a mirar antes de dejárselo a la siguiente revisión. */
    private const LOOKS = 30;

    public function __construct(public string $workspaceIdValue, public string $checkId, public int $looks = 0)
    {
        $this->onQueue('ai:live');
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

    public function handle(SalesAgent $agent, HandOverOrderCheck $hand, AiServiceMessage $messages, UpdateConversation $update): void
    {
        $check = OrderCheck::query()->find($this->checkId);
        if ($check === null || $check->status !== 'pending') {
            return;
        }
        $lock = Cache::lock('igr-agent:conversation:'.$check->conversation_id, 170);
        $again = true;
        if ($lock->get()) {
            try {
                $again = AiDeadline::within(self::AI_SECONDS, fn () => $this->run($check->conversation_id, $agent, $hand, $messages, $update));
            } finally {
                $lock->release();
            }
        }
        // Ya sin el candado: con la cola en el mismo proceso se esperarían a sí mismos.
        if ($again && $this->looks < self::LOOKS) {
            dispatch((new self($this->workspaceIdValue, $this->checkId, $this->looks + 1))->delay(self::WAIT_SECONDS));
        }
    }

    /** @return bool si hay que volver a mirar en unos segundos */
    private function run(string $conversationId, SalesAgent $agent, HandOverOrderCheck $hand, AiServiceMessage $messages, UpdateConversation $update): bool
    {
        $c = Conversation::query()->find($conversationId);
        if ($c === null || $c->isBlocked()) {
            OrderChecks::cancel($conversationId);

            return false;
        }
        $workspace = Workspace::query()->findOrFail($c->workspace_id);
        if (! OrderCheckTimes::isDay(CarbonImmutable::now(), FollowUpPlan::timezone($workspace, Contact::query()->find($c->contact_id)))) {
            return false; // la primera revisión de la mañana
        }
        [$news, $maySkip] = OrderChecks::ready($workspace, $c->id);
        $gone = array_values(array_filter($news, fn (OrderNews $n) => $n->kind === OrderNews::GONE));
        $hand->news($c, $gone, 'gone');
        $news = array_values(array_filter($news, fn (OrderNews $n) => $n->kind !== OrderNews::GONE));
        if ($news === []) {
            return false;
        }
        $why = HandOverOrderCheck::blocked($c);
        if ($why !== null) {
            $hand->news($c, $news, $why);

            return false;
        }
        if ($c->status !== 'closed') {
            // Acaba de escribir: su turno le contesta todo junto. Si no le toca a la IA, se lo cuenta la persona que le conteste.
            if ($c->ai_hold !== 'review' && RunConversationAgent::waiting($c) !== null) {
                if (AgentAttention::delay($c, AgentSettings::current($c->workspace_id), $workspace) !== null) {
                    return true;
                }
                $hand->news($c, $news, 'taken');

                return false;
            }
            if (! app(AiAvailability::class)->blocked($c->workspace_id)) {
                $turn = $agent->comeBack($c, AgentNews::orders($news, $maySkip));
                $c->refresh();
                if ($turn->status === 'replied') {
                    return false;
                }
                if ($turn->status === 'skipped') {
                    foreach ($news as $n) {
                        $n->check !== null && OrderChecks::settleAs($n->check, 'already_told');
                    }

                    return false;
                }
                // Escribió la persona o alguien del equipo mientras redactaba: se mira otra vez cómo quedó.
                if ($turn->status === 'superseded' || $c->status === 'closed' || $c->ai_mode !== 'auto' || ($c->ai_hold !== 'review' && RunConversationAgent::waiting($c) !== null)) {
                    return true;
                }
                if ($turn->status === 'blocked' || $turn->handoff_reason === 'send_denied') {
                    $hand->news($c, $news, $turn->status === 'blocked' ? 'window' : 'channel');

                    return false;
                }
            }
        }
        // Sin la IA (o en un chat que ya se cerró): los datos de la tienda, tal cual.
        foreach ($news as $n) {
            if ($n->check === null) {
                continue;
            }
            $sent = $messages->send($c, $n->text(), OrderChecks::key($n->check, 'news'));
            if ($sent !== null) {
                OrderChecks::settleAs($n->check, 'told');
                $update->aiBack($c, OrderChecks::REASON);
            } else {
                $hand->news($c, [$n], 'channel');
            }
        }

        return false;
    }
}
