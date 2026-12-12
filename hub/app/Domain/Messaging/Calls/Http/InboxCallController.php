<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Calls\Http;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Premium\InboxAccess;
use App\Domain\Inbox\Queries\InboxQuery;
use App\Domain\Messaging\Calls\Actions\AnswerCall;
use App\Domain\Messaging\Calls\Actions\HangUpCall;
use App\Domain\Messaging\Calls\Actions\RejectCall;
use App\Domain\Messaging\Calls\Models\Call;
use App\Domain\Messaging\Calls\Queries\CallStats;
use App\Domain\Messaging\Calls\Support\CallCost;
use App\Domain\Messaging\Calls\Support\CallingAccount;
use App\Domain\Messaging\Calls\Support\CallOffer;
use App\Domain\Messaging\Calls\Support\CallRinging;
use App\Domain\Messaging\Calls\Support\CallUnavailable;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Queries\LastInbound;
use App\Domain\Workspaces\Models\User;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Las llamadas de WhatsApp en la bandeja (0.35.0, docs/diseno/llamadas-whatsapp.md §3.1): las que me están sonando o
 * estoy atendiendo, el detalle de una (con la oferta SDP de Meta **solo** si suena y la puedo contestar), contestar,
 * rechazar y colgar, y las cifras. Contestar, rechazar y ver piden «Contestar llamadas» (`ws.answerCalls`), la bandeja y
 * poder ver ese chat (como `InboxAccess`); lo de otro espacio de trabajo o fuera de la vista es 404. Con el interruptor de
 * la plataforma apagado, todo es 404.
 */
final class InboxCallController
{
    /** Cuánto puede durar una llamada que se muestra como «en curso» (después, `EndCall` o el cierre ya la terminaron). */
    private const LIVE_HOURS = 4;

    public function __construct(
        private readonly CurrentWorkspace $current,
        private readonly InboxQuery $inbox,
        private readonly CallRinging $ringing,
    ) {}

    /** GET /api/w/{ws}/inbox/calls — lo que me suena y lo que estoy atendiendo (al recargar la página). */
    public function index(Request $request): JsonResponse
    {
        $this->gate();
        $user = InboxAccess::userId($request);
        $ringing = Call::query()->where('status', Call::RINGING)->where('direction', 'in')->where('started_at', '>=', now()->subMinutes(5))->orderBy('started_at')->limit(10)->get();
        $mine = Call::query()->where('status', Call::ANSWERED)->where('answered_by', $user)
            ->where('answered_at', '>=', now()->subHours(self::LIVE_HOURS))->orderByDesc('answered_at')->limit(3)->get();
        // 0.36.0: la que estoy haciendo y todavía timbra (al recargar la página se cuelga: el navegador perdió el audio).
        $dialing = Call::query()->where('status', Call::RINGING)->where('direction', 'out')->where('placed_by', $user)
            ->where('started_at', '>=', now()->subMinutes(5))->orderByDesc('started_at')->limit(1)->get();
        $calls = $ringing->merge($mine)->merge($dialing);
        $conversations = Conversation::query()->whereIn('id', $calls->pluck('conversation_id')->filter()->unique()->values())->get()->keyBy('id');
        $out = [];
        foreach ($calls as $call) {
            $conversation = $call->conversation_id !== null ? $conversations->get($call->conversation_id) : null;
            // Solo lo que de verdad le sonó (primero suena a quien tiene el chat) y que todavía puede contestar.
            if ($call->status === Call::RINGING && ! $call->isOutbound() && (! in_array($user, $this->ringing->rung($call), true) || ! $this->canAnswer($user, $conversation))) {
                continue;
            }
            $out[] = $this->present($call, $conversation, $user, false);
        }

        return response()->json(['data' => $out]);
    }

    /** GET /api/w/{ws}/inbox/calls/{call} */
    public function show(Request $request, string $call): JsonResponse
    {
        $this->gate();
        $user = InboxAccess::userId($request);
        [$model, $conversation] = $this->find($request, $call);

        return response()->json(['data' => $this->present($model, $conversation, $user, true)]);
    }

    /** POST /api/w/{ws}/inbox/calls/{call}/answer {sdp} */
    public function answer(Request $request, string $call, AnswerCall $answer): JsonResponse
    {
        $this->gate();
        $user = InboxAccess::userId($request);
        [$model, $conversation] = $this->find($request, $call);
        // La respuesta SDP de un navegador mide unos pocos KB; el tope evita guardar en memoria cualquier cosa.
        $sdp = (string) $request->validate(['sdp' => ['required', 'string', 'max:20000', 'starts_with:v=0']])['sdp'];
        abort_unless($this->canAnswer($user, $conversation), 403);

        return $this->run(fn () => $answer->handle($model, $user, $sdp), $conversation, $user);
    }

    /** POST /api/w/{ws}/inbox/calls/{call}/reject */
    public function reject(Request $request, string $call, RejectCall $reject): JsonResponse
    {
        $this->gate();
        $user = InboxAccess::userId($request);
        [$model, $conversation] = $this->find($request, $call);
        abort_unless($this->canAnswer($user, $conversation), 403);

        return $this->run(fn () => $reject->handle($model, $user), $conversation, $user);
    }

    /** POST /api/w/{ws}/inbox/calls/{call}/hangup */
    public function hangup(Request $request, string $call, HangUpCall $hangUp): JsonResponse
    {
        $this->gate();
        $user = InboxAccess::userId($request);
        [$model, $conversation] = $this->find($request, $call);

        return $this->run(fn () => $hangUp->handle($model, $user), $conversation, $user);
    }

    /** GET /api/w/{ws}/inbox/calls/stats?days= — las cifras de la bandeja (Métricas). */
    public function stats(Request $request): JsonResponse
    {
        abort_unless(CallingAccount::platformOn(), 404);
        Gate::authorize('ws.useInbox');
        $days = (int) ($request->validate(['days' => ['nullable', Rule::in(['7', '30', '90', 7, 30, 90])]])['days'] ?? 30) ?: 30;

        return response()->json(['data' => CallStats::offered($this->current->get(), now()->subDays($days)->startOfDay(), now()->addSecond())]);
    }

    /** @param  callable(): Call  $action */
    private function run(callable $action, ?Conversation $conversation, string $user): JsonResponse
    {
        try {
            $call = $action();
        } catch (CallUnavailable $e) {
            return response()->json(['message' => $e->getMessage(), 'reason' => $e->reason], $e->reason === 'meta' ? 422 : 409);
        }

        return response()->json(['data' => $this->present($call, $conversation, $user, false)]);
    }

    /** @return array<string, mixed> */
    private function present(Call $call, ?Conversation $conversation, string $user, bool $withOffer): array
    {
        $contact = $call->contact_id !== null ? Contact::query()->find($call->contact_id) : null;
        $account = ChannelAccount::query()->find($call->channel_account_id);
        $last = $contact !== null ? (LastInbound::forContacts([$contact->id])[$contact->id] ?? null) : null;
        $answeredBy = $call->answered_by !== null ? User::query()->find($call->answered_by) : null;
        $outbound = $call->isOutbound();
        $canAnswer = ! $outbound && $call->status === Call::RINGING && $this->canAnswer($user, $conversation);
        $placedBy = $call->placed_by !== null ? User::query()->find($call->placed_by) : null;
        $myDial = $outbound && $call->placed_by === $user;

        return [
            'id' => $call->publicId(),
            'status' => $call->status,
            'direction' => $call->direction,
            'conversation_id' => $conversation?->publicId(),
            'contact' => [
                'id' => $contact?->publicId(),
                'name' => $contact !== null ? InboxQuery::name($contact, Channel::WhatsApp) : __('Cliente de WhatsApp'),
            ],
            'channel' => $account !== null ? ['id' => $account->publicId(), 'name' => (string) $account->display_name] : null,
            'last_message' => $last !== null && $last['text'] !== null && Gate::allows('ws.useInbox') ? ['text' => $last['text'], 'at' => $last['at']] : null,
            'started_at' => $call->started_at->toIso8601String(),
            'answered_at' => $call->answered_at?->toIso8601String(),
            'ended_at' => $call->ended_at?->toIso8601String(),
            'duration_seconds' => $call->duration_seconds,
            'answered_by' => $answeredBy !== null ? ['id' => $answeredBy->publicId(), 'name' => (string) $answeredBy->name] : null,
            'placed_by' => $placedBy !== null ? ['id' => $placedBy->publicId(), 'name' => (string) $placedBy->name] : null,
            'purpose' => $call->purpose,
            'mine' => $outbound ? $myDial : $call->answered_by === $user,
            'can_answer' => $canAnswer,
            'end_reason' => $call->end_reason,
            // La oferta de Meta solo a quien la puede contestar y mientras suena (la caché la borra al contestar).
            'offer' => $withOffer && $canAnswer ? CallOffer::get($call->workspace_id, $call->id) : null,
            // 0.36.0: la respuesta SDP de Meta a una llamada que hago yo (por si la señal en tiempo real no llegó).
            'answer' => $withOffer && $myDial && in_array($call->status, [Call::RINGING, Call::ANSWERED], true) ? CallOffer::answer($call->workspace_id, $call->id) : null,
            'cost' => $outbound && $call->cost_minor !== null && $call->currency !== null
                ? ['amount' => CallCost::major((int) $call->cost_minor, (string) $call->currency), 'currency' => $call->currency] : null,
            'ring_timeout_seconds' => (int) ($outbound ? config('igr-messaging.meta.calls.outbound_timeout_seconds', 75) : config('igr-messaging.meta.calls.ring_timeout_seconds', 45)),
        ];
    }

    private function canAnswer(string $user, ?Conversation $conversation): bool
    {
        $role = $this->current->role();

        return $role !== null && CallRinging::canAnswer($role, $user, $conversation);
    }

    private function gate(): void
    {
        abort_unless(CallingAccount::platformOn(), 404);
        Gate::authorize('ws.answerCalls');
        Gate::authorize('ws.useInbox');
    }

    /** @return array{0: Call, 1: Conversation|null} */
    private function find(Request $request, string $publicId): array
    {
        $id = PrefixedId::decode(Call::ID_PREFIX, $publicId);
        $call = $id !== null ? Call::query()->find($id) : null;
        abort_if($call === null, 404);
        $conversation = null;
        if ($call->conversation_id !== null) {
            $conversation = $this->inbox->visible(Conversation::query(), InboxAccess::userId($request), InboxAccess::seesAll())->find($call->conversation_id);
            abort_if($conversation === null, 404);
        }

        return [$call, $conversation];
    }
}
