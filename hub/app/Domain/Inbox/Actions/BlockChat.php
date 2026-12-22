<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Actions;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Messaging\Channels\BlocksPeople;
use App\Domain\Messaging\Channels\DriverRegistry;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Support\ChatBlock;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * «Bloquear» y «Desbloquear» del chat (0.80.0, `ChatBlock`). Primero queda en silencio aquí, que no depende de nadie, y después
 * se intenta en el canal: si no se puede, el chat igual deja de molestar y la bandeja dice por qué.
 */
final class BlockChat
{
    public function __construct(
        private readonly DriverRegistry $drivers,
        private readonly UpdateConversation $update,
        private readonly RecordAuditLog $audit,
    ) {}

    public function block(Conversation $chat, string $actor): Conversation
    {
        if ($chat->isBlocked()) {
            return $chat;
        }
        $chat->forceFill(['blocked_at' => now(), 'blocked_by' => $actor, 'blocked_scope' => ChatBlock::FAILED, 'unread_count' => 0, 'awaiting_since' => null])->save();
        $this->update->status($chat, 'closed', $actor, ['reason' => 'blocked']);
        $this->atProvider($chat);
        ConversationEvent::record($chat->workspace_id, $chat->id, 'blocked', $actor, ['scope' => (string) $chat->blocked_scope]);
        $this->audit->handle('inbox.contact_blocked', $chat, ['scope' => $chat->blocked_scope], $chat->workspace_id, null, $actor);
        event(new InboxUpdated($chat->workspace_id, $chat->publicId(), 'blocked', $chat->assignee_id));

        return $chat;
    }

    /** El bloqueo en el canal, o hasta dónde llegó. También cuando vuelve a escribir alguien que solo se pudo silenciar aquí. */
    public function atProvider(Conversation $chat): void
    {
        $account = ChannelAccount::query()->find($chat->channel_account_id);
        $contact = Contact::query()->find($chat->contact_id);
        $driver = $account !== null ? $this->drivers->for((string) $account->provider) : null;
        $scope = ChatBlock::HERE;
        if ($driver instanceof BlocksPeople) {
            $scope = ChatBlock::FAILED;
            try {
                $scope = $contact !== null && $account->isActive() ? $driver->block($account, $contact) : ChatBlock::FAILED;
            } catch (Throwable $e) {
                Log::warning('igr.inbox.block_failed', ['account' => $account->id, 'error' => class_basename($e)]);
            }
        }
        $chat->forceFill(['blocked_scope' => $scope])->save();
    }

    /** @throws InvalidArgumentException si sigue bloqueada en el canal: decir que ya puede escribir no sería cierto */
    public function unblock(Conversation $chat, string $actor): Conversation
    {
        if (! $chat->isBlocked()) {
            return $chat;
        }
        if ($chat->blocked_scope === ChatBlock::PROVIDER) {
            $this->releaseAtProvider($chat);
        } elseif ($chat->blocked_scope === ChatBlock::FAILED) {
            // Un bloqueo que se quedó sin respuesta pudo haber entrado: se intenta quitar allá, sin frenar lo de aquí.
            rescue(fn () => $this->releaseAtProvider($chat), report: false);
        }
        $chat->forceFill(['blocked_at' => null, 'blocked_by' => null, 'blocked_scope' => null])->save();
        ConversationEvent::record($chat->workspace_id, $chat->id, 'unblocked', $actor);
        $this->audit->handle('inbox.contact_unblocked', $chat, [], $chat->workspace_id, null, $actor);
        event(new InboxUpdated($chat->workspace_id, $chat->publicId(), 'unblocked', $chat->assignee_id));

        return $chat;
    }

    private function releaseAtProvider(Conversation $chat): void
    {
        $account = ChannelAccount::query()->find($chat->channel_account_id);
        $contact = Contact::query()->find($chat->contact_id);
        $driver = $account !== null ? $this->drivers->for((string) $account->provider) : null;
        if (! $driver instanceof BlocksPeople || $contact === null) {
            return; // ya no hay cuenta o persona: no queda nada que desbloquear allá
        }
        if (! $account->isActive()) {
            throw new InvalidArgumentException(__('Esta cuenta está en pausa o desconectada, y desde aquí no se puede desbloquear a nadie en ella. Revísala en Conexiones y vuelve a intentarlo.'));
        }
        try {
            $done = $driver->unblock($account, $contact);
        } catch (Throwable $e) {
            Log::warning('igr.inbox.unblock_failed', ['account' => $account->id, 'error' => class_basename($e)]);
            $done = false;
        }
        if (! $done) {
            throw new InvalidArgumentException(__('Meta no dejó desbloquear a esta persona ahora. Intenta otra vez en unos minutos.'));
        }
    }
}
