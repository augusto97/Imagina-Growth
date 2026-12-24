<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Jobs;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Inbox\Actions\HeldSends;
use App\Domain\Inbox\Support\ChatPreview;
use App\Domain\Inbox\Support\InboxAlerts;
use App\Domain\Inbox\Support\PersonalTalk;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Support\AiNoReply;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * «La IA no respondió» (0.16.0): un rato después de cada mensaje que la IA debía contestar sola
 * (`igr-ai.agent.no_reply_notice_seconds`, 90 s por defecto; 0 lo apaga), revisa si el cliente sigue sin respuesta y,
 * si `AiNoReply` dice por qué, avisa al equipo (`conversation.no_reply`, una vez por mensaje) para que alguien tome el
 * chat. Si ya llegó otro mensaje, no hace nada: el trabajo de ese mensaje es el que mira. El rato se cuenta desde que le
 * toca a la IA (0.77.0): si espera unos minutos al equipo, antes de eso no hay nada que avisar.
 */
final class WatchUnansweredChat implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 2;

    public int $timeout = 30;

    /** Cuántas veces ha vuelto a mirar porque alguien ya escribió y todavía lo puede deshacer (0.88.0, `HeldSends`). */
    public int $held = 0;

    public function __construct(public string $workspaceIdValue, public string $conversationId, public string $messageId)
    {
        $this->onQueue('default');
    }

    /**
     * Lo programa `OnInboundMessage` cuando la IA va a atender el chat sola; no hace nada con el aviso apagado.
     *
     * @param  int  $aiDelay  los segundos que la IA espera antes de responder (`AgentAttention::delay`)
     */
    public static function schedule(Conversation $conversation, Message $message, int $aiDelay = 0): void
    {
        $seconds = (int) config('igr-ai.agent.no_reply_notice_seconds', 90);
        if ($seconds > 0 && $conversation->ai_mode === 'auto') {
            self::dispatch($conversation->workspace_id, $conversation->id, $message->id)->delay($aiDelay + $seconds);
        }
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

    public function handle(): void
    {
        $conversation = Conversation::query()->find($this->conversationId);
        $workspace = Workspace::query()->find($this->workspaceIdValue);
        if ($conversation === null || $workspace === null) {
            return;
        }
        $last = Message::query()->where('conversation_id', $conversation->id)->where('direction', 'in')->orderByDesc('id')->value('id');
        if ($last !== $this->messageId) {
            return;
        }
        $noReply = AiNoReply::for($conversation, AgentSettings::current($conversation->workspace_id), $workspace);
        // Mientras Meta reconecta el número (0.75.0) no hay a quién mandar a responder: al dueño se le avisa si tarda horas.
        if ($noReply === null || in_array($noReply['reason'], ['reconnecting', 'channel_off'], true)) {
            return;
        }
        $contact = $conversation->contact_id !== null ? Contact::query()->find($conversation->contact_id) : null;
        // Con la familia, el equipo o una charla leída como personal (0.84.0) nadie espera a la IA.
        if (($contact !== null && ! ContactRelationship::alerts($contact->relationship)) || PersonalTalk::inChat($conversation)) {
            return;
        }
        // Alguien del equipo ya le está contestando (0.88.0): si lo deshace, sigue sin respuesta y se avisa.
        if ($this->held < HeldSends::LOOKS && HeldSends::pending($conversation->id)) {
            $again = new self($this->workspaceIdValue, $this->conversationId, $this->messageId);
            $again->held = $this->held + 1;
            dispatch($again)->delay(HeldSends::LOOK_SECONDS);

            return;
        }
        $targets = InboxAlerts::targets($workspace, $conversation->assignee_id, $conversation->team_id);
        if ($targets === []) {
            return;
        }
        DeliverTeamNotice::for($workspace, new TeamNotice(
            kind: 'conversation.no_reply', group: 'conversations', title: __(':name espera respuesta', ['name' => ChatPreview::name($conversation)]),
            body: self::reasonText($noReply['reason']),
            path: 'bandeja/'.$conversation->publicId(),
            dedupe: 'message:'.$this->messageId.':no_reply', subjectType: 'conversation', subjectId: $conversation->id,
            userIds: array_values($targets), contactId: $conversation->contact_id, quoteChat: $conversation->id,
        ));
    }

    /** El motivo en palabras para el aviso (la bandeja lo dice con sus propios textos). */
    public static function reasonText(string $reason): string
    {
        return match ($reason) {
            'team_hours' => __('La IA no responde en el horario del equipo. Tómalo tú.'),
            'no_balance' => __('La IA se quedó sin saldo este mes. Tómalo tú.'),
            'own_budget' => __('Se llegó al tope de este mes de la clave de IA. Tómalo tú.'),
            'ai_disabled' => __('La IA está apagada en la plataforma. Tómalo tú.'),
            'provider' => __('La IA no pudo responder por una falla del proveedor. Tómalo tú.'),
            'understanding' => __('La IA sigue escuchando o mirando lo que mandó. Revísalo.'),
            'unreadable' => __('La IA no pudo entender lo que mandó. Tómalo tú.'),
            'window_closed' => __('La ventana de 24 horas de WhatsApp se cerró: hace falta una plantilla.'),
            'not_customer' => __('La IA no responde a este contacto. Tómalo tú.'),
            'blocked' => __('La IA no envió su respuesta porque no pasó la revisión. Tómalo tú.'),
            default => __('La IA todavía no le responde. Tómalo tú.'),
        };
    }
}
