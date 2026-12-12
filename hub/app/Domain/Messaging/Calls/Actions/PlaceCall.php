<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Calls\Actions;

use App\Domain\Consent\Policy\PolicyDecision;
use App\Domain\Consent\Policy\SendPolicy;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Messaging\Calls\Jobs\RejectUnansweredCall;
use App\Domain\Messaging\Calls\Models\Call;
use App\Domain\Messaging\Calls\Realtime\CallSignal;
use App\Domain\Messaging\Calls\Support\CallCost;
use App\Domain\Messaging\Calls\Support\CallingFailed;
use App\Domain\Messaging\Calls\Support\CallOffer;
use App\Domain\Messaging\Calls\Support\CallPermissions;
use App\Domain\Messaging\Calls\Support\CallUnavailable;
use App\Domain\Messaging\Calls\Support\MetaCalling;
use App\Domain\Messaging\Calls\Support\OutboundCalls;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;

/**
 * «Llamar» desde el chat (0.36.0, docs/diseno/llamadas-whatsapp.md §3.2): una persona del equipo llama por WhatsApp a
 * la persona del chat desde el navegador. La IA nunca llama: esto solo lo dispara `POST inbox/conversations/{id}/calls`.
 *
 * 1. Número oficial con las llamadas activadas, teléfono del contacto, sin otra llamada en curso en el chat ni de esa
 *    persona del equipo, **permiso vigente** (`CallPermissions::valid`) y menos de 100 llamadas conectadas del número en
 *    24 h (`OutboundCalls::blocker`).
 * 2. `SendPolicy::call` con el propósito (`service` si devuelve la llamada de quien acaba de llamar, `sales` si no):
 *    horario legal, domingos y festivos siempre; la de ventas además aparta el cupo de frecuencia de marketing.
 * 3. `connect` a Meta con la oferta SDP del navegador y `recording`/`transcription` en `DISABLED`. Sin permiso en Meta
 *    (138006) el permiso queda sin efecto aquí también. Si Meta falla, el cupo de frecuencia se devuelve.
 * 4. La llamada queda `ringing` (`direction = out`, `placed_by`, `purpose`, `country`); la respuesta SDP llega por el
 *    webhook (`TrackOutboundCall`) y, si nada pasa en `outbound_timeout_seconds`, el hub cuelga.
 */
final class PlaceCall
{
    public function __construct(
        private readonly MetaCalling $meta,
        private readonly SendPolicy $sendPolicy,
        private readonly OutboundCalls $calls,
    ) {}

    /** @throws CallUnavailable */
    public function handle(Workspace $workspace, Conversation $conversation, string $userId, string $sdp): Call
    {
        $account = ChannelAccount::query()->find($conversation->channel_account_id);
        $contact = Contact::query()->find($conversation->contact_id);
        if ($account === null || $contact === null) {
            throw new CallUnavailable('not_enabled', OutboundCalls::message('not_enabled'));
        }
        $phone = OutboundCalls::phone($contact, $workspace);
        $permission = CallPermissions::of($account->id, $contact->id);
        $blocker = OutboundCalls::blocker($account, $conversation, $phone, $permission, $userId);
        if ($blocker !== null || $phone === null) {
            throw new CallUnavailable($blocker['reason'] ?? 'no_phone', $blocker['message'] ?? OutboundCalls::message('no_phone'));
        }

        $purpose = OutboundCalls::purpose($account->id, $contact->id);
        $request = $this->calls->policyRequest($workspace, $contact, $account, $purpose);
        $reservedAt = CarbonImmutable::now();
        $decision = $this->sendPolicy->call($request, reserve: true);
        if ($decision->denied()) {
            throw new CallUnavailable('policy', PolicyDecision::label((string) $decision->reason));
        }
        if ($decision->deferred()) {
            throw new CallUnavailable('later', __('Ahora no se puede llamar: :reason.', ['reason' => mb_strtolower(PolicyDecision::label((string) $decision->reason))]), $decision->until);
        }

        try {
            $providerId = $this->meta->connect($account, $phone, $sdp);
        } catch (CallingFailed $e) {
            $this->sendPolicy->release($request, $reservedAt);
            if ($e->metaCode === '138006') {
                // Meta dice que no hay permiso (lo quitó la persona o venció): aquí también.
                CallPermissions::end($account, $contact->id, 'meta');
            }
            Log::warning('igr.calls.connect_failed', ['account' => $account->id, 'code' => $e->metaCode]);
            throw new CallUnavailable('meta', $e->getMessage());
        }

        $call = Call::query()->create([
            'workspace_id' => $workspace->id, 'channel_account_id' => $account->id,
            'conversation_id' => $conversation->id, 'contact_id' => $contact->id,
            'provider_call_id' => $providerId, 'direction' => 'out', 'status' => Call::RINGING,
            'placed_by' => $userId, 'purpose' => $purpose, 'country' => CallCost::country($phone),
            'started_at' => now(),
        ]);
        // La respuesta de Meta pudo llegar por el webhook antes de guardar la llamada (`TrackOutboundCall::early`).
        $early = TrackOutboundCall::takeEarly($workspace->id, $account->id, $providerId);
        if ($early !== null) {
            CallOffer::putAnswer($workspace->id, $call->id, $early);
            event(new CallSignal($workspace->id, $userId, 'call.connect', $call->id, $conversation->id, $call->status));
        }
        RejectUnansweredCall::dispatch($workspace->id, $call->id)
            ->delay(now()->addSeconds(max(10, (int) config('igr-messaging.meta.calls.outbound_timeout_seconds', 75))));
        event(new InboxUpdated($workspace->id, $conversation->publicId(), 'call', $conversation->assignee_id));

        return $call;
    }
}
