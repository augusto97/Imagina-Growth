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
 *
 * En el correo hay uno por hilo (0.96.0): `$thread` dice cuál y `$subject`, con qué asunto empieza. A qué hilo le toca un correo lo decide
 * `Email\Mailbox\MailThread`.
 */
final class OpenChat
{
    public static function for(ChannelAccount $account, string $contactId, string $status = 'open', string $thread = '', ?string $subject = null): Conversation
    {
        $key = ['channel_account_id' => $account->id, 'contact_id' => $contactId, 'thread_key' => $thread];
        $chat = Conversation::query()->where($key)->first();
        if ($chat !== null) {
            return $chat;
        }
        try {
            return DB::transaction(fn (): Conversation => Conversation::query()->create($key + ['workspace_id' => $account->workspace_id, 'status' => $status]
                + ($subject !== null ? ['subject' => $subject] : [])));
        } catch (UniqueConstraintViolationException) {
            // Con candado, para ver el que ya se guardó aunque esta transacción haya empezado antes.
            return Conversation::query()->where($key)->lockForUpdate()->firstOrFail();
        }
    }
}
