<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Actions;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Support\PhoneContact;
use App\Domain\Identity\IdentityResolver;
use App\Domain\Inbox\Queries\InboxQuery;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Inbox\Support\ChatAccess;
use App\Domain\Inbox\Support\ChatTaken;
use App\Domain\Messaging\Email\Mailbox\Mailboxes;
use App\Domain\Messaging\Email\Mailbox\MailCopies;
use App\Domain\Messaging\Email\Mailbox\MailReply;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * «Nuevo chat» y «Escribir» (C1, 0.27.0): **la** forma de abrir el chat de una persona desde el equipo. Encuentra su
 * conversación o crea una vacía, sin enviar nada: el editor ya decide texto libre o plantilla según la ventana de 24 h
 * (un número nuevo empieza con plantilla aprobada en el WhatsApp oficial y con texto en el no oficial).
 *
 * Sin cuenta elegida: el chat de WhatsApp más reciente en una cuenta activa; si no hay, uno nuevo en el WhatsApp por
 * defecto (hace falta el teléfono); si no hay WhatsApp, el chat más reciente por otro canal activo. Solo WhatsApp puede
 * empezar un chat: Messenger, Instagram y la web necesitan que la persona escriba primero.
 *
 * El chat nuevo queda abierto y asignado a quien lo empieza (así el rol agente lo ve). Sin cuenta elegida, si el chat
 * más reciente de la persona lo atiende otra persona del equipo pero hay otro que quien lo pide sí ve (C8, 0.27.0), se
 * abre el más reciente de esos (de WhatsApp primero); si no ve ninguno, o pidió una cuenta y ese chat no lo ve, lanza
 * {@see ChatTaken} sin revelar nada de él.
 */
final class StartConversation
{
    /** Con esto empieza la clave del hilo de un correo que empezó el equipo. */
    private const STARTED = 'started:';

    public function __construct(private readonly InboxQuery $query, private readonly RecordAuditLog $audit) {}

    /**
     * @param  Contact|null  $contact  la persona ya autorizada por quien llama, o null para buscarla o crearla por `$e164`
     * @return array{conversation: Conversation, created: bool, contact_created: bool}
     *
     * @throws InvalidArgumentException con el motivo en palabras
     * @throws ChatTaken
     */
    public function handle(Workspace $workspace, ?Contact $contact, ?string $e164, ?string $name, ?ChannelAccount $account, string $userId, bool $seesAll): array
    {
        if ($account !== null && ! $account->isConnected()) {
            throw new InvalidArgumentException($account->status === 'paused'
                ? __('Ese número está en pausa: recibes los mensajes, pero no se envía nada. Actívalo en Configuración → Conexiones.')
                : __('Ese número no está conectado. Revísalo en Configuración → Conexiones.'));
        }

        return DB::transaction(function () use ($workspace, $contact, $e164, $name, $account, $userId, $seesAll): array {
            $contactCreated = false;
            if ($contact === null) {
                if ($e164 === null) {
                    throw new InvalidArgumentException(__('Escribe un número de WhatsApp válido, con el indicativo del país.'));
                }
                $contact = PhoneContact::findOrCreate($workspace, $e164);
                $contactCreated = $contact->wasRecentlyCreated;
                // 0.67.0: con el número de una persona que ya existe, un agente solo sigue si ya la ve (un chat suyo o de
                // la cola de su equipo, o la agregó él). Si no, crearle un chat le abriría el perfil y la historia.
                if (! $contactCreated && ! $seesAll && ! $this->mayReach($contact, $userId)) {
                    throw new ChatTaken;
                }
                self::nameIfMissing($contact, $name);
            }
            $hasPhone = trim((string) $contact->phone) !== '';

            $existing = null;
            $chosen = $account !== null;
            if ($account !== null) {
                $existing = Conversation::query()->where('channel_account_id', $account->id)->where('contact_id', $contact->id)->orderByDesc('last_message_at')->first();
                if ($existing === null && $account->channel !== Channel::WhatsApp) {
                    throw new InvalidArgumentException(__('Por ese canal solo puedes responder cuando la persona te escribe primero.'));
                }
            } else {
                $existing = self::latest($contact, Channel::WhatsApp);
                if ($existing === null) {
                    $account = $hasPhone ? ChannelAccount::defaultFor(Channel::WhatsApp) : null;
                    if ($account === null) {
                        $existing = self::latest($contact, null);
                    }
                }
            }

            if ($existing !== null) {
                if (! ChatAccess::scope(Conversation::query()->whereKey($existing->id), $userId, $seesAll)->exists()) {
                    $existing = $chosen ? null : ($this->latestVisible($contact, Channel::WhatsApp, $userId, $seesAll) ?? $this->latestVisible($contact, null, $userId, $seesAll));
                    if ($existing === null) {
                        throw new ChatTaken;
                    }
                }

                return ['conversation' => $existing, 'created' => false, 'contact_created' => $contactCreated];
            }
            if (! $hasPhone) {
                throw new InvalidArgumentException(__('Esta persona no tiene un WhatsApp guardado. Agrégalo en su perfil para escribirle.'));
            }
            if ($account === null) {
                throw new InvalidArgumentException(__('Conecta un WhatsApp en Configuración → Conexiones para empezar chats.'));
            }

            $conversation = Conversation::query()->createOrFirst(
                ['channel_account_id' => $account->id, 'contact_id' => $contact->id],
                ['workspace_id' => $workspace->id, 'status' => 'open', 'assignee_id' => $userId],
            );
            $created = $conversation->wasRecentlyCreated;
            if (! $created && ! ChatAccess::scope(Conversation::query()->whereKey($conversation->id), $userId, $seesAll)->exists()) {
                throw new ChatTaken;
            }
            if ($created) {
                $this->audit->handle('conversation.started', $conversation, ['contact_created' => $contactCreated, 'via' => 'inbox'], $workspace->id, null, $userId);
                event(new InboxUpdated($workspace->id, $conversation->publicId(), 'started', $userId));
            }

            return ['conversation' => $conversation, 'created' => $created, 'contact_created' => $contactCreated];
        });
    }

    /**
     * Empieza un correo (0.96.0, docs/diseno/correo-que-entra.md §4): un chat nuevo con su asunto, por la dirección del negocio que se elija o la
     * primera. Todavía no manda nada. Uno que quedó vacío se usa otra vez. A quien pidió no recibir correos solo se le responde si vuelve a
     * escribir.
     *
     * @throws InvalidArgumentException con el motivo en palabras
     * @throws ChatTaken
     */
    public function mail(Workspace $workspace, Contact $contact, string $subject, ?ChannelAccount $account, string $userId, bool $seesAll): Conversation
    {
        if (! $seesAll && ! $this->mayReach($contact, $userId)) {
            throw new ChatTaken;
        }
        $email = trim((string) $contact->email);
        if ($email === '') {
            throw new InvalidArgumentException(__('Esta persona no tiene un correo guardado. Agrégalo en su perfil para escribirle.'));
        }
        $account ??= ChannelAccount::query()->where('channel', Channel::Email->value)->where('provider', ChannelAccount::MAILBOX)->whereIn('status', ChannelAccount::CONNECTED)->orderBy('created_at')->first();
        $box = $account?->isMailbox() === true ? Mailboxes::of($account) : null;
        if ($account === null || $box === null || ! $account->isConnected()) {
            throw new InvalidArgumentException(__('Conecta la dirección de correo de tu negocio en Configuración → Conexiones para escribir correos desde aquí.'));
        }
        if (MailReply::sender($workspace, $box) === null) {
            throw new InvalidArgumentException(__('Para enviar correos, conecta el correo de tu negocio en Conexiones → Correo.'));
        }
        if (MailCopies::refused($workspace, $email) !== null) {
            throw new InvalidArgumentException(__('A :email no se le puede escribir: pidió no recibir correos o el último volvió. Si te escribe, sí le puedes responder.', ['email' => $email]));
        }
        $subject = mb_substr(trim((string) preg_replace('/[\p{C}\s]+/u', ' ', $subject)), 0, 200);

        return DB::transaction(function () use ($workspace, $contact, $subject, $account, $userId): Conversation {
            $empty = Conversation::query()->where('channel_account_id', $account->id)->where('contact_id', $contact->id)->where('thread_key', 'like', self::STARTED.'%')
                ->where('assignee_id', $userId)->whereNull('last_message_at')->lockForUpdate()->first();
            if ($empty !== null) {
                $empty->forceFill(['subject' => $subject, 'status' => 'open'])->save();

                return $empty;
            }
            $conversation = Conversation::query()->create(['workspace_id' => $workspace->id, 'channel_account_id' => $account->id, 'contact_id' => $contact->id,
                'thread_key' => self::STARTED.strtolower((string) Str::ulid()), 'subject' => $subject, 'status' => 'open', 'assignee_id' => $userId]);
            $this->audit->handle('conversation.started', $conversation, ['contact_created' => false, 'via' => 'inbox'], $workspace->id, null, $userId);
            event(new InboxUpdated($workspace->id, $conversation->publicId(), 'started', $userId));

            return $conversation;
        });
    }

    /** ¿La persona que no ve todos los contactos ya ve a esta? (un chat visible para ella o la agregó a mano). */
    private function mayReach(Contact $contact, string $userId): bool
    {
        $source = $contact->first_source;
        if (is_array($source) && ($source['by'] ?? null) === 'usr_'.$userId) {
            return true;
        }

        return $this->query->visible(Conversation::query()->where('contact_id', $contact->id), $userId, false)->exists();
    }

    /** El chat más reciente de la persona en una cuenta activa, del canal pedido o de cualquiera. */
    private static function latest(Contact $contact, ?Channel $channel): ?Conversation
    {
        $accounts = ChannelAccount::query()->whereIn('status', ChannelAccount::CONNECTED)
            ->when($channel !== null, fn ($q) => $q->where('channel', $channel?->value))
            ->pluck('id');
        if ($accounts->isEmpty()) {
            return null;
        }

        return Conversation::query()->where('contact_id', $contact->id)->whereIn('channel_account_id', $accounts)
            ->orderByDesc('last_message_at')->orderByDesc('id')->first();
    }

    /** El chat más reciente de la persona que quien lo pide puede abrir (`ChatAccess::scope`), en una cuenta activa. */
    private function latestVisible(Contact $contact, ?Channel $channel, string $userId, bool $seesAll): ?Conversation
    {
        $accounts = ChannelAccount::query()->whereIn('status', ChannelAccount::CONNECTED)
            ->when($channel !== null, fn ($q) => $q->where('channel', $channel?->value))
            ->pluck('id');
        if ($accounts->isEmpty()) {
            return null;
        }
        $query = Conversation::query()->where('contact_id', $contact->id)->whereIn('channel_account_id', $accounts);

        return ChatAccess::scope($query, $userId, $seesAll)->orderByDesc('last_message_at')->orderByDesc('id')->first();
    }

    /** El nombre que escribió el equipo, solo si la persona no tenía uno. */
    private static function nameIfMissing(Contact $contact, ?string $name): void
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', (string) $name));
        if ($name === '' || trim((string) $contact->first_name) !== '') {
            return;
        }
        $parts = explode(' ', $name, 2);
        $contact->fill(['first_name' => mb_substr($parts[0], 0, 120), 'last_name' => isset($parts[1]) ? mb_substr($parts[1], 0, 120) : null]);
        $contact->setAttribute('name_prefix_bidx', IdentityResolver::namePrefixes($contact->workspace_id, $name));
        $contact->save();
    }
}
