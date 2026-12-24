<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Jobs;

use App\Domain\Inbox\Actions\UpdateConversation;
use App\Domain\Inbox\Jobs\RunConversationAgent;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\SalesAgent;
use App\Domain\Intelligence\Ai\Agent\Support\AgentAttention;
use App\Domain\Intelligence\Ai\Agent\Support\AgentNews;
use App\Domain\Intelligence\Ai\Exceptions\AiUnavailable;
use App\Domain\Intelligence\Ai\Support\AiDeadline;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\WebChatCheck;
use App\Domain\Messaging\WebChat\Verify\AfterCheck;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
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
 * La persona del chat de la web acaba de comprobar quién es (0.90.0, cola `ai:live`): el agente le contesta lo que había preguntado,
 * sin que lo repita. Con el mismo candado que las respuestas del chat, como `TellTeamAnswer`.
 *
 * Si mientras tanto escribió otra cosa, le contesta el turno de ese mensaje, que ya sabe quién es y qué había preguntado. Si a la IA no
 * le toca o no puede, le queda a una persona, avisada.
 */
final class AnswerAfterCheck implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = 150;

    public int $backoff = 10;

    /** El motivo con el que el chat queda para una persona. */
    public const REASON = 'identity_answer';

    private const AI_SECONDS = 130;

    /** Con otra respuesta de este chat en curso, en cuántos segundos vuelve a mirar. */
    private const BUSY_SECONDS = 3;

    /** Acaba de escribir algo más: en cuántos segundos mira si su turno ya le contestó. */
    private const TURN_SECONDS = 8;

    /** Una falla pasajera de la IA: cuánto espera antes de cada intento nuevo. Hay alguien esperando con el chat abierto. */
    private const RETRY_SECONDS = [10, 30];

    private const GIVE_UP_SECONDS = 240;

    /** Cuántas veces vuelve a mirar, por si el reloj no avanza. */
    private const LOOKS = 60;

    public function __construct(public string $workspaceIdValue, public string $checkId, public ?int $since = null, public int $looks = 0, public int $failures = 0)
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
        $check = WebChatCheck::query()->find($this->checkId);
        if ($check === null || ! $check->isValid()) {
            return;
        }
        $lock = Cache::lock('igr-agent:conversation:'.$check->conversation_id, 170);
        if (! $lock->get()) {
            $next = $this->again(self::BUSY_SECONDS);
            $next !== null ? dispatch($next) : self::leave($check, 'ai');

            return;
        }
        try {
            $next = AiDeadline::within(self::AI_SECONDS, fn () => $this->run($agent, $check));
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
                $check = WebChatCheck::query()->find($this->checkId);
                if ($check !== null) {
                    self::leave($check, 'ai');
                }
            });
        }
    }

    /**
     * Le contesta, o devuelve lo que sigue: volver a mirar en unos segundos.
     *
     * @return list<self|RunConversationAgent>
     */
    private function run(SalesAgent $agent, WebChatCheck $check): array
    {
        $c = Conversation::query()->find($check->conversation_id);
        if ($c === null || $c->status === 'closed' || $c->isBlocked() || self::answered($c, $check)) {
            return [];
        }
        $why = TellTeamAnswer::blocked($c);
        if ($why !== null) {
            return self::leave($check, $why);
        }
        if (AgentAttention::delay($c, AgentSettings::current($c->workspace_id), Workspace::query()->findOrFail($c->workspace_id)) === null) {
            return self::leave($check, 'taken');
        }
        if (ChannelAccount::query()->find($c->channel_account_id)?->isActive() === false) {
            return $this->later($check, 60, 'channel');
        }
        // Escribió algo más: su turno le contesta todo junto.
        $waiting = RunConversationAgent::waiting($c);
        if ($waiting !== null && ($check->message_id === null || strcmp($waiting->id, $check->message_id) > 0)) {
            $nudge = $this->looks % 6 === 1 ? [new RunConversationAgent($c->workspace_id, $c->id, $waiting->id)] : []; // por si el suyo se perdió

            return [...$nudge, ...$this->later($check, self::TURN_SECONDS)];
        }
        $turn = $agent->comeBack($c, AgentNews::verified($check));
        if ($turn->status === 'replied') {
            return [];
        }
        $c->refresh();
        if ($turn->status === 'superseded') {
            return $this->later($check, self::BUSY_SECONDS);
        }
        $error = (array) ($turn->validation ?? []);
        if ($turn->status === 'failed' && isset($error['error'])) {
            $e = new AiUnavailable((string) $error['error'], errorCode: isset($error['error_code']) ? (string) $error['error_code'] : null);
            $wait = self::RETRY_SECONDS[$this->failures] ?? null;

            return $e->passing() && $wait !== null ? $this->later($check, $wait, 'ai', 1) : self::leave($check, 'ai');
        }

        // Si el turno ya pasó el chat a una persona, con lo que escribió, no hay nada más que hacer.
        return $c->ai_hold === 'handoff' ? [] : self::leave($check, 'ai');
    }

    /** ¿Ya se le contestó después de comprobar quién es? La IA en otro turno, o una persona. */
    private static function answered(Conversation $c, WebChatCheck $check): bool
    {
        return AgentTurn::query()->where('conversation_id', $c->id)->where('created_at', '>=', $check->verified_at)->whereNotNull('reply_message_id')->exists()
            || ConversationEvent::query()->where('conversation_id', $c->id)->where('kind', 'message')->where('created_at', '>=', $check->verified_at)->pluck('actor')
                ->contains(fn (string $actor): bool => PrefixedId::isUlid($actor));
    }

    /** @return list<self> vuelve a mirar; si ya esperó demasiado, le queda a una persona */
    private function later(WebChatCheck $check, int $seconds, string $reason = 'ai', int $failed = 0): array
    {
        $next = $this->again($seconds, $failed);

        return $next !== null ? [$next] : self::leave($check, $reason);
    }

    private function again(int $seconds, int $failed = 0): ?self
    {
        if ($this->looks >= self::LOOKS || now()->getTimestamp() - (int) $this->since >= self::GIVE_UP_SECONDS) {
            return null;
        }

        return (new self($this->workspaceIdValue, $this->checkId, $this->since, $this->looks + 1, $this->failures + $failed))->delay($seconds);
    }

    /**
     * Le contesta una persona. Si la IA atendía y no pudo, el chat le pasa con lo que falta; si ya lo atendía alguien, se le avisa.
     *
     * @return array{} nada más que hacer
     */
    private static function leave(WebChatCheck $check, string $reason): array
    {
        $c = Conversation::query()->find($check->conversation_id);
        $workspace = Workspace::query()->find($check->workspace_id);
        if ($c === null || $workspace === null || $c->status === 'closed' || $c->isBlocked()) {
            return [];
        }
        if ($reason !== 'taken' && ! in_array($c->ai_hold, ['handoff', 'review', 'task'], true)) {
            $question = AgentNews::question($check);
            app(UpdateConversation::class)->handoff($c, self::REASON, 'ai', $question !== null
                ? __('Ya comprobó quién es. Falta contestarle: «:question»', ['question' => $question]) : __('Ya comprobó quién es y falta contestarle.'), keepAi: true);

            return [];
        }
        AfterCheck::tellTeam($workspace, $c, $check);

        return [];
    }
}
