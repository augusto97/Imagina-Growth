<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Says\Jobs;

use App\Domain\Inbox\Says\Burst;
use App\Domain\Inbox\Says\Listeners\ReadOnArrival;
use App\Domain\Inbox\Says\ReadSays;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;

/**
 * Lee lo que acaba de escribir una persona para «Si el cliente dice…» (0.93.0), en la cola `ai`: no le quita turno a la respuesta del agente.
 *
 * Espera lo mismo que el agente a que termine de escribir: si llegó otro mensaje hace menos de `igr-ai.agent.debounce_seconds`, lo lee todo
 * junto el trabajo de ese. Un candado por chat evita dos preguntas a la vez, y lo ya preguntado no se repite (`ReadSays`).
 */
final class ReadSaysJob implements ShouldBeEncrypted, ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Cuántas veces vuelve a mirar una nota de voz sin escuchar o un chat que otro trabajo está leyendo. */
    private const MAX_WAITS = 12;

    /** Cuántas veces vuelve a preguntarle a una IA que falló un momento. */
    private const MAX_FAILS = 2;

    private const RETRY_SECONDS = 10;

    public int $tries = 1;

    public int $timeout = 60;

    /**
     * @param  list<string>  $extra  frases que alguien necesita saber y no están en uso (la prueba de una automatización)
     */
    public function __construct(public string $workspaceIdValue, public string $conversationId, public string $messageId, public array $extra = [], public int $waited = 0, public int $fails = 0)
    {
        $this->onQueue('ai');
    }

    /** El mensaje que acaba de entrar: se lee cuando la persona termina de escribir. */
    public static function soon(string $workspaceId, string $conversationId, string $messageId): void
    {
        self::dispatch($workspaceId, $conversationId, $messageId)->delay(now()->addSeconds(self::settle()))->afterCommit();
    }

    public static function settle(): int
    {
        return max(0, (int) config('igr-ai.agent.debounce_seconds', 5));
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

    public function handle(ReadSays $read): void
    {
        $conversation = Conversation::query()->find($this->conversationId);
        $message = Message::query()->where('conversation_id', $this->conversationId)->find($this->messageId);
        if ($conversation === null || $message === null || ($this->extra === [] && $this->isStillWriting($message))) {
            return;
        }
        $lock = Cache::lock('igr-says:'.$this->conversationId, 90);
        if (! $lock->get()) {
            $this->again($this->waited + 1, $this->fails);

            return;
        }
        try {
            $state = $read->handle($conversation, $message, $this->extra, wait: $this->waited < self::MAX_WAITS, retry: $this->fails < self::MAX_FAILS);
        } finally {
            $lock->release();
        }
        if ($state === ReadSays::WAITING) {
            $this->again($this->waited + 1, $this->fails);
        } elseif ($state === ReadSays::FAILED) {
            $this->again($this->waited, $this->fails + 1);
        }
    }

    /** Llegó otro mensaje suyo hace un momento: el trabajo de ese los lee juntos. */
    private function isStillWriting(Message $message): bool
    {
        $newest = Burst::around($message)->newest();

        return $newest->id !== $message->id && $newest->created_at?->greaterThan(now()->subSeconds(self::settle())) === true && ReadOnArrival::reads($newest);
    }

    private function again(int $waited, int $fails): void
    {
        if ($waited <= self::MAX_WAITS) {
            self::dispatch($this->workspaceIdValue, $this->conversationId, $this->messageId, $this->extra, $waited, $fails)->delay(now()->addSeconds(self::RETRY_SECONDS));
        }
    }
}
