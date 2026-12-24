<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Watches;

use App\Domain\Inbox\Support\QuietChats;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Database\Query\Builder;
use stdClass;

/**
 * Un chat que alguien dejó en espera y ahí sigue (0.93.0). Cuenta desde que lo dejaron así (`conversations.pending_since`). El pospuesto con
 * hora (0.88.0) no: vuelve solo. Tampoco el que tiene un recordatorio o un mensaje programado (`QuietChats`).
 */
final class ChatPending extends ChatMoment
{
    public const KEY = 'chat_pending';

    public function key(): string
    {
        return self::KEY;
    }

    public function span(): array
    {
        return ['units' => ['hours', 'days'], 'min' => 3600, 'max' => 60 * 86400, 'value' => 1, 'unit' => 'days'];
    }

    public function businessHours(): bool
    {
        return true;
    }

    public function waiting(Workspace $workspace, array $settings, ?array $only = null): Builder
    {
        $query = self::chats($workspace)->where('conversations.status', 'pending')->whereNotNull('conversations.pending_since');
        QuietChats::nothingPlanned($query, $workspace->id);

        return self::chosen($query, $settings, $only)->select(['conversations.id as thing_id', 'conversations.contact_id', 'conversations.pending_since as since'])
            ->selectRaw('NULL AS born, NULL AS site_id');
    }

    public function alongside(Workspace $workspace): array
    {
        return [];
    }

    public function words(string $time): string
    {
        return __('un chat lleve :time en espera', ['time' => $time]);
    }

    public function why(string $time): string
    {
        return __('Llevaba :time en espera', ['time' => $time]);
    }

    protected function moved(stdClass $chat, string $since): ?array
    {
        return match (true) {
            $chat->last_inbound_at !== null && $chat->last_inbound_at > $since => ['wrote', (string) $chat->last_inbound_at],
            $chat->status === 'open' => ['reopened', null],
            default => null,
        };
    }
}
