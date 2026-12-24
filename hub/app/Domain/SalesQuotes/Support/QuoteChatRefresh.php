<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Support;

use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\SalesQuotes\Models\SalesQuote;

/** La franja del chat se mueve sola cuando pasa algo con la cotización (0.92.0): la abrió, la aceptó o alguien del equipo la cambió. */
final class QuoteChatRefresh
{
    public static function now(SalesQuote $quote): void
    {
        $chat = $quote->conversation_id !== null ? Conversation::query()->find($quote->conversation_id) : null;
        if ($chat !== null) {
            event(new InboxUpdated($quote->workspace_id, $chat->publicId(), 'quote', $chat->assignee_id));
        }
    }
}
