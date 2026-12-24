<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Calls\Support;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Inbox\Jobs\SendAutoReply;
use App\Domain\Inbox\Jobs\WatchResponseTime;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Inbox\Support\AutoReply;
use App\Domain\Inbox\Support\WaitingChats;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Messaging\Calls\Models\Call;
use App\Domain\Messaging\Calls\Realtime\CallSignal;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;

/**
 * El final de una llamada de WhatsApp (0.35.0), en un solo lugar para el webhook `terminate`, el rechazo del hub (nadie
 * disponible, fuera de horario, nadie contestó a tiempo) y los botones de la bandeja:
 *
 * - `finish()`: un `UPDATE` condicional desde los estados dados (solo una vez, aunque Meta repita el webhook o dos
 *   personas toquen a la vez); después borra la oferta SDP, deja de sonar, deja el evento `call` en la historia del chat
 *   («Llamada de 4 min · la atendió Ana» o «Llamada perdida»), y una perdida deja el chat esperando a una persona.
 * - `rejectByRule()`: `reject` a Meta y `missed` con el motivo; si nadie podía contestar, la ausencia o la bienvenida
 *   automática de la 0.32.0 si está prendida.
 *
 * En las que hace el negocio (0.36.0) el aviso va a quien llamó, una sin contestar no deja el chat esperando y la racha
 * del permiso se actualiza (`CallPermissions::afterOutbound`; si llega a 4, el evento `call_permission` `revoked`).
 */
final class CallLifecycle
{
    public function __construct(
        private readonly MetaCalling $meta,
        private readonly CallRinging $ringing,
    ) {}

    /**
     * @param  list<string>  $from  los estados desde los que puede pasar
     * @param  array<string, mixed>  $attributes
     */
    public function finish(Call $call, array $from, string $status, array $attributes = []): bool
    {
        $values = array_replace(['status' => $status, 'ended_at' => now(), 'updated_at' => now()], $attributes);
        $moved = Call::query()->whereKey($call->id)->whereIn('status', $from)->update($values) === 1;
        if (! $moved) {
            return false;
        }
        $call->refresh();
        CallOffer::forget($call->workspace_id, $call->id);
        CallOffer::forgetAnswer($call->workspace_id, $call->id);
        $outbound = $call->isOutbound();
        if (! $outbound) {
            $this->ringing->stop($call, $call->answered_by);
        }
        $signalTo = $outbound ? $call->placed_by : $call->answered_by;
        if ($signalTo !== null) {
            event(new CallSignal($call->workspace_id, $signalTo, 'call.ended', $call->id, $call->conversation_id, $call->status));
        }
        // Las llamadas del negocio (0.36.0): la racha de «no contestó» del permiso; 4 seguidas lo quitan.
        $revoked = $outbound && CallPermissions::afterOutbound($call);
        $conversation = $call->conversation_id !== null ? Conversation::query()->find($call->conversation_id) : null;
        if ($conversation !== null) {
            $actor = $outbound ? ($call->placed_by ?? 'system') : ($call->answered_by ?? $call->rejected_by ?? 'contact');
            ConversationEvent::record($call->workspace_id, $conversation->id, 'call', $actor, self::eventData($call));
            if ($revoked) {
                ConversationEvent::record($call->workspace_id, $conversation->id, 'call_permission', 'system', ['state' => 'revoked', 'reason' => 'unanswered']);
            }
            // A quien está bloqueado (0.80.0) nadie le debe una respuesta.
            if (! $outbound && ! $conversation->isBlocked() && (in_array($call->status, [Call::MISSED, Call::REJECTED], true) || ($call->status === Call::FAILED && $call->answered_at === null))) {
                // Una llamada perdida deja el chat esperando a una persona (WaitingChats y «Hoy»).
                $starts = WaitingChats::clock($conversation) === null;
                $conversation->forceFill([
                    'unread_count' => (int) $conversation->unread_count + 1,
                    'awaiting_since' => $conversation->getAttribute('awaiting_since') ?? $call->started_at,
                    'last_message_at' => now(),
                    'status' => 'open',
                ])->save();
                if ($starts) {
                    WatchResponseTime::begin($conversation);
                }
            }
            event(new InboxUpdated($call->workspace_id, $conversation->publicId(), 'call', $conversation->assignee_id));
        }

        return true;
    }

    /** El hub rechaza la llamada por una regla (nadie disponible, fuera de horario, nadie contestó a tiempo, sin contacto). */
    public function rejectByRule(ChannelAccount $account, Call $call, string $reason, ?Workspace $workspace = null): void
    {
        try {
            $this->meta->act($account, $call->provider_call_id, 'reject');
        } catch (CallingFailed $e) {
            // Meta ya la terminó o no responde: igual queda perdida aquí; Meta corta sola a los 30–60 s.
            Log::warning('igr.calls.reject_failed', ['call' => $call->id, 'code' => $e->metaCode]);
        }
        $moved = $this->finish($call, [Call::RINGING], Call::MISSED, ['end_reason' => $reason]);
        if ($moved && $workspace !== null && in_array($reason, ['no_one_available', 'out_of_hours'], true)) {
            $this->autoReply($workspace, $call);
        }
    }

    /** La bienvenida o la ausencia sin IA (0.32.0, C10) si está prendida: el cliente sabe cuándo le responden. */
    private function autoReply(Workspace $workspace, Call $call): void
    {
        $conversation = $call->conversation_id !== null ? Conversation::query()->find($call->conversation_id) : null;
        if ($conversation === null) {
            return;
        }
        $contact = Contact::query()->find($conversation->contact_id);
        if (! ContactRelationship::contactFlags($contact)['alerts']) {
            return;
        }
        $kind = AutoReply::due($workspace, $conversation, AgentSettings::current($workspace->id), null);
        if ($kind !== null) {
            // La llamada hace de «mensaje»: la clave `auto:{chat}:{llamada}` no se repite y no sale si alguien ya escribió.
            SendAutoReply::dispatch($workspace->id, $conversation->id, $call->id, $kind);
        }
    }

    /** @return array<string, mixed> lo que va en el evento `call` de la historia del chat (`user`: quien contestó o rechazó) */
    public static function eventData(Call $call): array
    {
        $user = $call->isOutbound() ? $call->placed_by : ($call->answered_by ?? $call->rejected_by);

        return array_filter([
            'call' => $call->publicId(),
            'status' => $call->status,
            'direction' => $call->direction,
            'seconds' => $call->duration_seconds ?? self::seconds($call),
            'user' => $user !== null ? PrefixedId::encode(User::ID_PREFIX, $user) : null,
            'reason' => $call->end_reason,
            'purpose' => $call->purpose,
        ], fn ($v) => $v !== null);
    }

    /** La duración de una llamada contestada según el hub (Meta la corrige con su `terminate`). */
    public static function seconds(Call $call): ?int
    {
        if ($call->answered_at === null) {
            return null;
        }
        $end = $call->ended_at !== null ? CarbonImmutable::instance($call->ended_at) : CarbonImmutable::now();

        return max(0, (int) CarbonImmutable::instance($call->answered_at)->diffInSeconds($end));
    }
}
