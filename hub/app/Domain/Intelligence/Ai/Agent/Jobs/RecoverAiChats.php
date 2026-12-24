<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Jobs;

use App\Domain\Inbox\Jobs\RunConversationAgent;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\SalesAgent;
use App\Domain\Intelligence\Ai\Agent\Support\AgentAttention;
use App\Domain\Intelligence\Ai\Support\AiAvailability;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\OtherAssistant\OtherAssistant;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\RedisKey;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;

/**
 * Los chats que se quedaron sin respuesta porque la IA no estaba (0.77.0): mientras los haya, mira cada pocos minutos si
 * volvió. Con la IA todavía en duda prueba con **un** chat; cuando uno ya salió bien, le pide que responda los demás,
 * de a poco. Nunca los que alguien del equipo tomó o respondió, ni un mensaje de hace más de
 * `igr-ai.agent.max_wait_minutes` (lo más que la IA deja esperar a un cliente): contestar tarde es peor que dejarlo para
 * una persona, que ya fue avisada.
 */
final class RecoverAiChats implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Minutos hasta la siguiente vuelta; la última se repite. */
    private const WAITS = [1, 1, 2, 3, 5];

    private const MAX_CHATS = 100;

    /** Segundos entre un chat y otro: la cola de la IA es la misma que atiende a los demás negocios. */
    private const SPACING = 3;

    /** Es un solo trabajo que se vuelve a poner en la cola mientras queden chats (como mucho, `max_wait_minutes`). */
    public int $tries = 0;

    public int $maxExceptions = 3;

    public int $timeout = 60;

    public function __construct(public string $workspaceIdValue)
    {
        $this->onQueue('default');
    }

    /** Empieza a mirar (una sola ronda por negocio a la vez). */
    public static function schedule(string $workspaceId): void
    {
        // Con la cola `sync` no existe el «en un minuto»: probaría dentro de la misma respuesta que acaba de fallar.
        if (config('queue.default') !== 'sync' && Cache::add(self::key($workspaceId), 1, now()->addMinutes(15))) {
            self::dispatch($workspaceId)->delay(now()->addMinutes(self::WAITS[0]));
        }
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

    public function handle(AiAvailability $availability): void
    {
        $workspace = Workspace::query()->find($this->workspaceIdValue);
        $chats = $workspace !== null ? self::waiting($workspace->id) : [];
        if ($workspace === null || $chats === []) {
            Cache::forget(self::key($this->workspaceIdValue));

            return;
        }
        $round = max(0, $this->attempts() - 1);
        // Sin cupo o apagada no hay qué probar.
        if (! $availability->blocked($workspace->id)) {
            $settings = AgentSettings::current($workspace->id);
            // Cada vuelta prueba con otro chat: uno que siempre falla no puede tapar a los demás.
            $chats = self::answering($workspace->id) ? $chats : [$chats[$round % count($chats)]];
            foreach ($chats as $i => [$conversation, $message]) {
                $delay = AgentAttention::delay($conversation, $settings, $workspace);
                if ($delay !== null) {
                    RunConversationAgent::dispatch($workspace->id, $conversation->id, $message->id)->delay($delay + $i * self::SPACING);
                }
            }
        }
        $minutes = self::WAITS[min($round + 1, count(self::WAITS) - 1)];
        Cache::put(self::key($workspace->id), 1, now()->addMinutes($minutes + 15));
        $this->release($minutes * 60);
    }

    /** @return list<array{0: Conversation, 1: Message}> los que siguen sin respuesta, del que más lleva esperando al más nuevo */
    private static function waiting(string $workspaceId): array
    {
        $since = now()->subMinutes((int) config('igr-ai.agent.max_wait_minutes', 120));
        $ids = AgentTurn::query()->where('workspace_id', $workspaceId)->where('created_at', '>=', $since)->where('handoff_reason', SalesAgent::UNAVAILABLE)
            ->where('is_test', false)->whereNotNull('conversation_id')->distinct()->pluck('conversation_id')->all();
        $chats = [];
        $conversations = $ids === [] ? [] : OtherAssistant::free(Conversation::query()->where('workspace_id', $workspaceId)->whereIn('id', $ids)->where('status', 'open')->where('ai_mode', 'auto'))
            ->orderBy('awaiting_since')->limit(self::MAX_CHATS)->get();
        foreach ($conversations as $conversation) {
            $last = Message::query()->where('conversation_id', $conversation->id)->where('direction', 'in')->orderByDesc('id')->first();
            if ($last?->created_at !== null && $last->created_at->greaterThanOrEqualTo($since) && ! RunConversationAgent::answered($conversation, $last)) {
                $chats[] = [$conversation, $last];
            }
        }

        return $chats;
    }

    /** ¿Lo último que le pidieron a la IA en este negocio salió bien? */
    private static function answering(string $workspaceId): bool
    {
        $last = AgentTurn::query()->where('workspace_id', $workspaceId)->where('created_at', '>=', now()->subMinutes(30))->where('is_test', false)->whereNotNull('latency_ms')
            ->where(fn ($q) => $q->where('handoff_reason', SalesAgent::UNAVAILABLE)->orWhereNotNull('model'))->orderByDesc('id')->first();

        return $last !== null && $last->handoff_reason !== SalesAgent::UNAVAILABLE;
    }

    private static function key(string $workspaceId): string
    {
        return RedisKey::for($workspaceId, 'ai:recover');
    }
}
