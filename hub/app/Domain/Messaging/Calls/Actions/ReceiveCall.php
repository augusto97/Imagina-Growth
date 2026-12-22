<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Calls\Actions;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Support\ContactName;
use App\Domain\Contacts\Support\PhoneContact;
use App\Domain\Inbox\Actions\AssignConversation;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Messaging\Calls\Jobs\RejectUnansweredCall;
use App\Domain\Messaging\Calls\Jobs\RingEveryone;
use App\Domain\Messaging\Calls\Models\Call;
use App\Domain\Messaging\Calls\Models\CallPermission;
use App\Domain\Messaging\Calls\Support\CallingAccount;
use App\Domain\Messaging\Calls\Support\CallLifecycle;
use App\Domain\Messaging\Calls\Support\CallOffer;
use App\Domain\Messaging\Calls\Support\CallPermissions;
use App\Domain\Messaging\Calls\Support\CallRinging;
use App\Domain\Messaging\Channels\Data\CallEvent;
use App\Domain\Messaging\Coexistence\BusinessAppContacts;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Support\OpenChat;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\BusinessHours;
use App\Support\Phone\Phone;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Una llamada de WhatsApp empieza a sonar (`connect`, 0.35.0, docs/diseno/llamadas-whatsapp.md §3.1):
 *
 * 1. Idempotente por `provider_call_id` en ese número (Meta reintenta el webhook).
 * 2. El contacto por su teléfono o por su BSUID y su conversación (se crea si no existe, como un mensaje entrante). Una
 *    llamada abre o renueva la ventana de 24 horas, la conteste alguien o no.
 * 3. Fuera del horario del negocio, sin nadie disponible o sin forma de saber quién llama: `reject` al instante (y la
 *    ausencia o la bienvenida automática si está prendida).
 * 4. Si no: la oferta SDP va cifrada a la caché (nunca a MariaDB), suena primero a quien tiene el chat y, a los
 *    `ring_assignee_seconds` (15 s), a todos los disponibles con «Contestar llamadas» que ven el chat; a los
 *    `ring_timeout_seconds` sin contestar, `reject`.
 *
 * La IA nunca contesta ni hace llamadas: aquí no se despierta al agente. Desde la 0.36.0, quien llama deja el permiso
 * temporal para devolverle la llamada (`CallPermissions::grant`, origen `callback`) si el número lo tiene prendido.
 */
final class ReceiveCall
{
    public function __construct(
        private readonly CurrentWorkspace $current,
        private readonly BusinessAppContacts $appContacts,
        private readonly AssignConversation $assign,
        private readonly CallRinging $ringing,
        private readonly CallLifecycle $lifecycle,
    ) {}

    public function handle(ChannelAccount $account, CallEvent $in): ?Call
    {
        if ($in->event !== 'connect' || $in->direction !== 'in' || ! CallingAccount::receives($account)) {
            return null;
        }
        $workspace = Workspace::query()->find($account->workspace_id);
        if ($workspace === null) {
            return null;
        }

        return $this->current->run($workspace, fn (): ?Call => $this->receive($workspace, $account, $in));
    }

    private function receive(Workspace $workspace, ChannelAccount $account, CallEvent $in): ?Call
    {
        $existing = Call::query()->where('channel_account_id', $account->id)->where('provider_call_id', $in->providerCallId)->first();
        if ($existing !== null) {
            return $existing;
        }
        $contact = $this->contact($workspace, $in);
        if ($contact !== null) {
            ContactName::fromWhatsApp($contact, $in->profileName); // el nombre de su WhatsApp, como en un mensaje (0.36.3)
        }
        try {
            [$call, $conversation, $opened] = DB::transaction(function () use ($workspace, $account, $in, $contact): array {
                $conversation = null;
                $opened = false;
                if ($contact !== null) {
                    $conversation = OpenChat::for($account, $contact->id);
                    // Una persona bloqueada (0.80.0) no suena ni vuelve a abrir su chat.
                    $opened = ! $conversation->isBlocked() && ($conversation->getAttribute('opened_at') === null || $conversation->resolved_at !== null);
                    $conversation->fill(['last_inbound_at' => $in->at, 'window_expires_at' => $in->at->addDay()]);
                    if (! $conversation->isBlocked()) {
                        $conversation->forceFill(['status' => 'open', 'last_message_at' => now()]);
                    }
                    if ($opened) {
                        // Un ciclo nuevo, como el de un mensaje entrante (OnInboundMessage).
                        $conversation->forceFill(['opened_at' => now(), 'resolved_at' => null, 'first_response_seconds' => null, 'ai_routed_at' => null]);
                    }
                    $conversation->save();
                }
                $call = Call::query()->create([
                    'workspace_id' => $workspace->id, 'channel_account_id' => $account->id,
                    'conversation_id' => $conversation?->id, 'contact_id' => $contact?->id,
                    'provider_call_id' => $in->providerCallId, 'direction' => 'in', 'status' => Call::RINGING,
                    'started_at' => $in->at,
                ]);

                return [$call, $conversation, $opened];
            });
        } catch (UniqueConstraintViolationException) {
            return Call::query()->where('channel_account_id', $account->id)->where('provider_call_id', $in->providerCallId)->first();
        }
        if ($conversation !== null && $opened) {
            ConversationEvent::record($workspace->id, $conversation->id, 'opened', 'system');
        }
        if ($conversation !== null && $conversation->isBlocked()) {
            $this->lifecycle->rejectByRule($account, $call, 'blocked');

            return $call->refresh();
        }
        // Devolver la llamada (0.36.0): con «permiso para devolver la llamada» prendido, Meta le da al negocio 7 días para
        // llamar a quien llamó (aunque nadie contestara); el webhook `call_permission_reply` lo confirma.
        if ($contact !== null && CallingAccount::of($account)['callback_permission']) {
            CallPermissions::grant($account, $contact->id, CallPermission::TEMPORARY, 'callback', null, $in->at);
        }

        if ($conversation === null) {
            $this->lifecycle->rejectByRule($account, $call, 'unknown_caller');

            return $call->refresh();
        }
        if (! BusinessHours::isOpen($workspace, BusinessHours::orDefault($workspace))) {
            $this->lifecycle->rejectByRule($account, $call, 'out_of_hours', $workspace);

            return $call->refresh();
        }
        // Quien tiene el chat suena primero; sin dueño, el reparto de siempre entre los disponibles.
        $assignee = $this->assign->auto($conversation);
        $conversation->refresh();
        $eligible = $this->ringing->eligible($conversation);
        if ($eligible === [] || $in->sdp === null) {
            $this->lifecycle->rejectByRule($account, $call, $in->sdp === null ? 'failed' : 'no_one_available', $workspace);

            return $call->refresh();
        }
        CallOffer::put($workspace->id, $call->id, $in->sdp);
        $first = $assignee !== null && in_array($assignee, $eligible, true) && count($eligible) > 1 ? [$assignee] : $eligible;
        $this->ringing->ring($call, $first);
        if (count($first) < count($eligible)) {
            RingEveryone::dispatch($workspace->id, $call->id)->delay(now()->addSeconds(self::seconds('ring_assignee_seconds', 15)));
        }
        RejectUnansweredCall::dispatch($workspace->id, $call->id)->delay(now()->addSeconds(self::seconds('ring_timeout_seconds', 45)));
        event(new InboxUpdated($workspace->id, $conversation->publicId(), 'call', $conversation->assignee_id));

        return $call;
    }

    /** La persona por su teléfono (se crea si no existe) o, sin teléfono, por su BSUID; null si no hay cómo saberlo. */
    private function contact(Workspace $workspace, CallEvent $in): ?Contact
    {
        if ($in->from !== null) {
            $e164 = Phone::toE164('+'.$in->from, strtoupper((string) ($workspace->country ?: 'CO')));
            if ($e164 !== null) {
                return PhoneContact::findOrCreate($workspace, $e164);
            }
        }

        return $in->userId !== null ? $this->appContacts->find($workspace, null, $in->userId) : null;
    }

    private static function seconds(string $key, int $default): int
    {
        return max(1, (int) config('igr-messaging.meta.calls.'.$key, $default));
    }
}
