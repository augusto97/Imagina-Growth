<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Support;

use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * **El** chat de una persona con una cuenta: el que hay o uno nuevo (0.75.0). Hay uno solo por cuenta y persona (única en la
 * base); si dos mensajes lo crean a la vez, el segundo usa el que dejó el primero en vez de fallar y perder su mensaje.
 */
final class OpenChat
{
    public static function for(ChannelAccount $account, string $contactId, string $status = 'open'): Conversation
    {
        $key = ['channel_account_id' => $account->id, 'contact_id' => $contactId];
        $chat = Conversation::query()->where($key)->first();
        if ($chat !== null) {
            return $chat;
        }
        try {
            return DB::transaction(fn (): Conversation => Conversation::query()->create($key + ['workspace_id' => $account->workspace_id, 'status' => $status]));
        } catch (UniqueConstraintViolationException) {
            // Con candado, para ver el que ya se guardó aunque esta transacción haya empezado antes.
            return Conversation::query()->where($key)->lockForUpdate()->firstOrFail();
        }
    }
}
