<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Support;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\WhatsAppInteractive;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use Illuminate\Support\Facades\DB;

/**
 * «¿Cómo te atendimos?» por WhatsApp, Messenger e Instagram (0.47.0, competencia.md punto 3, modulos.md M11): **la**
 * regla de la encuesta al cerrar un chat y de su respuesta. El chat de la web tiene la suya en la ventana del chat
 * (`WebChat::rate`), con la misma atribución.
 *
 * - **Cuándo sale** (`due`): con `ServiceLevel` `rating.enabled`, al cerrar una persona o la IA (no el sistema ni el
 *   cierre por inactividad), en `CHANNELS`, a un cliente (`ContactRelationship::alerts`) que escribió y al que le
 *   respondimos en ese ciclo, y como mucho una vez cada `GAP_DAYS` días por persona. Sale `DELAY_SECONDS` después del
 *   cierre (`SendChatRating`), así «Deshacer» la frena.
 * - **El mensaje:** tres botones (`SCORES`: 5, 3 y 1); sin botones, el despachador los numera y la respuesta escrita
 *   vuelve como el mismo toque (`InboundHandler::numberedChoice`).
 * - **La respuesta** (`answer`, desde `OnInboundMessage` antes de reabrir el chat): dentro de `ANSWER_HOURS` desde la
 *   pregunta, una por pregunta; queda como `visitor_rating` (1 a 5, como la del chat de la web) con `user` (la persona
 *   que atendió) y `ai` (solo la IA respondió), no reabre el chat ni despierta a la IA. Una calificación mala (`BAD`)
 *   avisa a esa persona.
 */
final class ChatRating
{
    public const CHANNELS = ['whatsapp', 'messenger', 'instagram'];

    /** El ID del botón → la calificación (de 1 a 5, como la del chat de la web). */
    public const SCORES = ['csat:5' => 5, 'csat:3' => 3, 'csat:1' => 1];

    public const GAP_DAYS = 3;

    public const ANSWER_HOURS = 24;

    public const DELAY_SECONDS = 60;

    /** Hasta esta calificación se avisa a quien atendió. */
    public const BAD = 2;

    public const ASKED = 'rating_asked';

    /** La clave del mensaje empieza como la de las respuestas automáticas: el agente y el aprendizaje no la cuentan. */
    public const KEY_PREFIX = 'auto:rating:';

    /** Actores que no son una persona del equipo. */
    private const NOT_PEOPLE = ['ai', 'auto', 'system', 'contact', 'api'];

    /** ¿Se pregunta al cerrar este chat? `actor` es quien lo cerró. */
    public static function due(Workspace $workspace, Conversation $conversation, string $actor): bool
    {
        if (! ServiceLevel::of($workspace)['rating']['enabled'] || in_array($actor, ['system', 'auto'], true) || $conversation->contact_id === null) {
            return false;
        }
        $account = $conversation->channel_account_id !== null ? ChannelAccount::query()->find($conversation->channel_account_id) : null;
        if ($account === null || ! in_array($account->channel->value, self::CHANNELS, true)) {
            return false;
        }
        $contact = Contact::query()->find($conversation->contact_id);
        if ($contact === null || ! ContactRelationship::alerts($contact->relationship)) {
            return false;
        }
        if (array_diff(self::actors($conversation), ['system']) === []) {
            return false; // ni una persona ni la IA le respondieron en este ciclo
        }

        return ! ConversationEvent::query()->where('kind', self::ASKED)->where('created_at', '>=', now()->subDays(self::GAP_DAYS))
            ->whereIn('conversation_id', Conversation::query()->where('contact_id', $conversation->contact_id)->select('id'))->exists();
    }

    /**
     * A quién se atribuye: `ai` si solo la IA escribió en el ciclo; si escribió una persona, quien cerró (si es una
     * persona) o quien tiene el chat.
     *
     * @return array{user?: string, ai: bool}
     */
    public static function attribution(Conversation $conversation, ?string $closer = null): array
    {
        $actors = self::actors($conversation);
        $people = array_values(array_diff($actors, self::NOT_PEOPLE));
        if ($people === []) {
            return ['ai' => in_array('ai', $actors, true)];
        }
        $user = $closer !== null && ! in_array($closer, self::NOT_PEOPLE, true) && preg_match('/^[0-9A-Za-z]{26}$/', $closer) === 1
            ? $closer : $conversation->assignee_id;

        return array_filter(['user' => $user !== null ? PrefixedId::encode(User::ID_PREFIX, $user) : null], fn ($v) => $v !== null) + ['ai' => false];
    }

    /** Quién cerró el chat en el ciclo en curso (el actor del último cambio a `closed`), o null. */
    public static function closer(Conversation $conversation): ?string
    {
        $actor = ConversationEvent::query()->where('conversation_id', $conversation->id)->where('kind', 'status')
            ->whereRaw("JSON_VALUE(data, '$.to') = 'closed'")->latest('id')->value('actor');

        return is_string($actor) ? $actor : null;
    }

    /** ¿Se cerró junto con otros (0.88.0)? Entonces no se le pregunta, tampoco si vuelve al chat de la web. */
    public static function unasked(Conversation $conversation): bool
    {
        $closing = ConversationEvent::query()->where('conversation_id', $conversation->id)->where('kind', 'status')
            ->whereRaw("JSON_VALUE(data, '$.to') = 'closed'")->latest('id')->first(['id', 'data']);

        return ($closing->data['survey'] ?? null) === false;
    }

    /** @return array{text: string, interactive: array<string, mixed>} */
    public static function question(): array
    {
        $interactive = WhatsAppInteractive::buttons(__('¿Cómo te atendimos? Tu respuesta nos ayuda a mejorar.'), [
            ['id' => 'csat:5', 'title' => __('😀 Muy bien')],
            ['id' => 'csat:3', 'title' => __('😐 Regular')],
            ['id' => 'csat:1', 'title' => __('😞 Mal')],
        ]);

        return ['text' => WhatsAppInteractive::asText($interactive), 'interactive' => $interactive];
    }

    /** La calificación de un toque (o de la respuesta numerada que lo reemplaza), o null. */
    public static function score(mixed $buttonPayload): ?int
    {
        return is_string($buttonPayload) ? (self::SCORES[$buttonPayload] ?? null) : null;
    }

    /**
     * Guarda la respuesta si hay una pregunta abierta en este chat. Devuelve la calificación guardada o null (no había
     * pregunta, ya pasó el tiempo o ya respondió esa).
     */
    public static function answer(Workspace $workspace, Conversation $conversation, int $score): ?ConversationEvent
    {
        $ask = ConversationEvent::query()->where('conversation_id', $conversation->id)->where('kind', self::ASKED)
            ->where('created_at', '>=', now()->subHours(self::ANSWER_HOURS))->latest('id')->first();
        if ($ask === null) {
            return null;
        }
        $answered = ConversationEvent::query()->where('conversation_id', $conversation->id)->where('kind', 'visitor_rating')
            ->where('id', '>', $ask->id)->exists();
        if ($answered) {
            return null;
        }
        $data = (array) $ask->data;
        $event = ConversationEvent::record($workspace->id, $conversation->id, 'visitor_rating', 'contact', array_filter([
            'score' => $score,
            'user' => is_string($data['user'] ?? null) ? $data['user'] : null,
            'ai' => (bool) ($data['ai'] ?? false),
            'via' => 'buttons',
        ], fn ($v) => $v !== null));
        event(new InboxUpdated($workspace->id, $conversation->publicId(), 'rating', $conversation->assignee_id));

        return $event;
    }

    /**
     * El entrante es la respuesta a la encuesta (lo llama `OnInboundMessage` antes de tocar el chat): guarda la
     * calificación, deja el chat cerrado como estaba (quien guardó el entrante lo pasó a `open`), da las gracias y, si es
     * mala, avisa a quien atendió. Devuelve false si el mensaje no es una respuesta a una pregunta abierta: entonces sigue
     * como cualquier entrante.
     */
    public static function reply(Workspace $workspace, Conversation $conversation, Message $message): bool
    {
        $score = self::score(((array) $message->payload)['button_payload'] ?? null);
        $rated = $score !== null ? self::answer($workspace, $conversation, $score) : null;
        if ($score === null || $rated === null) {
            return false;
        }
        if ($conversation->resolved_at !== null && $conversation->status !== 'closed') {
            $conversation->forceFill(['status' => 'closed'])->save();
        }
        if ($conversation->contact_id !== null) {
            $account = $conversation->channel_account_id !== null ? ChannelAccount::query()->find($conversation->channel_account_id) : null;
            $result = app(MessageDispatcher::class)->dispatch(new OutboundMessage(
                $workspace->id, $conversation->contact_id, $account?->channel instanceof Channel ? $account->channel : Channel::WhatsApp,
                MessageKind::Service, 'inbox', sourceId: $conversation->id,
                context: ['text' => $score > self::BAD ? __('¡Gracias por contarnos! Aquí estamos cuando nos necesites.') : __('Gracias por contarnos. Lo vamos a revisar para atenderte mejor.')],
                idempotencyKey: self::KEY_PREFIX.'thanks:'.$message->id, channelAccountId: $conversation->channel_account_id,
            ));
            if ($result->sent() && $result->messageId !== null) {
                Message::query()->whereKey($result->messageId)->update(['conversation_id' => $conversation->id]);
                ConversationEvent::record($workspace->id, $conversation->id, 'message', AutoReply::ACTOR, [
                    'message' => PrefixedId::encode(Message::ID_PREFIX, $result->messageId), 'type' => 'text', 'auto' => 'rating',
                ]);
            }
        }
        if ($score <= self::BAD) {
            $data = (array) $rated->data;
            $user = is_string($data['user'] ?? null) ? PrefixedId::decode(User::ID_PREFIX, $data['user']) : null;
            $targets = $user !== null ? [$user] : InboxAlerts::targets($workspace, $conversation->assignee_id, $conversation->team_id);
            if ($targets !== []) {
                DeliverTeamNotice::for($workspace, new TeamNotice(
                    kind: 'conversation.bad_rating', group: 'conversations', title: __(':name calificó mal la atención', ['name' => ChatPreview::name($conversation)]),
                    body: __('Revisa el chat y escríbele si hace falta.'), path: 'bandeja/'.$conversation->publicId(),
                    dedupe: 'conversation:'.$conversation->id.':rating:'.$rated->id, subjectType: 'conversation', subjectId: $conversation->id,
                    userIds: array_values($targets), contactId: $conversation->contact_id,
                ));
            }
        }

        return true;
    }

    /**
     * Quiénes escribieron en el ciclo en curso (los actores de los eventos `message` después del último `opened`; un chat
     * de antes sin ese evento, desde `opened_at`), sin las respuestas automáticas. Por el ID del evento y no por la hora:
     * una respuesta del ciclo anterior en el mismo segundo no cuenta.
     *
     * @return list<string>
     */
    private static function actors(Conversation $conversation): array
    {
        $events = fn () => DB::table('conversation_events')->where('workspace_id', $conversation->workspace_id)->where('conversation_id', $conversation->id);
        $openedId = $events()->where('kind', 'opened')->max('id');
        $opened = $conversation->getAttribute('opened_at');

        $actors = $events()->where('kind', 'message')->where('actor', '!=', 'auto')
            ->when($openedId !== null, fn ($q) => $q->where('id', '>', $openedId), fn ($q) => $q->when($opened !== null, fn ($q) => $q->where('created_at', '>=', $opened)))
            ->distinct()->pluck('actor')->map(fn ($a) => (string) $a)->all();

        return array_values($actors);
    }
}
