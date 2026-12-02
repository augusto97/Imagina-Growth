<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Jobs;

use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\SalesAgent;
use App\Domain\Intelligence\Ai\Agent\Support\AgentFollowUp;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;

/**
 * Un seguimiento del agente (0.10.0): vuelve a revisar que el chat lo siga necesitando (el cliente pudo responder
 * mientras esperaba en la cola) y le pide a la IA el mensaje (`SalesAgent::followUp`). Con el mismo candado que las
 * respuestas del chat, para no escribir dos veces a la vez.
 */
final class SendAgentFollowUp implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 150;

    public function __construct(public string $workspaceIdValue, public string $conversationId)
    {
        $this->onQueue('ai');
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
        try {
            Cache::lock('igr-agent:conversation:'.$this->conversationId, 170)->block(30, function () use ($agent): void {
                $conversation = Conversation::query()->find($this->conversationId);
                $workspace = Workspace::query()->find($this->workspaceIdValue);
                if ($conversation === null || $workspace === null) {
                    return;
                }
                $settings = AgentSettings::current($workspace->id);
                $rules = $settings->followUpRules();
                if (! $settings->enabled || ! $rules['enabled'] || $conversation->ai_mode !== 'auto' || $conversation->ai_hold !== null || $conversation->status !== 'open'
                    || ! AgentFollowUp::daytime($workspace, now())) {
                    return;
                }
                $attempt = AgentFollowUp::attempt($conversation, $rules['max']);
                if ($attempt !== null) {
                    $agent->followUp($conversation, $attempt, $rules['after_hours']);
                }
            });
        } catch (LockTimeoutException) {
            // El chat está respondiendo ahora: el seguimiento ya no hace falta.
        }
    }
}
