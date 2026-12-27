<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Actions;

use App\Domain\Inbox\Actions\SendInboxMessage;
use App\Domain\Inbox\Actions\UpdateConversation;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Inbox\Support\ChatPreview;
use App\Domain\Inbox\Support\InboxAlerts;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\SalesAgent;
use App\Domain\Intelligence\Ai\Agent\Support\AiServiceMessage;
use App\Domain\Intelligence\Ai\Agent\Support\ReviewConflict;
use App\Domain\Intelligence\Ai\Agent\Support\ReviewTopics;
use App\Domain\Intelligence\Ai\Exceptions\AiUnavailable;
use App\Domain\Intelligence\Ai\Support\AiFailureMessage;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Resolver una respuesta que espera revisión (0.22.0, docs/diseno/acciones-revisor.md §3.3). Cada camino reclama el turno
 * con `lockForUpdate` (solo uno gana: dos «Aprobar» no envían dos veces y lo vencido ya no se aprueba) y después actúa:
 *
 * - `approve`: envía por `SendInboxMessage` con la persona como autora y `keep_ai` (la IA sigue en el chat);
 *   `approved` o `edited` si cambió el texto (cuenta como respuesta del equipo y alimenta `LearnFromTeamReply`). Sin
 *   cambios y con el cliente que escribió después, no envía (`stale`).
 * - `discard`: el chat queda con la persona (pausa de la IA como cuando el equipo escribe).
 * - `regenerate`: un turno `assist` nuevo sobre el último mensaje del cliente queda como la revisión pendiente.
 * - `expire` (`igr:agent:reviews`): `send` envía la respuesta tal cual si la ventana sigue abierta y el cliente no
 *   escribió después; si no, o con `handoff`, pasa el chat con el motivo `review_timeout`.
 *
 * Al resolverse, el chat vuelve al motivo que tenía antes de la revisión (`validation.review.prior_hold`).
 */
final class ResolveAgentReview
{
    /** `approve` no envió: el cliente escribió después y la respuesta no cambió. */
    public const STALE = 'stale';

    public function __construct(
        private readonly SendInboxMessage $send,
        private readonly UpdateConversation $update,
        private readonly AiServiceMessage $messages,
        private readonly SalesAgent $agent,
        private readonly SendTurnFiles $files,
    ) {}

    /** La respuesta que espera revisión en el chat, si hay. */
    public static function pending(Conversation $conversation): ?AgentTurn
    {
        if ($conversation->ai_review_turn_id === null) {
            return null;
        }
        $turn = AgentTurn::query()->where('workspace_id', $conversation->workspace_id)->find($conversation->ai_review_turn_id);

        return $turn !== null && $turn->approval_status === 'pending' ? $turn : null;
    }

    /**
     * La revisión pendiente como la ven la bandeja y el chat (`ai_review`): el turno, el tema, cuándo vence y si el cliente
     * escribió después; en el chat, también el texto propuesto y por qué la pidió el modelo.
     *
     * @return array<string, mixed>
     */
    public static function present(AgentTurn $turn, ?bool $stale = null, bool $withText = false): array
    {
        return [
            'turn' => $turn->publicId(),
            'topic' => (string) $turn->approval_topic,
            'topic_title' => ReviewTopics::title(AgentSettings::current($turn->workspace_id), $turn->approval_topic),
            'due_at' => $turn->approval_due_at?->toIso8601String(),
            'stale' => $stale ?? self::stale($turn),
        ] + ($withText ? [
            'text' => (string) $turn->suggestion,
            'why' => ((array) (((array) ($turn->validation ?? []))['review'] ?? []))['why'] ?? null,
            // Los archivos que salen con la respuesta al aprobarla (0.87.0).
            'files' => SendTurnFiles::shown($turn),
        ] : []);
    }

    /** El cliente escribió después del mensaje que atendía la respuesta: puede que ya no conteste lo último. */
    public static function stale(AgentTurn $turn): bool
    {
        if ($turn->conversation_id === null || $turn->inbound_message_id === null) {
            return false;
        }

        return Message::query()->where('conversation_id', $turn->conversation_id)->asked()->where('id', '>', $turn->inbound_message_id)->exists();
    }

    /**
     * Aprobar: envía la respuesta. Si el cliente escribió después y la respuesta es la misma que preparó la IA, no sale
     * (puede que ya no conteste lo último: `status = stale` y la tarjeta ofrece «Preparar otra respuesta»); con el texto
     * cambiado sí sale, porque la persona ya vio el chat.
     *
     * @return array{status: string, message_id: string|null, until: string|null, reason: string|null, text: string|null, approval_status: string, stale: bool, rest?: string}
     *
     * @throws ReviewConflict si ya no espera revisión
     * @throws InvalidArgumentException si no hay texto que enviar
     */
    public function approve(Conversation $conversation, string $userId, ?string $text = null): array
    {
        $text = $text !== null ? trim($text) : null;
        $claimed = DB::transaction(function () use ($conversation, $userId, $text): ?array {
            $turn = $this->claim($conversation);
            $original = trim((string) ($turn->suggestion ?? ''));
            $final = $text !== null && $text !== '' ? $text : $original;
            if ($final === '') {
                throw new InvalidArgumentException(__('Escribe el mensaje.'));
            }
            if ($final === $original && self::stale($turn)) {
                return null;
            }
            $turn->forceFill(['approval_status' => $final === $original ? 'approved' : 'edited', 'approved_by' => $userId, 'approved_at' => now()])->save();

            return [$turn, $final];
        });
        if ($claimed === null) {
            return ['status' => self::STALE, 'message_id' => null, 'until' => null, 'reason' => null, 'text' => null, 'approval_status' => 'pending', 'stale' => true];
        }
        /** @var AgentTurn $turn */
        [$turn, $final] = $claimed;
        $stale = self::stale($turn);
        $conversation->refresh();
        try {
            // Cada texto con su clave (0.85.0): el mismo manda solo las partes que faltaban y uno corregido sale entero.
            $clientId = 'review-'.$turn->id.'-'.substr(sha1($final), 0, 12);
            $result = $this->send->handle($conversation, ['type' => 'text', 'client_id' => $clientId, 'text' => $final, 'keep_ai' => true]
                + ($conversation->isMail() && $turn->inbound_message_id !== null ? ['reply_to' => PrefixedId::encode(Message::ID_PREFIX, $turn->inbound_message_id)] : []), $userId);
        } catch (InvalidArgumentException $e) {
            $this->reopen($turn);

            throw $e;
        }
        if (! in_array($result['status'], [DispatchResult::QUEUED, DispatchResult::DUPLICATE], true)) {
            // No salió (fuera de la ventana o de la hora legal): sigue esperando para que la persona decida. Si salió una parte, lo
            // que espera es lo que faltó (0.85.0).
            $this->reopen($turn, $result['rest'] ?? null);

            return $result + ['approval_status' => 'pending', 'stale' => $stale];
        }
        $this->release($conversation, $turn);
        $this->resolved($conversation, $turn, (string) $turn->approval_status, $userId);
        $this->files->handle($turn, $conversation, person: $userId);

        return $result + ['approval_status' => (string) $turn->approval_status, 'stale' => $stale];
    }

    /** @throws ReviewConflict si ya no espera revisión */
    public function discard(Conversation $conversation, string $userId): void
    {
        $turn = DB::transaction(function () use ($conversation, $userId): AgentTurn {
            $turn = $this->claim($conversation);
            $turn->forceFill(['approval_status' => 'discarded', 'approved_by' => $userId, 'approved_at' => now()])->save();

            return $turn;
        });
        $conversation->refresh();
        // Como cuando el equipo escribe: la IA se pausa en el chat y la revisión queda cerrada.
        $this->update->pauseForTeam($conversation, $userId, true);
        $this->resolved($conversation, $turn, 'discarded', $userId);
    }

    /**
     * «Preparar otra respuesta»: un turno `assist` nuevo sobre el último mensaje del cliente. Si la IA prepara una, queda
     * como la revisión pendiente (la anterior, `replaced`); si decide pasar el chat, gana el traspaso; si falla, sigue la
     * de antes.
     *
     * @return array{status: 'awaiting_approval'|'handoff', turn: AgentTurn}
     *
     * @throws ReviewConflict si ya no espera revisión
     * @throws InvalidArgumentException si la IA no pudo preparar otra
     */
    public function regenerate(Conversation $conversation, string $userId): array
    {
        if (self::pending($conversation) === null) {
            throw new ReviewConflict;
        }
        // El mismo candado que las respuestas del agente en el chat: nunca dos turnos a la vez. No lo espera (0.84.0): si la IA ya
        // trabaja en este chat, lo dice enseguida en lugar de ocupar 30 segundos un hilo del panel.
        $lock = Cache::lock('igr-agent:conversation:'.$conversation->id, 170);
        if (! $lock->get()) {
            throw new InvalidArgumentException(__('La IA ya está preparando una respuesta en este chat. Espera unos segundos.'));
        }
        try {
            $new = $this->agent->draftForReview($conversation);
            if ($new?->status === 'failed') {
                throw SalesAgent::failure($new);
            }
        } catch (AiUnavailable $e) {
            throw new InvalidArgumentException(AiFailureMessage::for($e->reason, $e->errorCode, $e->detail, 'sales_agent', false, $conversation->workspace_id)['message'], previous: $e);
        } finally {
            $lock->release();
        }
        if ($new === null || ! in_array($new->status, ['suggested', 'handoff'], true) || ($new->status === 'suggested' && trim((string) $new->suggestion) === '')) {
            throw new InvalidArgumentException(__('No pude preparar otra respuesta; intenta de nuevo en un momento.'));
        }

        return DB::transaction(function () use ($conversation, $new, $userId): array {
            $old = $this->claim($conversation);
            $old->forceFill(['approval_status' => 'replaced', 'approved_by' => $userId, 'approved_at' => now()])->save();
            $c = Conversation::query()->whereKey($conversation->id)->lockForUpdate()->firstOrFail();
            if ($new->status === 'handoff') {
                // La IA decidió que lo atienda una persona: el traspaso ya quedó (`UpdateConversation::handoff`).
                $c->forceFill(['ai_review_turn_id' => null])->save();
                ConversationEvent::record($c->workspace_id, $c->id, 'review_resolved', $userId, ['turn' => $old->publicId(), 'result' => 'handoff']);
                event(new InboxUpdated($c->workspace_id, $c->publicId(), 'review', $c->assignee_id));

                return ['status' => 'handoff', 'turn' => $new];
            }
            $topic = (string) ($new->approval_topic ?? $old->approval_topic);
            $settings = AgentSettings::current($c->workspace_id);
            $described = ReviewTopics::describe($settings, $topic);
            $validation = (array) ($new->validation ?? []);
            $validation['review'] = $described + array_diff_key((array) (((array) ($old->validation ?? []))['review'] ?? []), ['topic' => 1, 'title' => 1]);
            $new->forceFill([
                'status' => 'awaiting_approval', 'approval_status' => 'pending', 'approval_topic' => $topic,
                'approval_due_at' => now()->addMinutes($settings->reviewRules()['timeout_minutes']), 'validation' => $validation,
            ])->save();
            $c->forceFill(['ai_review_turn_id' => $new->id])->save();
            ConversationEvent::record($c->workspace_id, $c->id, 'review_requested', $userId, ['turn' => $new->publicId()] + $described + ['regenerated' => true]);
            event(new InboxUpdated($c->workspace_id, $c->publicId(), 'review', $c->assignee_id));

            return ['status' => 'awaiting_approval', 'turn' => $new];
        });
    }

    /**
     * Vence una revisión sin respuesta (`igr:agent:reviews`). Si el chat ya no la espera (otro ciclo, un traspaso o el
     * equipo escribió), solo queda `expired`.
     *
     * @return string `sent`, `handoff`, `silent` o `skipped` (ya no estaba pendiente)
     */
    public function expire(AgentTurn $turn): string
    {
        $claimed = DB::transaction(function () use ($turn): ?array {
            $t = AgentTurn::query()->whereKey($turn->id)->lockForUpdate()->first();
            if ($t === null || $t->approval_status !== 'pending') {
                return null;
            }
            $t->forceFill(['approval_status' => 'expired'])->save();
            $c = $t->conversation_id !== null ? Conversation::query()->whereKey($t->conversation_id)->lockForUpdate()->first() : null;
            $waiting = $c !== null && $c->ai_review_turn_id === $t->id && $c->ai_hold === 'review';
            if ($c !== null && ! $waiting && $c->ai_review_turn_id === $t->id) {
                $c->forceFill(['ai_review_turn_id' => null])->save();
            }

            return ['turn' => $t, 'conversation' => $waiting ? $c : null];
        });
        if ($claimed === null) {
            return 'skipped';
        }
        /** @var AgentTurn $t */
        $t = $claimed['turn'];
        /** @var Conversation|null $c */
        $c = $claimed['conversation'];
        if ($c === null) {
            return 'silent';
        }
        $settings = AgentSettings::current($c->workspace_id);
        $topic = ReviewTopics::title($settings, (string) $t->approval_topic);
        if ($settings->reviewRules()['on_timeout'] === 'send' && ! self::stale($t)) {
            $sent = $this->messages->send($c, (string) $t->suggestion, 'agent:'.$t->id);
            if ($sent !== null) {
                $t->forceFill(['reply_message_id' => $sent])->save();
                $this->release($c, $t);
                $this->resolved($c, $t, 'expired', 'ai', ['sent' => true]);
                $this->files->handle($t, $c);
                $this->notifyExpired($c, $t, __('Venció la revisión: la IA le respondió a :name (:topic)', ['name' => ChatPreview::name($c), 'topic' => $topic]));

                return 'sent';
            }
        }
        $c->forceFill(['ai_review_turn_id' => null])->save();
        if (self::windowOpen($c)) {
            $this->messages->send($c, __('Te comunico con una persona de nuestro equipo; en breve te responde.'), 'agent:'.$t->id.':handoff');
        }
        // El traspaso avisa a quien atiende el chat («nadie revisó a tiempo una respuesta delicada»).
        $this->update->handoff($c, 'review_timeout', 'ai');
        $this->resolved($c, $t, 'expired', 'ai', ['sent' => false]);

        return 'handoff';
    }

    /** Reclama la revisión pendiente del chat (dentro de una transacción). */
    private function claim(Conversation $conversation): AgentTurn
    {
        $c = Conversation::query()->whereKey($conversation->id)->lockForUpdate()->first();
        $turn = $c?->ai_review_turn_id !== null
            ? AgentTurn::query()->where('workspace_id', $c->workspace_id)->whereKey($c->ai_review_turn_id)->lockForUpdate()->first()
            : null;
        if ($turn === null || $turn->approval_status !== 'pending') {
            throw new ReviewConflict;
        }

        return $turn;
    }

    private function reopen(AgentTurn $turn, ?string $rest = null): void
    {
        $turn->forceFill(['approval_status' => 'pending', 'approved_by' => null, 'approved_at' => null] + ($rest !== null ? ['suggestion' => $rest] : []))->save();
    }

    /** El chat vuelve al motivo de antes de la revisión (si nadie lo cambió mientras tanto) y deja de esperarla. */
    private function release(Conversation $conversation, AgentTurn $turn): void
    {
        $conversation->refresh();
        if ($conversation->ai_review_turn_id !== $turn->id) {
            return;
        }
        $prior = ((array) (((array) ($turn->validation ?? []))['review'] ?? []))['prior_hold'] ?? null;
        $conversation->forceFill([
            'ai_review_turn_id' => null,
            'ai_hold' => $conversation->ai_hold === 'review' ? (is_string($prior) && $prior !== '' ? $prior : null) : $conversation->ai_hold,
        ])->save();
    }

    /** @param  array<string, mixed>  $extra */
    private function resolved(Conversation $conversation, AgentTurn $turn, string $result, string $actor, array $extra = []): void
    {
        ConversationEvent::record($conversation->workspace_id, $conversation->id, 'review_resolved', $actor, ['turn' => $turn->publicId(), 'result' => $result] + $extra);
        event(new InboxUpdated($conversation->workspace_id, $conversation->publicId(), 'review', $conversation->assignee_id));
    }

    private function notifyExpired(Conversation $conversation, AgentTurn $turn, string $title): void
    {
        $workspace = Workspace::query()->find($conversation->workspace_id);
        $targets = $workspace !== null ? InboxAlerts::targets($workspace, $conversation->assignee_id, $conversation->team_id) : [];
        if ($workspace === null || $targets === []) {
            return;
        }
        DeliverTeamNotice::for($workspace, new TeamNotice(
            kind: 'agent.review_expired', group: 'conversations', title: $title, body: null, path: 'bandeja/'.$conversation->publicId(),
            dedupe: 'conversation:'.$conversation->id.':review-expired:'.$turn->id, subjectType: 'conversation', subjectId: $conversation->id,
            userIds: array_values($targets), contactId: $conversation->contact_id, quoteChat: $conversation->id,
        ));
    }

    private static function windowOpen(Conversation $conversation): bool
    {
        if (ChannelAccount::query()->find($conversation->channel_account_id)?->isUnofficial() === true) {
            return true;
        }

        return $conversation->window_expires_at !== null && $conversation->window_expires_at->isFuture();
    }
}
