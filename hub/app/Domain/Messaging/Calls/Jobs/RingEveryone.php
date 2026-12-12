<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Calls\Jobs;

use App\Domain\Messaging\Calls\Models\Call;
use App\Domain\Messaging\Calls\Support\CallRinging;
use App\Domain\Messaging\Models\Conversation;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Quien tenía el chat no contestó en `ring_assignee_seconds` (15 s, 0.35.0): la llamada suena también a todos los
 * disponibles con «Contestar llamadas» que ven el chat. Nada si ya la contestaron o terminó.
 */
final class RingEveryone implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public function __construct(public string $workspaceIdValue, public string $callId)
    {
        $this->onQueue('messages:live');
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

    public function handle(CallRinging $ringing): void
    {
        $call = Call::query()->find($this->callId);
        if ($call === null || ! $call->isRinging() || $call->conversation_id === null) {
            return;
        }
        $conversation = Conversation::query()->find($call->conversation_id);
        if ($conversation === null) {
            return;
        }
        $new = array_values(array_diff($ringing->eligible($conversation), $ringing->rung($call)));
        if ($new !== []) {
            $ringing->ring($call, $new);
        }
    }
}
