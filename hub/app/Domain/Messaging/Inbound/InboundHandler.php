<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Inbound;

use App\Analytics\Ch;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactIdentity;
use App\Domain\Contacts\Support\ContactName;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Contacts\Support\NewContact;
use App\Domain\Contacts\Support\PhoneContact;
use App\Domain\Inbox\Actions\AssignConversation;
use App\Domain\Inbox\Events\InboundHints;
use App\Domain\Inbox\Events\InboundMessageReceived;
use App\Domain\Inbox\Jobs\BlockAtProvider;
use App\Domain\Inbox\Models\ConversationNote;
use App\Domain\Inbox\Models\MessageAttachment;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Measurement\AdChats\AdChatOrigin;
use App\Domain\Messaging\Channels\Data\InboundMessage;
use App\Domain\Messaging\Channels\ImaginaWhats\ImaginaWhatsContactNames;
use App\Domain\Messaging\Coexistence\BusinessAppContacts;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Forms\Support\ChatFormReplies;
use App\Domain\Messaging\Jobs\FetchQuotedMessage;
use App\Domain\Messaging\Jobs\FetchSocialProfile;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\InboundEmail;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\OtherAssistant\OtherAssistantSignals;
use App\Domain\Messaging\Sending\UnsubscribeService;
use App\Domain\Messaging\Support\AdFreeWindow;
use App\Domain\Messaging\Support\CatalogOrder;
use App\Domain\Messaging\Support\ChatBlock;
use App\Domain\Messaging\Support\MessageEvents;
use App\Domain\Messaging\Support\MessagePayload;
use App\Domain\Messaging\Support\NumberedOptions;
use App\Domain\Messaging\Support\OpenChat;
use App\Domain\Messaging\Support\OptOutWords;
use App\Domain\Messaging\Support\ProviderMessages;
use App\Domain\Messaging\Support\SocialIdentity;
use App\Domain\Messaging\Support\WhatsAppUserId;
use App\Domain\Workspaces\Models\Workspace;
use App\Ingest\HubEvents;
use App\Support\Phone\Phone;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\RedisKey;
use Closure;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;
use Throwable;

/**
 * Mensaje entrante de WhatsApp, SMS, Messenger o Instagram (hub/CLAUDE.md §8); el del chat de la web entra por
 * `handleWeb` (0.21.0) y un correo, por `handleEmail` (0.96.0):
 *
 * - Busca al contacto por el teléfono (índice ciego) o, en Messenger e Instagram,
 *   por su PSID/IGSID en la página (SocialIdentity), o lo crea.
 * - Abre la ventana de 24 h de la conversación (WhatsApp, Messenger, Instagram).
 * - Marca como respondido el mensaje al que contesta, con el botón tocado
 *   («Confirmo», «Cancelar»), para que los flujos lo puedan esperar. En un canal
 *   sin botones, la respuesta escrita a opciones numeradas («2», el texto de la
 *   opción o la hora) cuenta como el botón (`NumberedOptions`, `option_reply`).
 * - Si trae el token del sitio (`ref: K7Q2`, eventos.md §6.3), vincula el número
 *   con el visitante anónimo del clic.
 * - Palabras de baja: revoca el marketing del canal y responde con una confirmación.
 * - Emite whatsapp.inbound (o social.inbound en Instagram y Messenger, 0.53.0) **sin el texto** (nunca se guarda en ClickHouse).
 *
 * Messenger e Instagram (0.69.9): un `referral` que llega solo (volvió a un chat que ya tenía desde un anuncio o un
 * enlace m.me o ig.me) se guarda para su próximo mensaje (`pendingReferral`); un mensaje en `standby` (el chat lo
 * controla otra app, como la bandeja de Meta) entra a la bandeja sin IA, sin respuesta automática y sin flujos; y a
 * quien sigue sin nombre (llegó por un comentario) se le vuelve a pedir el perfil cuando escribe.
 *
 * WhatsApp en `standby` (0.87.0, `OtherAssistant`): otro asistente tiene el chat en Meta. Se guarda y se ve igual, no contesta
 * nadie de aquí y no empieza automatizaciones; las que esperaban a la persona sí siguen, y BAJA se cumple sin confirmarla.
 */
final class InboundHandler
{
    /** Guardado, pero todavía sin todos sus pasos (0.84.0): al terminar pasa a `received`. */
    public const RECEIVING = 'receiving';

    /** Lo que dura la marca de «lo estoy guardando»: más que lo que puede durar una petición (60 s). */
    private const CLAIM_SECONDS = 90;

    public function __construct(
        private readonly CurrentWorkspace $current,
        private readonly HubEvents $hubEvents,
        private readonly MessageEvents $events,
        private readonly UnsubscribeService $unsubscribe,
        private readonly OtherAssistantSignals $otherAssistant,
    ) {}

    /** @param  bool  $old  llegó mucho después de que lo escribieron (0.77.0, `RecoverMissedInbound`): entra callado */
    public function handle(ChannelAccount $account, InboundMessage $in, bool $old = false): ?Message
    {
        $workspace = Workspace::query()->findOrFail($account->workspace_id);
        // Un mismo aviso que llega dos veces a la vez (el proveedor reintenta mientras el primero sigue en curso) entra
        // una sola vez (0.67.0, auditoría C11): se marca el ID del mensaje de esta cuenta mientras se guarda.
        $claim = $in->type !== 'reaction' && $in->providerMessageId !== '' ? self::claim($account, $in->providerMessageId) : null;
        if ($claim !== null && ! $claim->get()) {
            // Otro proceso lo tiene. Si ya quedó completo no falta nada; si no, el proveedor tiene que insistir (0.84.0): decirle
            // «ya está» lo perdía cuando ese proceso moría antes de guardarlo.
            if ($this->isComplete($account, $in->providerMessageId)) {
                return null;
            }
            throw new InboundRetry('Otro proceso está guardando este mensaje.');
        }
        try {
            return $this->inTurn($workspace, $account, $in->from !== '' ? $in->from : (string) $in->userId, fn (): ?Message => $this->receive($workspace, $account, $in, $old));
        } finally {
            $claim?->release(); // desde aquí manda la base: el mensaje ya está, o un reintento se vuelve a evaluar
        }
    }

    /**
     * Termina un mensaje que se guardó y se cortó (0.84.0, `RECEIVING`): los pasos que faltaban, sin repetir los que ya se hicieron.
     * Con `$quiet` (lleva mucho o falla cada vez) solo queda a la vista en su chat, sin despertar a la IA ni avisar. Devuelve
     * false si otro proceso ya lo tiene o ya no hacía falta. La usan el reintento del proveedor y `UnfinishedInbound`.
     */
    public function resume(ChannelAccount $account, Message $message, bool $quiet = false): bool
    {
        $claim = self::claim($account, (string) $message->provider_message_id);
        if (! $claim->get()) {
            return false;
        }
        try {
            $workspace = Workspace::query()->findOrFail($account->workspace_id);

            return $this->current->run($workspace, function () use ($workspace, $account, $message, $quiet): bool {
                $fresh = Message::query()->find($message->id);

                return $fresh !== null && $fresh->status === self::RECEIVING && $this->again($workspace, $account, $fresh, $quiet) !== null;
            });
        } finally {
            $claim->release();
        }
    }

    private static function claim(ChannelAccount $account, string $providerMessageId): Lock
    {
        return Cache::lock(RedisKey::for($account->workspace_id, 'inbound:'.$account->id.':'.sha1($providerMessageId)), self::CLAIM_SECONDS);
    }

    private function isComplete(ChannelAccount $account, string $providerMessageId): bool
    {
        return Message::withoutWorkspaceScope()->where('workspace_id', $account->workspace_id)->where('channel_account_id', $account->id)
            ->where('provider_message_id', $providerMessageId)->where('direction', 'in')->where('status', '!=', self::RECEIVING)->exists();
    }

    /** Los pasos que faltaban de un mensaje guardado a mitad, con lo que quedó guardado (`StoredInbound`). */
    private function again(Workspace $workspace, ChannelAccount $account, Message $message, bool $quiet): ?Message
    {
        $contact = Contact::query()->find($message->contact_id);
        for ($hops = 0; $contact !== null && is_string($contact->getAttribute('merged_into_id')) && $hops < 5; $hops++) {
            $contact = Contact::query()->find($contact->getAttribute('merged_into_id'));
        }
        if ($contact === null) {
            self::complete($message); // borraron a la persona mientras tanto

            return null;
        }
        $in = StoredInbound::of($message);
        if (! $quiet) {
            return $this->finish($workspace, $account, $contact, $message, $in, again: true);
        }
        if (self::optOutWord($account, $in) !== null) {
            $this->unsubscribe->unsubscribe($workspace, $contact->id, $account->channel->value, 'channel', 'keyword', null);
        }
        UnfinishedInbound::attach($message);
        $chat = $message->conversation_id !== null ? Conversation::query()->find($message->conversation_id) : null;
        if ($chat !== null && UnfinishedInbound::show($chat, [$message])) {
            event(new InboxUpdated($workspace->id, $chat->publicId(), 'inbound', $chat->assignee_id));
        }
        self::complete($message);

        return $message;
    }

    /** El mensaje quedó con todos sus pasos. Sin cambiar `updated_at` ni disparar nada: solo faltaba decirlo. */
    private static function complete(Message $message): void
    {
        Message::query()->whereKey($message->id)->where('status', self::RECEIVING)->toBase()->update(['status' => 'received']);
        $message->setAttribute('status', 'received');
        $message->syncOriginalAttribute('status');
    }

    /**
     * Los mensajes de una persona en una cuenta entran uno por uno (0.75.0): dos a la vez de alguien nuevo creaban dos chats o
     * dejaban uno sin chat. Si el turno no llega en unos segundos entra igual: la base no deja repetir a la persona ni el chat.
     *
     * @template T
     *
     * @param  Closure(): T  $receive
     * @return T
     */
    private function inTurn(Workspace $workspace, ChannelAccount $account, string $person, Closure $receive): mixed
    {
        $lock = Cache::lock(RedisKey::for($workspace->id, 'inbound:turn:'.$account->id.':'.sha1($person)), 30);
        $held = false;
        try {
            $held = (bool) $lock->block((int) config('igr-messaging.inbound_turn_seconds', 8));
        } catch (LockTimeoutException) {
            Log::warning('igr.messaging.inbound_turn_timeout', ['account' => $account->id]);
        }
        try {
            return $receive();
        } finally {
            if ($held) {
                $lock->release();
            }
        }
    }

    /**
     * El mensaje y su chat en una sola transacción (0.75.0): si uno falla no queda el otro, y el reintento del proveedor entra
     * como si fuera la primera vez.
     *
     * @param  array<string, mixed>  $attributes
     * @param  string|null  $signal  lo que el mensaje dice de quién contesta el número (0.87.0, `OtherAssistantSignals`)
     * @param  MailIn|null  $mail  un correo (0.96.0): va en el chat de su hilo, no en el único de la persona
     */
    private function store(ChannelAccount $account, Contact $contact, InboundMessage $in, array $attributes, ?string &$signal = null, ?MailIn $mail = null): Message
    {
        return DB::transaction(function () use ($account, $contact, $in, $attributes, &$signal, $mail): Message {
            $conversation = match (true) {
                $mail !== null => $mail->chat ?? OpenChat::for($account, $contact->id, thread: $mail->thread, subject: $mail->subject),
                $account->holdsChats() => OpenChat::for($account, $contact->id),
                default => null,
            };
            $signal = $conversation !== null ? OtherAssistantSignals::message($account, $conversation, $in) : null;
            $conversation?->fill(['status' => 'open', 'last_inbound_at' => $in->at, 'window_expires_at' => $in->at->addDay()])->save();

            return Message::query()->create([...$attributes, 'conversation_id' => $conversation?->id]);
        }, 3);
    }

    /**
     * Un mensaje de hace rato (0.77.0): queda en el chat con su hora, sin leer y esperando respuesta si nadie contestó después.
     * No despierta a la IA, a las automatizaciones ni a los mensajes automáticos (no hay `InboundMessageReceived` ni evento).
     * Una palabra de baja sí se cumple, sin mandar la confirmación.
     */
    private function storeOld(Workspace $workspace, ChannelAccount $account, Contact $contact, InboundMessage $in): Message
    {
        // Antes de guardar: con el mensaje ya guardado, un reintento del proveedor no vuelve a pasar por aquí (0.84.0).
        if (OptOutWords::clear($in->text) !== null) {
            $this->unsubscribe->unsubscribe($workspace, $contact->id, $account->channel->value, 'channel', 'keyword', null);
        }
        $text = $in->text ?? $in->caption;
        [$message, $chat, $reopened] = DB::transaction(function () use ($workspace, $account, $contact, $in, $text): array {
            $chat = OpenChat::for($account, $contact->id);
            $message = new Message([
                'workspace_id' => $workspace->id, 'contact_id' => $contact->id, 'conversation_id' => $chat->id, 'channel_account_id' => $account->id,
                'channel' => $account->channel, 'provider' => $account->provider, 'provider_message_id' => $in->providerMessageId,
                'direction' => 'in', 'kind' => MessageKind::Service, 'source_type' => 'inbox', 'status' => 'received', 'queued_at' => $in->at,
                'payload' => array_filter(['type' => $in->type, 'text' => $text, 'context_id' => $in->contextMessageId, 'context_from' => $in->contextFrom,
                    'media' => self::media($in),
                    'location' => $in->location, 'contacts' => $in->contacts, 'order' => $in->order !== null ? CatalogOrder::named($workspace->id, $in->order) : null,
                    'ad' => $in->ad, 'no_ai' => true, 'quiet' => true, 'late' => true,
                    'transcript' => $in->transcript !== null && trim($in->transcript) !== ''
                        ? ['status' => 'done', 'text' => mb_substr(trim($in->transcript), 0, 4000), 'provider' => $account->provider, 'at' => now()->toIso8601String()] : null], fn ($v) => $v !== null),
            ]);
            $message->setCreatedAt($in->at);
            $message->save();
            UnfinishedInbound::attach($message);
            if ($chat->last_inbound_at === null || $chat->last_inbound_at->lessThan($in->at)) {
                $chat->fill(['last_inbound_at' => $in->at, 'window_expires_at' => $in->at->addDay()]);
            }
            if ($chat->last_message_at === null || $chat->last_message_at->lessThan($in->at)) {
                $chat->fill(['last_message_at' => $in->at]);
            }
            $reopened = false;
            $answered = $chat->last_outbound_at !== null && $chat->last_outbound_at->greaterThanOrEqualTo($in->at);
            $closedAfter = $chat->resolved_at !== null && $chat->resolved_at->greaterThanOrEqualTo($in->at);
            if (! $answered && ! $closedAfter) {
                if ($chat->resolved_at !== null || $chat->opened_at === null) {
                    $reopened = true;
                    $chat->forceFill(['status' => 'open', 'opened_at' => $in->at, 'resolved_at' => null, 'first_response_seconds' => null, 'ai_routed_at' => null]);
                }
                $chat->forceFill(['unread_count' => (int) $chat->unread_count + 1, 'awaiting_since' => $chat->awaiting_since ?? $in->at]);
            }
            $chat->save();

            return [$message, $chat, $reopened];
        }, 3);
        $waits = $chat->awaiting_since !== null && ContactRelationship::contactFlags($contact)['alerts'];
        event(new InboxUpdated($workspace->id, $chat->publicId(), 'inbound', $waits ? app(AssignConversation::class)->auto($chat, [], $reopened) : $chat->assignee_id));

        return $message;
    }

    /**
     * Escribió alguien bloqueado (0.80.0, `ChatBlock`): queda guardado en su chat por si hay que mirarlo, y nada más. No reabre el
     * chat, no suma no leídos, no baja sus archivos, no avisa a nadie ni despierta a la IA o a las automatizaciones. Una palabra de
     * baja sí se cumple. Si en el canal todavía puede escribir, se intenta bloquear también allá.
     *
     * @param  array<string, mixed>  $more  lo demás que se guarda del mensaje (el asunto y los datos de un correo)
     */
    private function storeBlocked(Workspace $workspace, ChannelAccount $account, Contact $contact, Conversation $chat, InboundMessage $in, array $more = []): Message
    {
        if (self::optOutWord($account, $in) !== null) {
            $this->unsubscribe->unsubscribe($workspace, $contact->id, $account->channel->value, 'channel', 'keyword', null);
        }
        $message = new Message([
            'workspace_id' => $workspace->id, 'contact_id' => $contact->id, 'conversation_id' => $chat->id, 'channel_account_id' => $account->id,
            'channel' => $account->channel, 'provider' => $account->provider, 'provider_message_id' => $in->providerMessageId,
            'direction' => 'in', 'kind' => MessageKind::Service, 'source_type' => 'inbox', 'status' => 'received', 'queued_at' => $in->at,
            'payload' => array_filter(['type' => $in->type, 'text' => $in->text ?? $in->caption, 'context_id' => $in->contextMessageId,
                'location' => $in->location, 'contacts' => $in->contacts, 'order' => $in->order, 'no_ai' => true, 'quiet' => true] + $more, fn ($v) => $v !== null),
        ]);
        $message->save();
        OtherAssistantSignals::message($account, $chat, $in); // quién tiene el chat en Meta, por si lo desbloquean
        // La ventana de 24 horas sí se abre: al desbloquearla se le puede responder.
        if ($chat->last_inbound_at === null || $chat->last_inbound_at->lessThan($in->at)) {
            $chat->fill(['last_inbound_at' => $in->at, 'window_expires_at' => $in->at->addDay()]);
        }
        $chat->save();
        if (in_array($chat->blocked_scope, [ChatBlock::WINDOW, ChatBlock::FAILED], true)
            && Cache::add(RedisKey::for($workspace->id, 'block:retry:'.$chat->id), 1, now()->addHours(6))) {
            BlockAtProvider::dispatch($workspace->id, $chat->id)->afterCommit();
        }

        return $message;
    }

    private function receive(Workspace $workspace, ChannelAccount $account, InboundMessage $in, bool $old): ?Message
    {
        return $this->current->run($workspace, function () use ($workspace, $account, $in, $old): ?Message {
            if ($in->type === 'reaction') {
                $this->react($workspace, $account, $in);

                return null; // una reacción no es un mensaje nuevo: no abre la ventana ni despierta al agente
            }
            if ($in->type === 'referral') {
                if ($account->channel->isSocial()) {
                    $this->pendingReferral($workspace, $account, $in);
                }

                return null; // todavía no escribió nada: no es un mensaje
            }
            // El proveedor reintentó el webhook. Por cuenta: el ID de un proveedor (un número de Zender, por ejemplo) puede
            // coincidir con el de otro canal del mismo negocio y no por eso es el mismo mensaje.
            $known = Message::query()->where('channel_account_id', $account->id)->where('provider_message_id', $in->providerMessageId)->where('direction', 'in')->first();
            if ($known !== null) {
                // Se guardó, pero algo falló antes de quedar en la bandeja (0.84.0): este reintento hace lo que faltó.
                return $known->status === self::RECEIVING ? $this->again($workspace, $account, $known, $old) : null;
            }
            if ($account->channel->isSocial()) {
                $contact = $this->socialContact($workspace, $account, $in->from);
                if ($contact !== null) {
                    $in = $this->withPendingReferral($workspace, $account, $in);
                    $this->refreshSocialName($workspace, $account, $contact, $in->from);
                }
            } else {
                $e164 = $in->from !== '' ? Phone::toE164($in->from, strtoupper((string) ($workspace->country ?: 'CO'))) : null;
                $userId = $account->provider === 'meta_cloud' && WhatsAppUserId::valid($in->userId) ? (string) $in->userId : null;
                if ($e164 === null && $userId === null) {
                    Log::info('igr.messaging.inbound_without_address', ['account' => $account->id, 'type' => $in->type]);

                    return null;
                }
                // Sin número visible (nombre de usuario de WhatsApp, 0.69.9): el contacto va por su BSUID.
                $contact = $e164 !== null ? $this->contact($workspace, $e164) : WhatsAppUserId::contactFor($workspace, (string) $userId);
                if ($e164 !== null && $userId !== null) {
                    WhatsAppUserId::remember($workspace, $contact, $userId);
                }
                // El nombre que la persona puso en su WhatsApp (0.36.3): llena un contacto sin nombre, nunca pisa uno de verdad.
                ContactName::fromWhatsApp($contact, $in->profileName);
                // Por Imagina Whats, el nombre con el que el negocio la guardó en sus contactos (0.36.4), si le falta.
                ImaginaWhatsContactNames::afterInbound($account, $contact);
            }
            if ($contact === null) {
                return null;
            }
            $blocked = $account->holdsChats() ? ChatBlock::of($workspace->id, $account->id, $contact->id) : null;
            if ($blocked !== null) {
                return $this->storeBlocked($workspace, $account, $contact, $blocked, $in);
            }
            if ($old) {
                return $this->storeOld($workspace, $account, $contact, $in);
            }
            // Respuesta escrita a opciones numeradas (canales sin botones): vuelve como si hubiera tocado la opción. En
            // `standby` no: las opciones las puso otra app y lo que responde no es para Imagina Growth.
            $chosen = $in->standby ? null : $this->numberedChoice($account, $contact, $in);
            if ($chosen !== null) {
                $in = $in->withButtonPayload($chosen);
            }
            // La respuesta de un formulario de WhatsApp (0.52.0): un resumen legible en el chat y, al agendar, el mismo
            // toque de la agenda de siempre; las respuestas van cifradas en el mensaje.
            $form = $in->formReply !== null ? ChatFormReplies::translate($workspace, $contact, $in->formReply) : null;
            if ($form !== null) {
                $in = $in->withText($form['text'], $form['payload']);
            }
            // «No más», «para» o «cancelar» justo después de una promoción (0.75.0): no da de baja, pero la IA pregunta y el equipo se entera.
            $doubt = ! $in->standby && $in->buttonPayload === null && OptOutWords::doubtful($in->text) && self::lastWasPromotion($account, $contact);
            $message = $this->store($account, $contact, $in, [
                'workspace_id' => $workspace->id,
                'contact_id' => $contact->id,
                'channel_account_id' => $account->id,
                'channel' => $account->channel,
                'provider' => $account->provider,
                'provider_message_id' => $in->providerMessageId,
                'direction' => 'in',
                'kind' => MessageKind::Service,
                'source_type' => 'inbox',
                'status' => self::RECEIVING,
                'payload' => array_filter(['type' => $in->type, 'text' => $in->text ?? $in->caption, 'button_payload' => $in->buttonPayload,
                    'option_reply' => $chosen !== null ? true : null, 'context_id' => $in->contextMessageId, 'context_from' => $in->contextFrom,
                    'media' => self::media($in),
                    'location' => $in->location, 'contacts' => $in->contacts, 'form' => $form['form'] ?? null,
                    'order' => $in->order !== null ? CatalogOrder::named($workspace->id, $in->order) : null,
                    'transcript' => $in->transcript !== null && trim($in->transcript) !== ''
                        ? ['status' => 'done', 'text' => mb_substr(trim($in->transcript), 0, 4000), 'provider' => $account->provider, 'at' => now()->toIso8601String()] : null,
                    'ctwa_clid' => $in->ctwaClid, 'referral_source' => $in->referralSourceType,
                    // El anuncio (0.29.0, R4): en WhatsApp el `source_id` del clic; en Messenger e Instagram el del `referral`.
                    'referral_id' => $in->referralSourceId, 'ad' => $in->ad,
                    // Otra app controla el chat en Meta (0.69.9): el equipo lo ve, pero ni la IA ni la respuesta automática
                    // contestan (`OnInboundMessage`), porque Meta no deja enviar.
                    'standby' => $in->standby ? true : null, 'no_ai' => $in->standby ? true : null,
                    'optout_doubt' => $doubt ? true : null], fn ($v) => $v !== null),
                'queued_at' => $in->at,
            ], $signal);
            $this->otherAssistant->after($account, $signal !== null ? Conversation::query()->find($message->conversation_id) : null, $signal, visible: $in->standby);
            if ($account->channel->isSocial() && $in->referralSourceType !== null) {
                Cache::forget(self::referralKey($workspace, $account, $in->from)); // ya quedó en el mensaje: se usa una sola vez
            }

            return $this->finish($workspace, $account, $contact, $message, $in);
        });
    }

    /**
     * Lo que sigue después de guardar el mensaje: el origen, la respuesta que marca, la baja, los eventos y la bandeja. Si algo
     * falla aquí, el mensaje queda `RECEIVING` y el reintento vuelve a pasar por todos (0.84.0): cada paso se puede repetir.
     */
    private function finish(Workspace $workspace, ChannelAccount $account, Contact $contact, Message $message, InboundMessage $in, bool $again = false): Message
    {
        $keyword = null;
        if ($account->channel !== Channel::Web) {
            $keyword = $this->follow($workspace, $account, $contact, $message, $in);
        }
        // Bandeja, clasificador y agente de IA (Fase 4); se despacha después del commit.
        event(new InboundMessageReceived($workspace->id, $message->id, $message->conversation_id, $contact->id, $keyword !== null,
            InboundHints::of($account->channel, $in->text ?? $in->caption, $in->buttonPayload), $again));
        self::complete($message);

        return $message;
    }

    /** Lo de los canales de mensajería (no el chat de la web). Devuelve la palabra de baja, si la trae. */
    private function follow(Workspace $workspace, ChannelAccount $account, Contact $contact, Message $message, InboundMessage $in): ?string
    {
        $conversation = $message->conversation_id !== null ? Conversation::query()->find($message->conversation_id) : null;
        if ($conversation !== null) {
            // Ventana gratis de un anuncio de clic a WhatsApp (0.45.0): corre el plazo para responder.
            AdFreeWindow::entered($conversation, $account, $message);
        }
        // Del anuncio al chat y a la venta (0.29.0, R4): el chat que llegó de un anuncio queda contado.
        AdChatOrigin::record($message);

        // En `standby` no empieza ninguna automatización y la baja se cumple sin confirmarla: Meta no dejaría salir el mensaje.
        // De quien escribió copiado en el correo de otra persona (0.96.0), la baja es suya y no de la del chat: ya la cumplió `HandleInboundEmail`.
        $keyword = (((array) $message->payload)['mail']['guest'] ?? false) === true ? null : self::optOutWord($account, $in);
        $this->markReplied($workspace, $account, $contact, $message, $in, $keyword);
        $waRef = $account->channel === Channel::Email ? null : self::waRef($in->text); // en un correo, «ref: 4521» es de quien escribe
        if ($waRef !== null) {
            $this->linkVisitor($workspace, $contact, $waRef);
        }
        if ($keyword !== null) {
            $channel = $account->channel->value;
            $last = Message::query()->where('contact_id', $contact->id)->where('direction', 'out')->where('channel', $channel)
                ->where('kind', MessageKind::Marketing->value)->latest('created_at')->first();
            $revoked = $this->unsubscribe->unsubscribe($workspace, $contact->id, $channel, 'channel', 'keyword', $last);
            if ($revoked !== [] && ! $in->standby) {
                $this->confirm($workspace, $account, $contact, $message);
            }
        }
        if ((((array) $message->payload)['optout_doubt'] ?? false) === true) {
            $this->askAboutOptOut($workspace, $account, $contact, $message, $conversation);
        }
        if ($account->channel === Channel::WhatsApp) {
            $this->emitInbound($workspace, $account, $contact, $message, $in, $keyword, $waRef);
        } elseif (in_array($account->channel, [Channel::Messenger, Channel::Instagram], true) && ! $in->standby) {
            $this->emitSocial($workspace, $account, $contact, $message, $in);
        } elseif ($account->channel === Channel::Email && ! isset(((array) $message->payload)['mail']['other'])) {
            // El que es un chat porque alguien lo dijo (un aviso de un programa, uno reenviado) no empieza ninguna automatización: le contestaría sola.
            $this->emitEmail($workspace, $account, $contact, $message, $in);
        }
        FetchQuotedMessage::whenMissing($account, $message);

        return $keyword;
    }

    /**
     * Mensaje del chat de la web (0.21.0, docs/diseno/chat-web.md §3.2). El contacto ya lo resolvió quien llama
     * (`WebChatInbound`: sesión del sitio, la conversación del token, el visitante conocido o uno nuevo). La conversación
     * no tiene ventana (`ConversationWindow`), no hay palabras de baja (por aquí no sale marketing) y no marca como
     * respondido un mensaje de otro canal. Despierta a la bandeja y al agente como cualquier entrante.
     *
     * @param  array{url: string, title: string|null, type: string|null, product_id: string|null, key: string|null}|null  $page
     * @param  array{no_ai?: bool, quiet?: bool, card?: bool}  $flags
     */
    public function handleWeb(ChannelAccount $account, Contact $contact, InboundMessage $in, ?string $anonymousId, ?array $page, ?string $widgetId = null, array $flags = []): Message
    {
        $workspace = Workspace::query()->findOrFail($account->workspace_id);
        // El navegador puede repetir el envío mientras este sigue en curso (0.84.0): `resume` espera a que se suelte la marca.
        $claim = self::claim($account, $in->providerMessageId);
        $held = $claim->get();
        try {
            return $this->storeWeb($workspace, $account, $contact, $in, $anonymousId, $page, $widgetId, $flags);
        } finally {
            if ($held) {
                $claim->release();
            }
        }
    }

    /**
     * @param  array{url: string, title: string|null, type: string|null, product_id: string|null, key: string|null}|null  $page
     * @param  array{no_ai?: bool, quiet?: bool, card?: bool}  $flags
     */
    private function storeWeb(Workspace $workspace, ChannelAccount $account, Contact $contact, InboundMessage $in, ?string $anonymousId, ?array $page, ?string $widgetId, array $flags): Message
    {
        return $this->current->run($workspace, function () use ($workspace, $account, $contact, $in, $anonymousId, $page, $widgetId, $flags): Message {
            $blocked = ChatBlock::of($workspace->id, $account->id, $contact->id);
            if ($blocked !== null) {
                return $this->storeBlocked($workspace, $account, $contact, $blocked, $in);
            }
            // Respuesta escrita a opciones numeradas (agenda, calificación): vuelve como si hubiera tocado la opción.
            $chosen = $this->numberedChoice($account, $contact, $in);
            if ($chosen !== null) {
                $in = $in->withButtonPayload($chosen);
            }
            $message = $this->store($account, $contact, $in, [
                'workspace_id' => $workspace->id,
                'contact_id' => $contact->id,
                'channel_account_id' => $account->id,
                'channel' => Channel::Web,
                'provider' => $account->provider,
                'provider_message_id' => $in->providerMessageId,
                'direction' => 'in',
                'kind' => MessageKind::Service,
                'source_type' => 'inbox',
                'status' => self::RECEIVING,
                'payload' => array_filter(['type' => 'text', 'text' => $in->text, 'button_payload' => $in->buttonPayload,
                    'option_reply' => $chosen !== null ? true : null, 'aid' => $anonymousId, 'widget' => $widgetId,
                    'page' => $page !== null ? array_filter($page, fn ($v) => $v !== null) : null,
                    // 0.67.0 (B2, `WebChatGuard`): sin IA (`no_ai`) y sin avisos push al equipo (`quiet`).
                    'no_ai' => ($flags['no_ai'] ?? false) === true ? true : null, 'quiet' => ($flags['quiet'] ?? false) === true ? true : null,
                    // 0.90.0: su chat sabe mostrar la tarjeta para comprobar quién es.
                    'card' => ($flags['card'] ?? false) === true ? true : null], fn ($v) => $v !== null),
                'queued_at' => $in->at,
            ]);

            return $this->finish($workspace, $account, $contact, $message, $in);
        });
    }

    /**
     * Un correo de una persona (0.96.0, docs/diseno/correo-que-entra.md §3). Quién escribe y en qué hilo ya lo resolvió quien llama
     * (`HandleInboundEmail`). Va en el chat de su hilo, sin ventana, y despierta a la bandeja como cualquier entrante; la IA solo contesta
     * si el negocio lo encendió (`AgentAttention`). Se puede repetir: un correo que ya está devuelve el suyo, con lo que le faltaba.
     *
     * @throws InboundRetry otro proceso lo está guardando
     */
    public function handleEmail(ChannelAccount $account, Contact $contact, MailIn $mail): Message
    {
        $workspace = Workspace::query()->findOrFail($account->workspace_id);
        $claim = self::claim($account, $mail->in->providerMessageId);
        if (! $claim->get()) {
            throw new InboundRetry('Otro proceso está guardando este correo.');
        }
        try {
            return $this->inTurn($workspace, $account, $contact->id, fn (): Message => $this->storeEmail($workspace, $account, $contact, $mail));
        } finally {
            $claim->release();
        }
    }

    private function storeEmail(Workspace $workspace, ChannelAccount $account, Contact $contact, MailIn $mail): Message
    {
        return $this->current->run($workspace, function () use ($workspace, $account, $contact, $mail): Message {
            $in = $mail->in;
            $known = Message::query()->where('channel_account_id', $account->id)->where('provider_message_id', $in->providerMessageId)->where('direction', 'in')->first();
            if ($known !== null) {
                ($mail->files)($known);

                return ($known->status === self::RECEIVING ? $this->again($workspace, $account, $known, false) : null) ?? $known;
            }
            $blocked = ChatBlock::of($workspace->id, $account->id, $contact->id);
            if ($blocked !== null) {
                return $this->storeBlocked($workspace, $account, $contact, $blocked, $in, $mail->payload());
            }
            // «La 2» solo elige si está comprobado que lo escribió esa persona: un remitente se puede inventar (`MailIdentity`).
            $email = is_string($mail->data['id'] ?? null) && ! $mail->guest() ? InboundEmail::findByPublicId($mail->data['id']) : null;
            $chosen = $mail->chat !== null && $email?->proven() === true ? $this->numberedChoice($account, $contact, $in, $mail->chat) : null;
            if ($chosen !== null) {
                $in = $in->withButtonPayload($chosen);
            }
            $doubt = ! $mail->guest() && $chosen === null && OptOutWords::doubtful($in->text) && self::lastWasPromotion($account, $contact);
            $message = $this->store($account, $contact, $in, [
                'workspace_id' => $workspace->id,
                'contact_id' => $contact->id,
                'channel_account_id' => $account->id,
                'channel' => Channel::Email,
                'provider' => $account->provider,
                'provider_message_id' => $in->providerMessageId,
                'direction' => 'in',
                'kind' => MessageKind::Service,
                'source_type' => 'inbox',
                'status' => self::RECEIVING,
                'payload' => $mail->payload() + array_filter(['text' => $in->text, 'button_payload' => $chosen, 'option_reply' => $chosen !== null ? true : null,
                    'optout_doubt' => $doubt ? true : null], fn ($v) => $v !== null),
                'queued_at' => $in->at,
            ], mail: $mail);
            ($mail->files)($message);

            return $this->finish($workspace, $account, $contact, $message, $in);
        });
    }

    /**
     * Lo que escribió para comprobar quién es en el chat de la web (0.90.0, `WebChat\Verify\TypedCheck`): su código, que llega aquí ya
     * tapado, o su correo. Queda en el chat donde sigue y nada más: ya se atendió, así que no despierta a la IA ni a las
     * automatizaciones, no suma no leídos ni avisa a nadie. Con `kind = authentication` el agente tampoco lo ve en la conversación.
     *
     * @param  array{url: string, title: string|null, type: string|null, product_id: string|null, key: string|null}|null  $page
     */
    public function handleCheck(ChannelAccount $account, Conversation $chat, InboundMessage $in, ?string $anonymousId, ?array $page, ?string $widgetId = null, bool $card = false): Message
    {
        return DB::transaction(function () use ($account, $chat, $in, $anonymousId, $page, $widgetId, $card): Message {
            $message = Message::query()->create([
                'workspace_id' => $account->workspace_id, 'contact_id' => $chat->contact_id, 'conversation_id' => $chat->id, 'channel_account_id' => $account->id,
                'channel' => Channel::Web, 'provider' => $account->provider, 'provider_message_id' => $in->providerMessageId,
                'direction' => 'in', 'kind' => MessageKind::Authentication, 'source_type' => 'inbox', 'status' => 'received', 'queued_at' => $in->at,
                'payload' => array_filter(['type' => 'text', 'text' => $in->text, 'aid' => $anonymousId, 'widget' => $widgetId,
                    'page' => $page !== null ? array_filter($page, fn ($v) => $v !== null) : null, 'no_ai' => true, 'quiet' => true, 'card' => $card ? true : null], fn ($v) => $v !== null),
            ]);
            $chat->fill(['last_inbound_at' => $in->at, 'last_message_at' => $in->at, 'window_expires_at' => $in->at->addDay()])->save();

            return $message;
        }, 3);
    }

    /**
     * Reacción del cliente a un mensaje (0.10.2): el emoji queda en `payload.reaction` del mensaje al que reaccionó (de la
     * misma cuenta) y la bandeja lo pinta pegado a esa burbuja; un emoji vacío la quita. No crea mensaje, no cuenta como
     * respuesta, no toca la ventana de 24 h ni despierta al agente. Si el mensaje ya no está (retención), se ignora.
     */
    private function react(Workspace $workspace, ChannelAccount $account, InboundMessage $in): void
    {
        if ($in->contextMessageId === null || $in->contextMessageId === '') {
            return;
        }
        // De quién es el chat solo hace falta para buscar por el número interno de WhatsApp (0.79.0); no se crea a nadie.
        $contact = $account->channel === Channel::WhatsApp
            ? app(BusinessAppContacts::class)->find($workspace, $in->from !== '' ? ltrim($in->from, '+') : null, $in->userId) : null;
        $target = ProviderMessages::find($account->id, $in->contextMessageId, null) ?? ($contact !== null ? ProviderMessages::find($account->id, $in->contextMessageId, $contact->id) : null);
        if ($target === null) {
            return;
        }
        $emoji = mb_substr(trim((string) $in->text), 0, 16);
        MessagePayload::edit($target, fn (array $payload): array => $emoji === '' ? array_diff_key($payload, ['reaction' => 1])
            : [...$payload, 'reaction' => ['emoji' => $emoji, 'at' => $in->at->toIso8601String()]]);
        $conversation = $target->conversation_id !== null ? Conversation::query()->find($target->conversation_id) : null;
        if ($conversation !== null) {
            event(new InboxUpdated($conversation->workspace_id, $conversation->publicId(), 'reaction', $conversation->assignee_id));
        }
    }

    private function contact(Workspace $workspace, string $e164): Contact
    {
        $contact = PhoneContact::findOrCreate($workspace, $e164);
        // Una persona con dos números (dos perfiles unidos) escribe desde el que no era el principal: pasa a serlo, porque la
        // respuesta sale al teléfono del contacto y llegaría al otro (0.75.0). El anterior sigue como identidad.
        $bidx = BlindIndex::phone($workspace->id, $e164);
        if ($contact->phone_bidx !== $bidx) {
            if ($contact->phone_bidx !== null) {
                ContactIdentity::query()->insertOrIgnore([
                    'id' => strtoupper((string) Str::ulid()), 'workspace_id' => $workspace->id, 'contact_id' => $contact->id,
                    'type' => 'phone_hash', 'value' => $contact->phone_bidx, 'first_seen_at' => now(), 'last_seen_at' => now(),
                ]);
            }
            $contact->forceFill(['phone' => $e164, 'phone_bidx' => $bidx])->save();
        }

        return $contact;
    }

    /**
     * Contacto de Messenger o Instagram por su PSID/IGSID en la página (M11). Si es
     * nuevo, se crea como lead y su nombre se pide después a la API de perfil. También lo usa `ReplyToComment` (0.32.0,
     * C12) con quien comentó; va dentro del contexto del espacio de trabajo. Con `$create = false` solo lo busca.
     */
    public function socialContact(Workspace $workspace, ChannelAccount $account, string $senderId, bool $create = true): ?Contact
    {
        $type = SocialIdentity::type($account->channel);
        if ($type === null || $senderId === '' || $account->external_id === null || strlen($senderId) > 64) {
            return null;
        }
        $value = SocialIdentity::value($account, $senderId);
        $owner = ContactIdentity::query()->where('type', $type)->where('value', $value)->value('contact_id');
        $contact = is_string($owner) ? Contact::query()->find($owner) : null;
        for ($hops = 0; $contact !== null && is_string($contact->getAttribute('merged_into_id')) && $hops < 5; $hops++) {
            $contact = Contact::query()->find($contact->getAttribute('merged_into_id'));
        }
        if ($contact !== null) {
            ContactIdentity::query()->where('type', $type)->where('value', $value)->update(['last_seen_at' => now()]);

            return $contact;
        }
        if (! $create) {
            return null;
        }
        $contact = NewContact::create($workspace, [], $type, $value, fn () => $this->socialContact($workspace, $account, $senderId, create: false));
        if ($contact->wasRecentlyCreated) {
            FetchSocialProfile::dispatch($workspace->id, $account->id, $contact->id, $senderId)->afterCommit();
        }

        return $contact;
    }

    /**
     * Un `referral` sin mensaje (0.69.9, `messaging_referrals`): alguien que ya tenía un chat con la página o la cuenta
     * volvió desde un anuncio, un enlace m.me o ig.me con `ref` u otro origen, y todavía no escribe. El origen se guarda
     * un día para su próximo mensaje (`withPendingReferral`), que así cuenta como llegado de ese anuncio igual que un
     * primer mensaje (`AdChatOrigin`, `social.inbound`). Un enlace (`shortlink`) además abre la ventana de 24 h («A
     * person clicks on an m.me link that takes them to an existing conversation»); con un anuncio la abre el mensaje.
     * No crea contactos, mensajes ni avisos, ni despierta a la IA.
     */
    private function pendingReferral(Workspace $workspace, ChannelAccount $account, InboundMessage $in): void
    {
        if ($in->from === '' || $in->referralSourceType === null || $in->referralSourceType === '') {
            return;
        }
        Cache::put(self::referralKey($workspace, $account, $in->from), ['type' => $in->referralSourceType, 'id' => $in->referralSourceId, 'ad' => $in->ad], now()->addDay());
        if ($in->referralSourceType !== 'shortlink') {
            return;
        }
        $contact = $this->socialContact($workspace, $account, $in->from, create: false);
        $conversation = $contact !== null
            ? Conversation::query()->where('channel_account_id', $account->id)->where('contact_id', $contact->id)->first()
            : null;
        if ($conversation === null) {
            return;
        }
        $expires = $in->at->addDay();
        if ($conversation->window_expires_at === null || $conversation->window_expires_at->lessThan($expires)) {
            $conversation->forceFill(['window_expires_at' => $expires])->save();
            event(new InboxUpdated($workspace->id, $conversation->publicId(), 'window', $conversation->assignee_id));
        }
    }

    /** El mensaje con el origen del `referral` que llegó antes, si no trae uno propio (se usa una sola vez). */
    private function withPendingReferral(Workspace $workspace, ChannelAccount $account, InboundMessage $in): InboundMessage
    {
        if ($in->referralSourceType !== null || $in->from === '') {
            return $in;
        }
        $pending = Cache::get(self::referralKey($workspace, $account, $in->from));
        if (! is_array($pending) || ! is_string($pending['type'] ?? null) || $pending['type'] === '') {
            return $in;
        }

        return $in->withReferral($pending['type'], is_string($pending['id'] ?? null) ? $pending['id'] : null, is_array($pending['ad'] ?? null) ? $pending['ad'] : null);
    }

    private static function referralKey(Workspace $workspace, ChannelAccount $account, string $senderId): string
    {
        return RedisKey::for($workspace->id, 'social_referral:'.$account->id.':'.sha1($senderId));
    }

    /**
     * Quien llegó por un comentario (`ReplyToComment`) o cuando Meta no dio su perfil se queda sin nombre: al escribirle
     * a la página ya hay permiso para leerlo («User consent is required to access the user profile» hasta que escribe),
     * así que se pide otra vez (0.69.9). Como mucho una vez cada 12 horas por contacto.
     */
    private function refreshSocialName(Workspace $workspace, ChannelAccount $account, Contact $contact, string $senderId): void
    {
        if ($contact->wasRecentlyCreated || ContactName::hasRealName($contact)) {
            return; // el contacto nuevo ya pidió su perfil (`socialContact`)
        }
        if (Cache::add(RedisKey::for($workspace->id, 'social_profile:'.$account->id.':'.$contact->id), 1, now()->addHours(12))) {
            FetchSocialProfile::dispatch($workspace->id, $account->id, $contact->id, $senderId)->afterCommit();
        }
    }

    /**
     * La opción que eligió escribiendo («2», «sí, cancelar», «10:30») entre las numeradas del último saliente de esta
     * conversación (hasta NumberedOptions::TTL_HOURS). Solo el último: si después se le escribió otra cosa, un número
     * suelto ya no elige nada.
     */
    private function numberedChoice(ChannelAccount $account, Contact $contact, InboundMessage $in, ?Conversation $thread = null): ?string
    {
        if ($in->buttonPayload !== null || $in->text === null || trim($in->text) === '') {
            return null;
        }
        // Un correo (0.96.0) sale por la cuenta que envía y no por la que recibe: lo último es lo de su hilo.
        $last = Message::query()->where('contact_id', $contact->id)->where('direction', 'out')
            ->when($thread !== null, fn (Builder $q) => $q->where('conversation_id', $thread?->id), fn (Builder $q) => $q->where('channel_account_id', $account->id))
            ->where('created_at', '>=', now()->subHours(NumberedOptions::TTL_HOURS))
            ->orderByDesc('created_at')->orderByDesc('id')->first(['id', 'payload']);

        return $last !== null ? NumberedOptions::match($in->text, NumberedOptions::fromPayload($last->payload)) : null;
    }

    private function markReplied(Workspace $workspace, ChannelAccount $account, Contact $contact, Message $message, InboundMessage $in, ?string $keyword): void
    {
        $original = match (true) {
            // Un correo dice a cuál responde (0.96.0); si no lo dice, no se adivina: «lo último» pudo ser un WhatsApp.
            $account->channel === Channel::Email => self::answered($contact, $message),
            $in->contextMessageId !== null => self::outbound(ProviderMessages::find($account->id, $in->contextMessageId, $contact->id)),
            default => Message::query()->where('contact_id', $contact->id)->where('direction', 'out')->whereNotNull('sent_at')
                ->where('sent_at', '>=', now()->subDays(3))->latest('sent_at')->first(),
        };
        if ($original === null) {
            return;
        }
        if ($original->replied_at === null) {
            $original->forceFill(['replied_at' => $in->at])->save();
        }
        $this->events->emit($workspace, $original, 'message.replied', [
            'button_payload' => $in->buttonPayload !== null ? mb_substr($in->buttonPayload, 0, 200) : null,
            'keyword' => $keyword,
        ], $in->at, self::eventId($message, 'replied'), startsFlows: ! $in->standby);
    }

    /** El ID de cada evento sale del mensaje que lo causó (0.84.0): terminar un aviso cortado no lo cuenta dos veces. */
    private static function eventId(Message $message, string $event): string
    {
        return Uuid::uuid5(Uuid::NAMESPACE_URL, 'igr:inbound:'.$message->id.':'.$event)->toString();
    }

    /** El correo nuestro al que responde esta persona. El que le mandamos a otra y ella recibió reenviado no cuenta como respondido. */
    private static function answered(Contact $contact, Message $mail): ?Message
    {
        $id = ((array) (((array) $mail->payload)['mail'] ?? []))['answers'] ?? null;

        return is_string($id) ? Message::query()->whereKey($id)->where('contact_id', $contact->id)->where('direction', 'out')->first() : null;
    }

    private static function outbound(?Message $message): ?Message
    {
        return $message?->direction === 'out' ? $message : null;
    }

    /** Vincula el número con el visitante anónimo que hizo clic al botón de WhatsApp (eventos.md §6.3). */
    private function linkVisitor(Workspace $workspace, Contact $contact, string $waRef): void
    {
        try {
            $rows = Ch::forWorkspace($workspace)->select(
                "SELECT anonymous_id FROM events WHERE workspace_id = {workspace_id:UInt32} AND event = 'cta.clicked'
                   AND JSONExtractString(toJSONString(properties), 'wa_ref') = {ref:String} AND occurred_at >= now() - INTERVAL 30 DAY
                   AND anonymous_id != '' ORDER BY occurred_at DESC LIMIT 1",
                ['ref' => $waRef],
            );
        } catch (Throwable $e) {
            report($e);

            return;
        }
        $anon = (string) ($rows[0]['anonymous_id'] ?? '');
        if ($anon === '') {
            return;
        }
        $owner = ContactIdentity::query()->where('type', 'anonymous_id')->where('value', $anon)->value('contact_id');
        if ($owner === null) {
            ContactIdentity::query()->insertOrIgnore([
                'id' => strtoupper((string) Str::ulid()), 'workspace_id' => $workspace->id, 'contact_id' => $contact->id,
                'type' => 'anonymous_id', 'value' => $anon, 'first_seen_at' => now(), 'last_seen_at' => now(),
            ]);
        }
    }

    /** ¿Lo último que el negocio le mandó por este canal fue una promoción? */
    private static function lastWasPromotion(ChannelAccount $account, Contact $contact): bool
    {
        $last = Message::query()->where('contact_id', $contact->id)->where('channel', $account->channel->value)->where('direction', 'out')
            ->whereNotNull('sent_at')->orderByDesc('sent_at')->first(['id', 'kind']);

        return $last !== null && $last->kind === MessageKind::Marketing;
    }

    /**
     * Una respuesta dudosa a una promoción (0.75.0): el equipo ve una nota en el chat y la IA, si atiende, lo pregunta con
     * naturalidad (`AgentContext`). Por SMS no hay chat donde contestar: sale un solo mensaje que dice cómo darse de baja.
     */
    private function askAboutOptOut(Workspace $workspace, ChannelAccount $account, Contact $contact, Message $message, ?Conversation $conversation): void
    {
        if (! Cache::add(RedisKey::for($workspace->id, 'optout_doubt:'.$account->id.':'.$contact->id), 1, now()->addHours(12))) {
            return;
        }
        if ($conversation !== null) {
            ConversationNote::query()->create(['workspace_id' => $workspace->id, 'conversation_id' => $conversation->id, 'user_id' => null,
                'body' => __('Respondió esto a una promoción y no queda claro si ya no quiere recibir más. No lo dimos de baja. Si lo confirma, basta con que escriba BAJA.')]);

            return;
        }
        if ($account->channel === Channel::Sms) {
            $this->say($workspace, $account, $contact, $message, __('Si ya no quieres recibir promociones, responde BAJA.'), 'optout-doubt:'.$message->id);
        }
    }

    private function confirm(Workspace $workspace, ChannelAccount $account, Contact $contact, Message $message): void
    {
        $this->say($workspace, $account, $contact, $message, __('Listo, ya no te enviaremos promociones por este medio. Si fue un error, escríbenos.'), 'optout-confirm:'.$message->id);
    }

    private function say(Workspace $workspace, ChannelAccount $account, Contact $contact, Message $message, string $text, string $idempotencyKey): void
    {
        try {
            app(MessageDispatcher::class)->dispatch(new OutboundMessage(
                $workspace->id, $contact->id, $account->channel, MessageKind::Service, 'system',
                context: ['text' => $text], idempotencyKey: $idempotencyKey, channelAccountId: $account->id, conversationId: $message->conversation_id,
            ));
        } catch (Throwable $e) {
            report($e);
            Log::warning('igr.messaging.unsubscribe_confirm_failed', ['account' => $account->id]);
        }
    }

    private function emitInbound(Workspace $workspace, ChannelAccount $account, Contact $contact, Message $message, InboundMessage $in, ?string $keyword, ?string $waRef): void
    {
        try {
            $this->hubEvents->emit($workspace, 'whatsapp.inbound', array_filter([
                'message_id' => $message->publicId(),
                'channel_account_id' => $account->publicId(),
                'type' => $in->type,
                'button_payload' => $in->buttonPayload !== null ? mb_substr($in->buttonPayload, 0, 200) : null,
                'keyword' => $keyword,
                'wa_ref' => $waRef,
                'ctwa_clid' => $in->ctwaClid !== null ? mb_substr($in->ctwaClid, 0, 200) : null,
                'referral_source_type' => $in->referralSourceType !== null ? mb_substr($in->referralSourceType, 0, 20) : null,
                'referral_source_id' => $in->referralSourceId !== null ? mb_substr($in->referralSourceId, 0, 60) : null,
                'provider' => $account->provider,
            ], fn ($v) => $v !== null), $contact->id, null, $in->at, self::eventId($message, 'inbound'), startsFlows: ! $in->standby);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * La palabra de baja que trae, si la trae. En `standby` de Messenger e Instagram no se toma (0.69.9): la persona le habla a otra
     * app y por ahí no salen promociones. En WhatsApp sí (0.87.0): quien escribe BAJA le habla al número del negocio, conteste
     * quien conteste. El chat de la web no tiene bajas.
     */
    private static function optOutWord(ChannelAccount $account, InboundMessage $in): ?string
    {
        return $account->channel === Channel::Web || ($in->standby && $account->channel !== Channel::WhatsApp) ? null : OptOutWords::clear($in->text);
    }

    /**
     * Lo que entra por Instagram Direct o Messenger (0.53.0, eventos.md §6.3): `social.inbound` sin el texto, con el tipo
     * (`story_reply`, `story_mention`, `button` de una pregunta sugerida…) para los flujos que reaccionan a eso.
     */
    private function emitSocial(Workspace $workspace, ChannelAccount $account, Contact $contact, Message $message, InboundMessage $in): void
    {
        $types = ['text', 'button', 'image', 'audio', 'video', 'document', 'share', 'story_reply', 'story_mention'];
        try {
            $this->hubEvents->emit($workspace, 'social.inbound', array_filter([
                'message_id' => $message->publicId(),
                'channel_account_id' => $account->publicId(),
                'channel' => $account->channel->value,
                // Un sticker de Messenger (que antes llegaba como imagen) sigue siendo `image` en el evento (0.71.1).
                'type' => $in->type === 'sticker' ? 'image' : (in_array($in->type, $types, true) ? $in->type : 'other'),
                'button_payload' => $in->buttonPayload !== null ? mb_substr($in->buttonPayload, 0, 200) : null,
                'referral_source_type' => $in->referralSourceType !== null ? mb_substr($in->referralSourceType, 0, 20) : null,
                'referral_source_id' => $in->referralSourceId !== null ? mb_substr($in->referralSourceId, 0, 60) : null,
                'provider' => $account->provider,
            ], fn ($v) => $v !== null), $contact->id, null, $in->at, self::eventId($message, 'inbound'));
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** Un correo de una persona (0.96.0, eventos.md §6.3): `email.inbound` sin el texto, el asunto ni las direcciones. */
    private function emitEmail(Workspace $workspace, ChannelAccount $account, Contact $contact, Message $message, InboundMessage $in): void
    {
        try {
            $this->hubEvents->emit($workspace, 'email.inbound', [
                'message_id' => $message->publicId(),
                'channel_account_id' => $account->publicId(),
                'reply' => self::answered($contact, $message) !== null,
                'attachments' => MessageAttachment::query()->where('message_id', $message->id)->where('inline', false)->count(),
                'provider' => $account->provider,
            ], $contact->id, null, $in->at, self::eventId($message, 'inbound'));
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * El archivo del mensaje como se guarda (cifrado): con el nombre del documento (0.77.0), que dice el aviso del celular.
     *
     * @return array<string, string>|null
     */
    private static function media(InboundMessage $in): ?array
    {
        if ($in->mediaId === null && $in->mediaUrl === null) {
            return null;
        }
        $name = trim(mb_substr((string) preg_replace('#^.*[/\\\\]#s', '', mb_scrub((string) $in->mediaName, 'UTF-8')), 0, 120));

        return array_filter(['id' => $in->mediaId, 'url' => $in->mediaUrl, 'mime' => $in->mediaMime, 'filename' => $name]);
    }

    /** Token del sitio en el texto prellenado de WhatsApp: «(ref: K7Q2)». */
    public static function waRef(?string $text): ?string
    {
        return $text !== null && preg_match('/\bref:\s*([A-Za-z0-9]{4,12})\b/i', $text, $m) === 1 ? strtoupper($m[1]) : null;
    }
}
