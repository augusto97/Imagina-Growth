<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Features\Classifiers;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Data\ClassificationContext;
use App\Domain\Inbox\Events\InboundMessageReceived;
use App\Domain\Inbox\LostSales\LostSales;
use App\Domain\Inbox\Support\AgentWake;
use App\Domain\Inbox\Support\ChatRating;
use App\Domain\Inbox\Support\NothingToAnswer;
use App\Domain\Inbox\Support\PersonalTalk;
use App\Domain\Inbox\Tasks\EndChatTask;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Email\Mailbox\MailIdentity;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Sending\UnsubscribeService;
use App\Domain\Messaging\Support\SharedContent;
use App\Domain\Segments\Support\SegmentSignals;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Clasifica cada entrante que no fue una palabra de baja (cola `ai`), con el contexto
 * de la conversación y del contacto (lote 0.4.2), y deja la intención y su confianza en
 * `conversations.intent` e `intent_confidence`. Si la IA lee una baja con confianza de 0,8 o
 * más, revoca el marketing de ese canal por el mismo camino que las palabras clave
 * (`UnsubscribeService`, `via` keyword, con la evidencia `detected_by: ai`) y lo
 * confirma; con menos confianza nunca revoca: marca la conversación para que la
 * revise una persona (etiqueta `revisar_baja`). Una nota de voz se clasifica por su
 * transcripción (0.16.0, `TranscribeVoiceNote` la vuelve a pasar por aquí) y una baja
 * leída de una transcripción tampoco revoca: también queda para revisar. Si corrige un chat que estaba leído como
 * personal (0.84.0), la IA y el vigilante que habían callado arrancan (`AgentWake`). Dice además si la persona espera algo
 * (0.96.3, `NothingToAnswer`): un «gracias» no deja el chat en «Necesitan a una persona».
 */
final class ClassifyInboundMessage implements ShouldQueue
{
    public const OPT_OUT_CONFIDENCE = 0.8;

    public const REVIEW_LABEL = 'revisar_baja';

    /** Etiqueta de una conversación que parece personal (familia o amigos): la bandeja pregunta «¿Es personal?». */
    public const PERSONAL_LABEL = 'posible_personal';

    public const PERSONAL_CONFIDENCE = PersonalTalk::CONFIDENCE;

    /** Lo que se lee de un correo. */
    private const MAIL_TEXT = 2000;

    public string $queue = 'ai:live';

    /** Intentos del worker; explícitos para no depender del supervisor de Horizon (perfil pequeño). */
    public int $tries = 3;

    public function __construct(
        private readonly InboundClassifier $classifier,
        private readonly UnsubscribeService $unsubscribe,
        private readonly CurrentWorkspace $current,
    ) {}

    public function handle(InboundMessageReceived $event): void
    {
        if ($event->optedOutByKeyword) {
            return;
        }
        $workspace = Workspace::query()->find($event->workspaceId);
        if ($workspace === null) {
            return;
        }
        $this->current->run($workspace, function () use ($workspace, $event): void {
            $message = Message::query()->find($event->messageId);
            $text = is_array($message?->payload) ? trim((string) ($message->payload['text'] ?? '')) : '';
            // Una nota de voz se clasifica por su transcripción (0.16.0); una baja que se leyó ahí nunca revoca sola.
            $heard = $text === '' && is_array($message?->payload) ? SharedContent::heard($message->payload) : null;
            $text = $heard ?? $text;
            // Un correo (0.96.0) puede ser muy largo: lo que quiere la persona se sabe con el comienzo.
            $text = $message?->channel === Channel::Email ? mb_substr($text, 0, self::MAIL_TEXT) : $text;
            // La respuesta a «¿Cómo te atendimos?» (0.47.0) no dice nada del chat: no se clasifica ni gasta IA. Tampoco un
            // mensaje del chat de la web por encima de sus topes (0.67.0, B2, `WebChatGuard`: `no_ai`).
            if ($message === null || $text === '' || ChatRating::score(((array) $message->payload)['button_payload'] ?? null) !== null
                || (((array) $message->payload)['no_ai'] ?? false) === true) {
                return;
            }
            $conversation = $event->conversationId !== null ? Conversation::query()->find($event->conversationId) : null;
            $contact = $message->contact_id !== null ? Contact::query()->find($message->contact_id) : null;
            $result = $this->classifier->classify($workspace->id, $text, ClassificationContext::for($conversation, $contact, $message->id));
            $wasPersonal = $conversation !== null && PersonalTalk::inChat($conversation);
            $conversation?->forceFill(['intent' => $result->intent, 'intent_confidence' => round($result->confidence, 2)]);
            // «Ventas que se quedaron en los chats» (0.50.0): la hora del último mensaje con intención de compra clara.
            // Nunca se borra: una queja o un «gracias» después no quitan que quiso comprar.
            if ($conversation !== null && $result->intent === 'purchase' && $result->confidence >= LostSales::PURCHASE_CONFIDENCE) {
                $conversation->forceFill(['purchase_intent_at' => $message->created_at ?? now()]);
            }
            $conversation?->save();
            // Parece un familiar o un amigo y nadie dijo qué es: la bandeja lo propone con «¿Es personal?» (nunca se marca solo).
            if ($conversation !== null && $result->intent === 'personal' && $result->confidence >= self::PERSONAL_CONFIDENCE
                && $contact !== null && $contact->getAttribute('relationship') === null && ! in_array(self::PERSONAL_LABEL, (array) $conversation->labels, true)) {
                $conversation->forceFill(['labels' => array_values([...((array) $conversation->labels), self::PERSONAL_LABEL])])->save();
            }
            // Se había tomado por una charla personal (0.84.0): una nota de voz que, al escucharla, pide algo. La IA y el
            // vigilante que callaron arrancan ahora.
            if ($wasPersonal && ! $result->optOut() && ! PersonalTalk::inChat($conversation)) {
                $this->wake($workspace, $conversation, $contact, $message);
            }
            // Se despidió o dio las gracias y no espera nada (0.96.3): sale de los que necesitan a una persona.
            if ($conversation !== null && ! $result->optOut()) {
                NothingToAnswer::read($workspace, $conversation, $contact, $message, $result);
            }
            // La intención (y la etiqueta) del chat cambian los grupos según los chats (0.32.0, K5).
            SegmentSignals::chatChanged($workspace->id, $message->contact_id);
            // La baja de quien estaba copiado en el correo de otra persona (0.96.0) no es la de ella.
            if (! $result->optOut() || $result->source !== 'ai' || MailIdentity::byGuest($message)) {
                return;
            }
            if ($result->confidence >= self::OPT_OUT_CONFIDENCE && $heard === null) {
                $this->optOut($workspace, $message, $conversation, $result->confidence);

                return;
            }
            if ($conversation !== null) {
                $labels = array_values(array_unique([...((array) $conversation->labels), self::REVIEW_LABEL]));
                $conversation->forceFill(['labels' => $labels])->save();
                self::event($workspace->id, $conversation->id, 'label', ['label' => self::REVIEW_LABEL, 'confidence' => $result->confidence]);
            }
        });
    }

    /** Lo que `OnInboundMessage` habría hecho con este mensaje, si sigue siendo el último y nadie lo ha respondido. */
    private function wake(Workspace $workspace, Conversation $conversation, ?Contact $contact, Message $message): void
    {
        $relation = ContactRelationship::contactFlags($contact);
        $account = ChannelAccount::query()->find($conversation->channel_account_id);
        if (! $relation['ai'] || $conversation->status === 'closed' || $conversation->isBlocked() || $conversation->awaiting_since === null
            || ($account !== null && ! $account->acceptsSends())
            || Message::query()->where('conversation_id', $conversation->id)->asked()->where('id', '>', $message->id)->exists()) {
            return;
        }
        AgentWake::for($workspace, $conversation, $message, AgentSettings::current($workspace->id), $relation['alerts']);
    }

    private function optOut(Workspace $workspace, Message $inbound, ?Conversation $conversation, float $confidence): void
    {
        $channel = $inbound->channel->value;
        $last = Message::query()->where('contact_id', $inbound->contact_id)->where('direction', 'out')->where('channel', $channel)
            ->where('kind', MessageKind::Marketing->value)->latest('created_at')->first();
        $revoked = $this->unsubscribe->unsubscribe($workspace, (string) $inbound->contact_id, $channel, 'channel', 'keyword', $last,
            ['detected_by' => 'ai', 'confidence' => round($confidence, 2), 'inbound_message_id' => $inbound->publicId()]);
        if ($conversation !== null) {
            self::event($workspace->id, $conversation->id, 'status', ['optout' => true, 'detected_by' => 'ai', 'revoked' => $revoked]);
            app(EndChatTask::class)->inChat($conversation, 'opt_out'); // una acción en curso (0.79.0) no sigue escribiéndole
        }
        if ($revoked === []) {
            return;
        }
        try {
            app(MessageDispatcher::class)->dispatch(new OutboundMessage(
                $workspace->id, (string) $inbound->contact_id, $inbound->channel, MessageKind::Service, 'system',
                context: ['text' => __('Listo, ya no te enviaremos promociones por este medio. Si fue un error, escríbenos.')],
                channelAccountId: $inbound->channel_account_id, conversationId: $inbound->conversation_id,
            ));
        } catch (Throwable $e) {
            report($e);
            Log::warning('igr.ai.optout_confirm_failed', ['message' => $inbound->id]);
        }
    }

    /** @param array<string, mixed> $data */
    private static function event(string $workspaceId, string $conversationId, string $kind, array $data): void
    {
        DB::table('conversation_events')->insert([
            'workspace_id' => $workspaceId, 'conversation_id' => $conversationId, 'kind' => $kind, 'actor' => 'ai',
            'data' => json_encode($data), 'created_at' => now(),
        ]);
    }
}
