<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Jobs;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Inbox\Actions\UpdateConversation;
use App\Domain\Inbox\Jobs\RunConversationAgent;
use App\Domain\Inbox\Support\PersonalTalk;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Models\TeamQuestion;
use App\Domain\Intelligence\Ai\Agent\SalesAgent;
use App\Domain\Intelligence\Ai\Agent\Support\AgentAttention;
use App\Domain\Intelligence\Ai\Agent\Support\AgentNews;
use App\Domain\Intelligence\Ai\Agent\Support\TeamQuestions;
use App\Domain\Intelligence\Ai\Exceptions\AiUnavailable;
use App\Domain\Intelligence\Ai\Support\AiAvailability;
use App\Domain\Intelligence\Ai\Support\AiDeadline;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\OtherAssistant\OtherAssistant;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * El agente vuelve al chat con lo que contestó el equipo (0.87.0, cola `ai:live`, docs/diseno/agente-pregunta-equipo.md §2).
 *
 * Con el mismo candado que las respuestas del chat, para que el cliente no reciba dos veces lo mismo. Si acaba de escribir, le
 * contesta el turno de su mensaje, que ya lleva la respuesta; este trabajo solo mira que haya quedado dicha. Dice juntas todas las
 * que estén listas.
 *
 * Si no la puede dar (una persona tomó el chat, pasaron las 24 horas, la IA no responde o el canal falla), queda lista para una
 * persona (`leave`): el cliente nunca se queda con «te confirmo» y sin respuesta.
 *
 * Va por el id de la pregunta: al unir dos contactos, la pregunta cambia de chat.
 */
final class TellTeamAnswer implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = 150;

    public int $backoff = 10;

    /** El motivo con el que el chat queda para una persona. */
    public const REASON = 'answer_not_sent';

    private const AI_SECONDS = 130;

    /** Con otra respuesta de este chat en curso, en cuántos segundos vuelve a mirar. */
    private const BUSY_SECONDS = 3;

    /** El cliente acaba de escribir: en cuántos segundos mira si su turno ya la dio. */
    private const TURN_SECONDS = 8;

    /** Una falla pasajera de la IA: cuánto espera antes de cada intento nuevo. */
    private const RETRY_SECONDS = [20, 60];

    /** Pasado esto sin poder darla, le queda a una persona. */
    public const GIVE_UP_SECONDS = 600;

    /** Cuántas veces vuelve a mirar, por si el reloj no avanza. */
    private const LOOKS = 200;

    public function __construct(public string $workspaceIdValue, public string $questionId, public ?int $since = null, public int $looks = 0, public int $failures = 0)
    {
        $this->since ??= now()->getTimestamp();
        $this->onQueue('ai:live');
    }

    public function workspaceId(): string
    {
        return $this->workspaceIdValue;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new SetWorkspaceContext];
    }

    public function handle(SalesAgent $agent): void
    {
        $question = TeamQuestion::query()->find($this->questionId);
        if ($question === null) {
            return;
        }
        $lock = Cache::lock('igr-agent:conversation:'.$question->conversation_id, 170);
        if (! $lock->get()) {
            $next = $this->again(self::BUSY_SECONDS);
            $next !== null ? dispatch($next) : self::leaveIn($question->conversation_id, 'ai');

            return;
        }
        try {
            $next = AiDeadline::within(self::AI_SECONDS, fn () => $this->run($agent, $question->conversation_id));
        } finally {
            $lock->release();
        }
        // Ya sin el candado: con la cola en el mismo proceso se esperarían a sí mismos.
        foreach ($next as $job) {
            dispatch($job);
        }
    }

    /** Se acabaron los intentos. Corre sin el middleware del trabajo. */
    public function failed(?Throwable $e = null): void
    {
        $workspace = Workspace::query()->find($this->workspaceIdValue);
        if ($workspace !== null) {
            app(CurrentWorkspace::class)->run($workspace, function (): void {
                $question = TeamQuestion::query()->find($this->questionId);
                if ($question !== null) {
                    TeamQuestions::settle($question->conversation_id);
                    self::leaveIn($question->conversation_id, 'ai');
                }
            });
        }
    }

    /**
     * Dice lo que falta, o devuelve lo que sigue: volver a mirar en unos segundos.
     *
     * @return list<self|RunConversationAgent>
     */
    private function run(SalesAgent $agent, string $conversationId): array
    {
        // Las que lleguen mientras escribe también se dicen, cada vez en otro mensaje.
        for ($i = 0; $i <= TeamQuestions::MAX_PENDING; $i++) {
            TeamQuestions::settle($conversationId);
            $questions = TeamQuestions::unsaid($conversationId);
            $c = Conversation::query()->find($conversationId);
            if ($questions === [] || $c === null) {
                return [];
            }
            if ($c->status === 'closed' || $c->isBlocked()) {
                TeamQuestions::chatClosed($c);

                return [];
            }
            $why = self::blocked($c);
            if ($why !== null) {
                return self::leave($c, $why);
            }
            if (ChannelAccount::query()->find($c->channel_account_id)?->isActive() === false) {
                return $this->later($c, 60, 'channel'); // Meta lo está reconectando
            }
            // El cliente acaba de escribir: su turno le contesta todo junto. Si no le toca a la IA, a los dos los contesta una persona.
            $waiting = $c->ai_hold === 'review' ? null : RunConversationAgent::waiting($c);
            if ($waiting !== null) {
                if (AgentAttention::delay($c, AgentSettings::current($c->workspace_id), Workspace::query()->findOrFail($c->workspace_id)) === null) {
                    return self::leave($c, 'taken');
                }
                $nudge = $this->looks % 6 === 1 ? [new RunConversationAgent($c->workspace_id, $c->id, $waiting->id)] : []; // por si el suyo se perdió

                return [...$nudge, ...$this->later($c, self::TURN_SECONDS)];
            }
            $already = collect($questions)->every(fn (TeamQuestion $q) => TeamQuestions::touched($q, TeamQuestions::saidByUs($c->id, $q->answered_at)));
            $turn = $agent->comeBack($c, AgentNews::teamAnswers($questions, $already));
            if ($turn->status === 'skipped') {
                TeamQuestions::already($questions);
            } elseif ($turn->status !== 'replied') {
                return $this->notSaid($c->refresh(), $turn);
            }
        }

        return array_values(array_filter([$this->again(self::BUSY_SECONDS)]));
    }

    /**
     * No salió: se vuelve a mirar si algo cambió mientras escribía, se intenta otra vez si la falla pasa sola, o queda para una persona.
     *
     * @return list<self>
     */
    private function notSaid(Conversation $c, AgentTurn $turn): array
    {
        // El cliente escribió mientras tanto: el turno de su mensaje la lleva.
        if ($turn->status === 'superseded' || ($c->ai_hold !== 'review' && RunConversationAgent::waiting($c) !== null)) {
            return $this->later($c, self::BUSY_SECONDS);
        }
        $error = (array) ($turn->validation ?? []);
        if ($turn->status === 'failed' && isset($error['error'])) {
            $e = new AiUnavailable((string) $error['error'], errorCode: isset($error['error_code']) ? (string) $error['error_code'] : null);
            $wait = self::RETRY_SECONDS[$this->failures] ?? null;

            return $e->passing() && $wait !== null ? $this->later($c, $wait, failed: 1) : self::leave($c, 'ai');
        }

        return self::leave($c, match (true) {
            $turn->status === 'blocked' => 'window',
            $turn->handoff_reason === 'send_denied' => 'channel',
            default => 'ai',
        });
    }

    /** @return list<self> vuelve a mirar; si ya esperó demasiado, queda para una persona */
    private function later(Conversation $c, int $seconds, string $reason = 'ai', int $failed = 0): array
    {
        $next = $this->again($seconds, $failed);

        return $next !== null ? [$next] : self::leave($c, $reason);
    }

    private function again(int $seconds, int $failed = 0): ?self
    {
        if ($this->looks >= self::LOOKS || now()->getTimestamp() - (int) $this->since >= self::GIVE_UP_SECONDS) {
            return null;
        }

        return (new self($this->workspaceIdValue, $this->questionId, $this->since, $this->looks + 1, $this->failures + $failed))->delay($seconds);
    }

    /** Por qué la IA no puede volver a este chat, o null si puede (`TeamQuestion::outcome_reason`). */
    public static function blocked(Conversation $c): ?string
    {
        $account = ChannelAccount::query()->find($c->channel_account_id);

        return match (true) {
            $c->ai_mode !== 'auto' || ! AgentSettings::current($c->workspace_id)->enabled || PersonalTalk::inChat($c) || OtherAssistant::holds($c)
                || ! ContactRelationship::contactAiReplies(Contact::query()->find($c->contact_id)) => 'taken',
            $account !== null && ! $account->isActive() && ! $account->acceptsSends() => 'channel',
            ! SalesAgent::windowOpen($c) => 'window',
            app(AiAvailability::class)->blocked($c->workspace_id) => 'ai',
            default => null,
        };
    }

    /**
     * La IA no la puede dar: queda lista para una persona, primero quien contestó. Si la IA seguía atendiendo, el chat pasa a una
     * persona con el motivo y ella sigue con lo que el cliente escriba (y si es ella quien le contesta, se la da).
     *
     * @return array{} nada más que hacer
     */
    public static function leave(Conversation $c, string $reason): array
    {
        $questions = TeamQuestions::unsaid($c->id);
        if (TeamQuestions::leaveToTeam($c, $reason) > 0 && $reason !== 'taken' && ! in_array($c->ai_hold, ['review', 'task'], true)) {
            $people = array_values(array_unique(array_filter(array_map(fn (TeamQuestion $q) => $q->answered_by, $questions))));
            $summary = __('Falta decirle: :answers', ['answers' => implode(' · ', array_map(fn (TeamQuestion $q) => $q->subject().($q->isApproval() ? ' → ' : ' ').$q->answer, $questions))]);
            app(UpdateConversation::class)->handoff($c, self::REASON, 'ai', $summary, $people, keepAi: true);
        }

        return [];
    }

    private static function leaveIn(string $conversationId, string $reason): void
    {
        $c = Conversation::query()->find($conversationId);
        if ($c !== null) {
            self::leave($c, $reason);
        }
    }
}
