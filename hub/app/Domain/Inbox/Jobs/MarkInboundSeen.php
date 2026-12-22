<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Jobs;

use App\Domain\Inbox\Support\ReadReceipts;
use App\Domain\Messaging\Channels\DriverRegistry;
use App\Domain\Messaging\Channels\ShowsSeen;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Alguien del equipo abrió el chat (0.80.0): el cliente ve que leyeron su mensaje. Con el número también en la app WhatsApp
 * Business, ahí deja de estar sin leer. Es un gesto: un solo intento, y si Meta no lo acepta no se le dice a nadie.
 */
final class MarkInboundSeen implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 20;

    public function __construct(public string $workspaceIdValue, public string $conversationId)
    {
        $this->onQueue('default');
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

    public function handle(DriverRegistry $drivers): void
    {
        $workspace = Workspace::query()->find($this->workspaceIdValue);
        $chat = Conversation::query()->find($this->conversationId);
        $account = $chat !== null ? ChannelAccount::query()->find($chat->channel_account_id) : null;
        if ($workspace === null || $chat === null || $account === null || ! ReadReceipts::on($workspace) || $chat->isBlocked() || ! $account->isActive()) {
            return;
        }
        $driver = $drivers->for((string) $account->provider);
        $last = $driver instanceof ShowsSeen
            ? Message::query()->where('conversation_id', $chat->id)->where('channel_account_id', $account->id)->where('direction', 'in')
                ->where('created_at', '>=', now()->subDays(ReadReceipts::MAX_DAYS))->orderByDesc('created_at')->orderByDesc('id')->first()
            : null;
        // En `standby` el chat lo tiene otra app de Meta: no se puede hacer nada en él.
        if (! $driver instanceof ShowsSeen || $last === null || (string) $last->provider_message_id === '' || (((array) $last->payload)['standby'] ?? false) === true) {
            return;
        }
        try {
            $driver->seen($account, $last);
        } catch (Throwable $e) {
            Log::info('igr.inbox.seen_failed', ['account' => $account->id, 'error' => class_basename($e)]);
        }
    }
}
