<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Coexistence;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Erase\ErasedFile;
use App\Domain\Inbox\Jobs\StoreInboundMedia;
use App\Domain\Inbox\Media\InboxMedia;
use App\Domain\Inbox\Models\MessageAttachment;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Inbox\Support\AutoReply;
use App\Domain\Messaging\Channels\Data\BusinessAppMessage;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Jobs\FetchQuotedMessage;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\MessagePayload;
use App\Domain\Messaging\Support\ProviderMessages;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Cómo se guardan los mensajes de la app de WhatsApp Business de un número en coexistencia (lote 4) y, desde la 0.8.1,
 * lo que el equipo escribe por fuera de la plataforma en un número de Imagina Whats (`ImaginaWhatsDriver::echoFrom`):
 *
 * - `source_type = business_app`: lo que el negocio escribe desde el celular (`smb_message_echoes`), en el momento. Desde la
 *   0.77.0 también lo que responde desde Instagram, Messenger o Meta Business Suite (`MetaSocialDriver::echo`).
 * - `source_type = history`: el historial copiado al conectar (entrantes y salientes).
 *
 * Son mensajes de servicio que **no pasaron por la plataforma**: no van por `MessageDispatcher` ni `SendPolicy`
 * (no gastan cupos de frecuencia), Meta no los cobra y no abren ni alargan la ventana de 24 h de la Cloud API
 * (https://developers.facebook.com/documentation/business-messaging/whatsapp/embedded-signup/onboarding-business-app-users).
 * Por eso quedan sin `sent_at` (no cuentan en el uso del plan ni en la interacción), no emiten eventos `message.*`
 * (no disparan flujos) y se excluyen de la atribución y del tablero de mensajería. El texto va cifrado en
 * `payload` como el de cualquier mensaje. La clave `wa:{id de WhatsApp}` los hace idempotentes (`meta:{hash del ID}` en
 * Instagram y Messenger, que mandan IDs muy largos).
 */
final class BusinessAppMessages
{
    public const ECHO = 'business_app';

    public const HISTORY = 'history';

    /** @var list<string> */
    public const SOURCES = [self::ECHO, self::HISTORY];

    /** Lo que se quita de un mensaje borrado: lo que decía o mostraba, no de dónde llegó. */
    private const CONTENT = ['text', 'media', 'transcript', 'vision', 'location', 'contacts', 'order', 'form', 'cards', 'media_problem'];

    /** Quién firma el envío en la historia de la conversación: «Desde la app de WhatsApp». */
    public const ACTOR = 'business_app';

    public static function key(string $providerMessageId): string
    {
        return 'wa:'.$providerMessageId;
    }

    /** ¿Ya está guardado (reintento de Meta, o el mismo mensaje en el historial y en el eco)? */
    public static function known(string $providerMessageId): bool
    {
        return Message::query()->where('provider_message_id', $providerMessageId)->exists();
    }

    /**
     * Guarda el mensaje en la conversación, o devuelve null si ya existía. Corre con el espacio de trabajo activo.
     *
     * @param  bool  $automatic  una respuesta automática de Meta: la clave de `AutoReply` evita que cuente como de una persona
     */
    public static function store(Workspace $workspace, ChannelAccount $account, Contact $contact, Conversation $conversation, BusinessAppMessage $m, string $source, bool $automatic = false): ?Message
    {
        $social = $account->channel->isSocial();
        // El archivo se baja enseguida, como los que manda el cliente (0.79.0; antes solo el de Instagram y Messenger): Meta lo
        // guarda unos días y la URL de Imagina Whats dura 30 minutos.
        $media = $m->mediaId !== null || $m->mediaUrl !== null || ($m->mediaMime !== null && $m->type !== 'text')
            ? array_filter(['id' => $m->mediaId, 'url' => $m->mediaUrl, 'mime' => $m->mediaMime]) : null;
        $message = new Message([
            'workspace_id' => $workspace->id,
            'contact_id' => $contact->id,
            'channel_account_id' => $account->id,
            'channel' => $account->channel,
            'provider' => $account->provider,
            'provider_message_id' => $m->providerMessageId,
            'direction' => $m->outbound ? 'out' : 'in',
            'kind' => MessageKind::Service,
            'source_type' => $source,
            'idempotency_key' => $social ? ($automatic ? AutoReply::KEY_PREFIX : '').'meta:'.hash('sha256', $m->providerMessageId) : self::key($m->providerMessageId),
            'status' => $m->outbound ? 'sent' : 'received',
            'payload' => array_filter(['type' => $m->type, 'text' => $m->text, 'media' => $media,
                'context_id' => $m->contextMessageId, 'context_from' => $m->contextFrom, 'via' => $social ? 'meta' : BusinessAppContacts::ORIGIN], fn ($v) => $v !== null),
            'queued_at' => $m->at,
            'conversation_id' => $conversation->id,
        ]);
        $message->setCreatedAt($m->at);
        try {
            $message->save();
        } catch (UniqueConstraintViolationException) {
            return null;  // otro proceso guardó el mismo mensaje a la vez
        }
        if ($media !== null && (! $social || in_array($m->type, ['image', 'audio', 'video', 'document', 'sticker', ...StoreInboundMedia::SHARED], true))) {
            StoreInboundMedia::dispatch($workspace->id, self::attach($workspace, $message, $m)->id);
        }
        FetchQuotedMessage::whenMissing($account, $message);

        return $message;
    }

    /**
     * Un mensaje editado o eliminado desde la app: cambia el texto guardado (cifrado) o lo borra, con su foto, su audio y lo que
     * se entendió de ellos (0.80.0). Los archivos de un mismo mensaje de Instagram o Messenger se guardan como `{mid}#2`, `#3`….
     */
    public static function amend(ChannelAccount $account, BusinessAppMessage $m, ?string $contactId): void
    {
        $target = $m->targetMessageId;
        if ($target === null || $target === '') {
            return;
        }
        $deleted = $m->type === 'revoke';
        if ($account->channel->isSocial()) {
            $rows = Message::query()->where('channel_account_id', $account->id)
                ->where(fn ($q) => $q->where('provider_message_id', $target)
                    ->when($deleted, fn ($q) => $q->orWhere('provider_message_id', 'like', addcslashes($target, '%_\\').'#%')))->get();
        } else {
            // El mismo mensaje puede venir con otro ID según de quién llegue (0.79.0, `ProviderMessages`).
            $found = ProviderMessages::find($account->id, $target, null) ?? ($contactId !== null ? ProviderMessages::find($account->id, $target, $contactId) : null);
            $rows = (new Message)->newCollection($found !== null ? [$found] : []);
        }
        foreach ($rows as $original) {
            MessagePayload::edit($original, function (array $payload) use ($m, $deleted): ?array {
                if ($deleted) {
                    return array_diff_key($payload, array_flip(self::CONTENT)) + ['revoked' => true];
                }
                // Lo que el equipo borró con su texto no vuelve porque la persona lo edite (0.88.0).
                if ($m->text === null || ! empty($payload['erased']['text'])) {
                    return null;
                }

                return [...$payload, 'text' => $m->text, 'edited' => true];
            });
        }
        if ($deleted && $rows->isNotEmpty()) {
            InboxMedia::purge($account->workspace_id, array_values(array_map('strval', $rows->modelKeys())));
        }
        $chat = $rows->first()?->conversation_id;
        if ($chat !== null) {
            event(new InboxUpdated($account->workspace_id, Conversation::ID_PREFIX.'_'.$chat, 'edited'));
        }
    }

    /** El adjunto del historial que llega después del marcador `media_placeholder` (solo de las dos últimas semanas). */
    public static function attachLater(Workspace $workspace, BusinessAppMessage $m): void
    {
        $message = Message::query()->where('provider_message_id', $m->providerMessageId)->first();
        if ($message === null || $m->mediaId === null) {
            return;
        }
        // Si ya lo borraron (el equipo o quien lo mandó), no vuelve (0.88.0).
        $changed = MessagePayload::edit($message, fn (array $payload): ?array => ErasedFile::gone($payload) ? null
            : [...$payload, 'type' => $m->type, 'media' => array_filter(['id' => $m->mediaId, 'mime' => $m->mediaMime]), ...($m->text !== null ? ['text' => $m->text] : [])]);
        if ($changed && ! MessageAttachment::query()->where('message_id', $message->id)->exists()) {
            StoreInboundMedia::dispatch($workspace->id, self::attach($workspace, $message, $m)->id);
        }
    }

    /**
     * Guarda el avance de la copia (historial o contactos) en la configuración cifrada de la cuenta, bajo candado:
     * las partes del historial pueden llegar a la vez.
     *
     * @param  callable(array<string, mixed>): array<string, mixed>  $update
     */
    public static function state(ChannelAccount $account, string $key, callable $update): void
    {
        DB::transaction(function () use ($account, $key, $update): void {
            $fresh = ChannelAccount::query()->whereKey($account->id)->lockForUpdate()->first();
            if ($fresh === null) {
                return;
            }
            $config = $fresh->config ?? [];
            $config[$key] = $update(is_array($config[$key] ?? null) ? $config[$key] : []);
            $fresh->forceFill(['config' => $config])->save();
        });
    }

    private static function attach(Workspace $workspace, Message $message, BusinessAppMessage $m): MessageAttachment
    {
        return MessageAttachment::query()->create([
            'workspace_id' => $workspace->id, 'message_id' => $message->id, 'kind' => $m->type, 'mime' => $m->mediaMime,
            'provider_media_id' => $m->mediaId, 'caption' => $m->text, 'created_at' => now(),
        ]);
    }
}
