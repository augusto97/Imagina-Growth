<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Calls\Http;

use App\Domain\Consent\Policy\PolicyDecision;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Premium\InboxAccess;
use App\Domain\Messaging\Calls\Actions\PlaceCall;
use App\Domain\Messaging\Calls\Actions\RequestCallPermission;
use App\Domain\Messaging\Calls\Models\CallPermission;
use App\Domain\Messaging\Calls\Support\CallCost;
use App\Domain\Messaging\Calls\Support\CallingAccount;
use App\Domain\Messaging\Calls\Support\CallPermissions;
use App\Domain\Messaging\Calls\Support\CallUnavailable;
use App\Domain\Messaging\Calls\Support\OutboundCalls;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Support\WhatsAppInteractive;
use App\Domain\Templates\Models\Template;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * «Llamar» y «¿Te podemos llamar?» en el chat (0.36.0, docs/diseno/llamadas-whatsapp.md §3.2):
 *
 * - `GET inbox/conversations/{id}/calling`: si se ofrece (número oficial con las llamadas activadas), el permiso, el
 *   propósito (`service` o `sales`), lo que dice `SendPolicy` ahora, el costo estimado por minuto, el tope diario, la
 *   llamada en curso y cómo pedir el permiso (mensaje interactivo o plantilla) con sus topes.
 * - `POST inbox/conversations/{id}/calls {sdp}`: llama (`PlaceCall`) con la oferta SDP del navegador.
 * - `POST inbox/conversations/{id}/call-permission {text?, template_id?}`: pide el permiso (`RequestCallPermission`).
 *
 * Piden el interruptor de la plataforma (si no, 404), «Contestar llamadas» (`ws.answerCalls`), la bandeja y poder ver
 * ese chat (`InboxAccess`). Solo personas: la IA no tiene cómo llamar ni pedir el permiso.
 */
final class OutboundCallController
{
    public function __construct(
        private readonly CurrentWorkspace $current,
        private readonly InboxAccess $access,
        private readonly OutboundCalls $calls,
    ) {}

    public function show(Request $request, string $conversation): JsonResponse
    {
        $c = $this->find($request, $conversation);

        return response()->json(['data' => $this->state($c, InboxAccess::userId($request))]);
    }

    public function place(Request $request, string $conversation, PlaceCall $place): JsonResponse
    {
        $c = $this->find($request, $conversation);
        // La oferta SDP de un navegador mide unos pocos KB; el tope evita guardar en memoria cualquier cosa.
        $sdp = (string) $request->validate(['sdp' => ['required', 'string', 'max:20000', 'starts_with:v=0']])['sdp'];
        try {
            $call = $place->handle($this->current->get(), $c, InboxAccess::userId($request), $sdp);
        } catch (CallUnavailable $e) {
            return self::refused($e);
        }

        return response()->json(['data' => [
            'id' => $call->publicId(), 'status' => $call->status, 'direction' => $call->direction, 'purpose' => $call->purpose,
            'conversation_id' => $c->publicId(), 'started_at' => $call->started_at->toIso8601String(),
            'timeout_seconds' => (int) config('igr-messaging.meta.calls.outbound_timeout_seconds', 75),
        ]], 201);
    }

    public function requestPermission(Request $request, string $conversation, RequestCallPermission $ask): JsonResponse
    {
        $c = $this->find($request, $conversation);
        $data = $request->validate([
            'text' => ['nullable', 'string', 'max:'.WhatsAppInteractive::BUTTONS_BODY],
            'template_id' => ['nullable', 'string', 'max:40'],
        ]);
        try {
            $out = $ask->handle($this->current->get(), $c, InboxAccess::userId($request), $data['text'] ?? null, $data['template_id'] ?? null);
        } catch (CallUnavailable $e) {
            return self::refused($e);
        }

        return response()->json(['data' => ['via' => $out['via'], 'message_id' => $out['message_id'], 'sent_at' => $out['request']->sent_at->toIso8601String()]], 201);
    }

    /** @return array<string, mixed> */
    private function state(Conversation $c, string $userId): array
    {
        $account = ChannelAccount::query()->find($c->channel_account_id);
        if ($account === null || ! CallingAccount::receives($account)) {
            return ['offered' => false];
        }
        $workspace = $this->current->get();
        $contact = Contact::query()->find($c->contact_id);
        $phone = OutboundCalls::phone($contact, $workspace);
        $permission = $contact !== null ? CallPermissions::of($account->id, $contact->id) : null;
        $purpose = $contact !== null ? OutboundCalls::purpose($account->id, $contact->id) : 'sales';
        $blocker = OutboundCalls::blocker($account, $c, $phone, $permission, $userId);
        $policy = $contact !== null && $phone !== null ? $this->calls->policy($workspace, $contact, $account, $purpose) : null;
        $live = OutboundCalls::live($c);
        $policyBlocks = $policy !== null && ! $policy->allowed();

        return [
            'offered' => true,
            'can_call' => $blocker === null && ! $policyBlocks,
            'reason' => $blocker['reason'] ?? ($policyBlocks ? ($policy->deferred() ? 'later' : 'policy') : null),
            'message' => $blocker['message'] ?? ($policyBlocks ? PolicyDecision::label((string) $policy->reason) : null),
            'permission' => CallPermissions::state($permission),
            'purpose' => $purpose,
            'policy' => $policy === null ? null : [
                'allowed' => $policy->allowed(),
                'reason' => $policy->reason,
                'label' => $policy->reason !== null ? PolicyDecision::label($policy->reason) : null,
                'until' => $policy->until?->toIso8601String(),
            ],
            'cost' => CallCost::quote($workspace, CallCost::country($phone)),
            'daily' => ['used' => CallPermissions::connectedToday($account->id), 'max' => CallPermissions::connectedPerDay()],
            'live' => $live === null ? null : ['id' => $live->publicId(), 'status' => $live->status, 'direction' => $live->direction,
                'mine' => $live->placed_by === $userId || $live->answered_by === $userId],
            'request' => $this->requestState($c, $account, $contact, $phone, $permission),
        ];
    }

    /** @return array<string, mixed> */
    private function requestState(Conversation $c, ChannelAccount $account, ?Contact $contact, ?string $phone, ?CallPermission $permission): array
    {
        $open = $c->window_expires_at !== null && $c->window_expires_at->isFuture();
        $templates = $open ? [] : OutboundCalls::permissionTemplates($account);
        $limit = $contact !== null ? CallPermissions::requestLimit($account->id, $contact->id) : null;
        $why = match (true) {
            $phone === null || $contact === null => 'no_phone',
            CallPermissions::valid($permission) => 'has_permission',
            $limit !== null => 'request_limit',
            ! $open && $templates === [] => 'needs_template',
            default => null,
        };

        return [
            'can' => $why === null,
            'via' => $open ? 'interactive' : 'template',
            'reason' => $why,
            'message' => $why !== null ? OutboundCalls::message($why) : null,
            'until' => $limit !== null ? $limit['until']->toIso8601String() : null,
            'templates' => array_map(fn (Template $t) => ['id' => $t->publicId(), 'name' => (string) $t->name, 'category' => $t->category], $templates),
            'default_text' => OutboundCalls::defaultRequestText($this->current->get()),
            'text_max' => WhatsAppInteractive::BUTTONS_BODY,
        ];
    }

    private static function refused(CallUnavailable $e): JsonResponse
    {
        return response()->json(['message' => $e->getMessage(), 'reason' => $e->reason, 'until' => $e->until?->toIso8601String()], $e->reason === 'meta' ? 422 : 409);
    }

    private function find(Request $request, string $conversation): Conversation
    {
        abort_unless(CallingAccount::platformOn(), 404);
        Gate::authorize('ws.answerCalls');

        return $this->access->find($request, $conversation);
    }
}
