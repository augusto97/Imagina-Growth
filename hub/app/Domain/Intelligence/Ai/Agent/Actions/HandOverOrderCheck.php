<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Actions;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Actions\UpdateConversation;
use App\Domain\Inbox\Jobs\RunConversationAgent;
use App\Domain\Inbox\Models\ConversationNote;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Inbox\Support\ChatPreview;
use App\Domain\Inbox\Support\InboxAlerts;
use App\Domain\Intelligence\Ai\Agent\Jobs\TellTeamAnswer;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\OrderCheck;
use App\Domain\Intelligence\Ai\Agent\Orders\OrderChecks;
use App\Domain\Intelligence\Ai\Agent\Orders\OrderNews;
use App\Domain\Intelligence\Ai\Agent\Orders\OrderState;
use App\Domain\Intelligence\Ai\Agent\Support\AgentAttention;
use App\Domain\Intelligence\Ai\Agent\Support\AiServiceMessage;
use App\Domain\Intelligence\Ai\Agent\Support\TeamQuestions;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Lo que el agente quedó de avisar de un pedido y ya no puede cumplir él (0.87.0, docs/diseno/agente-pregunta-equipo.md §3): le queda a
 * una persona, con lo que hay que decirle a la vista y un solo aviso.
 *
 * - `news`: hay novedad y la IA no se la puede contar (pasaron las 24 horas, una persona tiene el chat, el canal falla o el pedido ya
 *   no está en la tienda).
 * - `noNews`: se acabaron las revisiones y no hubo novedad. La persona se entera, sin inventarle nada, y el equipo lo revisa.
 */
final class HandOverOrderCheck
{
    public function __construct(private readonly UpdateConversation $update, private readonly AiServiceMessage $messages) {}

    /**
     * @param  list<OrderNews>  $news
     * @param  string  $reason  window | taken | channel | gone
     */
    public function news(Conversation $c, array $news, string $reason): void
    {
        // Solo lo que todavía estaba pendiente: el aviso no sale dos veces.
        $news = array_values(array_filter($news, fn (OrderNews $n) => $n->check !== null && OrderChecks::settleAs($n->check, 'team', $reason)));
        if ($news === []) {
            return;
        }
        $first = $news[0];
        $said = implode(' · ', array_map(fn (OrderNews $n) => __('el pedido :number :news', ['number' => $n->order->number, 'news' => $n->brief()]), $news));
        $name = ChatPreview::name($c);
        $title = $reason === 'gone' ? __('Revisa el pedido :number de :name', ['number' => $first->order->number, 'name' => $name])
            : __('Avísale a :name de su pedido :number: :news', ['name' => $name, 'number' => $first->order->number, 'news' => $first->brief(false)]);
        $body = match ($reason) {
            'window' => self::byTemplate($c) ? __('La IA quedó de avisarle y ya pasaron 24 horas desde su último mensaje. Envíale una plantilla.')
                : __('La IA quedó de avisarle, pero ya pasaron 24 horas desde su último mensaje y no le puede escribir.'),
            'gone' => __('La IA quedó de avisarle y ese pedido ya no aparece en la tienda.'),
            'channel' => __('La IA quedó de avisarle y el mensaje no salió.'),
            default => __('La IA quedó de avisarle y el chat lo atiende una persona.'),
        };
        $ids = array_map(fn (OrderNews $n) => (string) $n->check?->id, $news);
        try {
            $this->leave($c, __('La IA quedó de avisarle: :news.', ['news' => $said]), $reason, $title, $body, 'order-news:'.$ids[0]);
        } catch (Throwable $e) {
            // Nadie se enteró: la siguiente revisión lo intenta otra vez.
            OrderCheck::query()->whereKey($ids)->where('status', 'team')->update(['status' => 'pending', 'reason' => null, 'telling_at' => null]);

            throw $e;
        }
    }

    /**
     * No hubo novedad en las 20 horas: se le dice y el chat pasa a una persona. Con el candado de las respuestas del chat.
     *
     * @param  OrderState|null  $now  cómo está el pedido; null si la tienda no contestó
     * @return string `handoff`, `closed` (ya no hay a quién decirle), `busy` (ahora no se puede: más tarde) o `skipped` (ya no estaba pendiente)
     */
    public function noNews(OrderCheck $check, ?OrderState $now): string
    {
        $lock = Cache::lock('igr-agent:conversation:'.$check->conversation_id, 60);
        if (! $lock->get()) {
            return 'busy';
        }
        try {
            return $this->giveUp($check, $now);
        } finally {
            $lock->release();
        }
    }

    private function giveUp(OrderCheck $check, ?OrderState $now): string
    {
        $c = Conversation::query()->find($check->conversation_id);
        if ($c === null || $c->isBlocked()) {
            OrderChecks::settleAs($check, 'canceled');

            return 'closed';
        }
        $why = self::blocked($c);
        // Acaba de escribir: primero le contesta su turno, que ya sabe de la promesa.
        if ($why === null && $c->status !== 'closed' && $c->ai_hold !== 'review' && RunConversationAgent::waiting($c) !== null) {
            return 'busy';
        }
        $workspace = Workspace::query()->findOrFail($c->workspace_id);
        // La novedad llegó mientras se le preguntaba a la tienda: la cuenta la siguiente revisión.
        if (OrderChecks::newsOf($workspace, [$check]) !== []) {
            return 'busy';
        }
        if (! OrderChecks::settleAs($check, 'expired', $now !== null ? 'same' : 'unknown')) {
            return 'skipped';
        }
        try {
            if ($why === null) {
                $this->messages->send($c, self::lateText($check, $now, $workspace), OrderChecks::key($check, 'late'));
            }
            $state = $now === null ? __('la tienda no contestó y no se pudo revisar') : __('sigue en «:label»', ['label' => $now->label]);
            $this->leave($c, __('La IA quedó de avisarle del pedido :number y no hubo novedad: :state.', ['number' => $check->order_number, 'state' => $state]), $why ?? 'same',
                __('Revisa el pedido :number de :name', ['number' => $check->order_number, 'name' => ChatPreview::name($c)]),
                $why === null ? __('La IA quedó de avisarle y no hubo novedad. Ya le dijo que tu equipo lo revisa.') : __('La IA quedó de avisarle y no hubo novedad.'), 'order-late:'.$check->id);
        } catch (Throwable $e) {
            // Quedó de avisarle y nadie se enteró: se intenta otra vez. El mensaje lleva su clave y no sale dos veces.
            OrderCheck::query()->whereKey($check->id)->where('status', 'expired')->update(['status' => 'pending', 'reason' => null]);

            throw $e;
        }

        return 'handoff';
    }

    /**
     * Por qué la IA no le puede escribir a la persona en este chat, o null si puede. Un chat cerrado no se lo impide: la promesa sigue.
     * Que la IA no esté tampoco: eso sale con un texto fijo.
     */
    public static function blocked(Conversation $c): ?string
    {
        $now = $c;
        if ($c->status === 'closed' && $c->ai_hold !== 'person') {
            // Al cerrarse se suelta la pausa del equipo: vale lo que dicen los ajustes, salvo que alguien haya apagado la IA en ese chat.
            $now = (clone $c)->forceFill(['ai_mode' => AgentAttention::settingsMode(AgentSettings::current($c->workspace_id), $c, Contact::query()->find($c->contact_id))]);
        }
        $why = TellTeamAnswer::blocked($now);

        return $why === 'ai' ? null : $why;
    }

    /** «Todavía no ha salido», con lo que la tienda dice; si no contestó, sin afirmar nada. */
    public static function lateText(OrderCheck $check, ?OrderState $now, Workspace $workspace): string
    {
        $number = ['number' => $check->order_number];
        $said = match (true) {
            $now === null => __('No he podido revisar tu pedido :number.', $number),
            $check->waiting_for === 'payment' => __('Te cuento de tu pedido :number: el pago todavía no aparece.', $number),
            $check->waiting_for === 'status' => __('Te cuento de tu pedido :number: sigue en «:label».', $number + ['label' => $now->label]),
            $now->shipment === null || $now->shipment === 'created' => __('Te cuento de tu pedido :number: todavía no ha salido, sigue en «:label».', $number + ['label' => $now->label]),
            default => __('Te cuento de tu pedido :number: todavía no aparece entregado.', $number),
        };
        $when = TeamQuestions::backWords($workspace);

        return $said.' '.($when !== null ? __('Le pedí al equipo que lo revise y te escriben por aquí :when.', ['when' => $when]) : __('Le pedí al equipo que lo revise y te escriben por aquí.'));
    }

    /** Lo que hay que decirle queda como nota, el chat vuelve a esperar y se avisa una vez a quien lo tiene o a quienes atienden. */
    private function leave(Conversation $c, string $summary, string $reason, string $title, string $body, string $dedupe): void
    {
        $workspace = Workspace::query()->findOrFail($c->workspace_id);
        if ($c->status === 'closed') {
            $this->update->status($c, 'open', 'ai');
            AgentAttention::refresh($c, Contact::query()->find($c->contact_id), AgentSettings::current($c->workspace_id), true);
            $c->save();
        }
        // Si una persona ya lo tiene, o hay algo en curso en el chat, no se le quita: solo se le cuenta.
        if ($reason === 'taken' || $c->ai_mode !== 'auto' || in_array($c->ai_hold, ['review', 'task'], true)) {
            ConversationNote::query()->create(['workspace_id' => $c->workspace_id, 'conversation_id' => $c->id, 'user_id' => null, 'body' => mb_substr($summary, 0, 600)]);
            TeamQuestions::waits($c);
            event(new InboxUpdated($c->workspace_id, $c->publicId(), 'note', $c->assignee_id));
        } else {
            $this->update->handoff($c, OrderChecks::REASON, 'ai', $summary, keepAi: true, notify: false);
        }
        $targets = InboxAlerts::targets($workspace, $c->assignee_id, $c->team_id);
        if ($targets === []) {
            return;
        }
        $template = $reason === 'window' && self::byTemplate($c);
        DeliverTeamNotice::for($workspace, new TeamNotice(
            kind: 'agent.order_news', group: 'conversations', title: $title, body: $body, path: 'bandeja/'.$c->publicId().'?accion='.($template ? 'plantilla' : 'responder'),
            dedupe: 'conversation:'.$c->id.':'.$dedupe, subjectType: 'conversation', subjectId: $c->id, userIds: array_values($targets), contactId: $c->contact_id,
            pushActions: [$template ? ['action' => 'template', 'title' => __('Enviar plantilla')] : ['action' => 'reply', 'title' => __('Responder')]],
        ));
    }

    /** Pasadas las 24 horas, por WhatsApp solo se le escribe con una plantilla aprobada. */
    private static function byTemplate(Conversation $c): bool
    {
        return ChannelAccount::query()->find($c->channel_account_id)?->channel === Channel::WhatsApp;
    }
}
