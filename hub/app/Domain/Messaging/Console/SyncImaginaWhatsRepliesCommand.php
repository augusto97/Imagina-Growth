<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Console;

use App\Domain\Inbox\Support\WaitingChats;
use App\Domain\Messaging\Jobs\SyncImaginaWhatsReplies;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use Illuminate\Console\Command;

/**
 * Cada 10 minutos (0.8.1): para cada número de Imagina Whats, los chats que esperan respuesta y tuvieron un mensaje del
 * cliente en los últimos días se revisan contra Imagina Whats, por si alguien del equipo ya respondió desde la app de
 * WhatsApp (SyncImaginaWhatsReplies). Pocos por número en cada vuelta, para no pasar el límite de la API.
 */
final class SyncImaginaWhatsRepliesCommand extends Command
{
    protected $signature = 'igr:imagina-whats:sync-replies {--per-account=25}';

    protected $description = 'Trae a la bandeja lo que el equipo respondió desde la app de WhatsApp (Imagina Whats)';

    public function handle(): int
    {
        $limit = max(1, (int) $this->option('per-account'));
        $dispatched = 0;
        foreach (ChannelAccount::withoutWorkspaceScope()->where('provider', ChannelAccount::IMAGINA_WHATS)->where('status', '!=', 'disconnected')->get() as $account) {
            $ids = Conversation::withoutWorkspaceScope()->where('workspace_id', $account->workspace_id)->where('channel_account_id', $account->id)
                ->where('status', '!=', 'closed')
                // También el que la IA pasó a una persona y despidió (0.88.0): ya no le debe un mensaje, pero lo siguen esperando.
                ->where(fn ($q) => $q->whereNotNull('awaiting_since')->orWhereIn('ai_hold', WaitingChats::HOLDS))
                ->where('last_inbound_at', '>=', now()->subDays(SyncImaginaWhatsReplies::DAYS))
                ->orderByDesc('last_inbound_at')->limit($limit)->pluck('id');
            foreach ($ids as $id) {
                SyncImaginaWhatsReplies::dispatch($account->workspace_id, (string) $id);
                $dispatched++;
            }
        }
        $this->line("Chats revisados: {$dispatched}");

        return self::SUCCESS;
    }
}
