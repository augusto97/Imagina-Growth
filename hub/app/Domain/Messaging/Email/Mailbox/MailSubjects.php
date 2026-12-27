<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Email\Mailbox;

use App\Domain\Inbox\Search\SearchTerm;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use Illuminate\Support\Facades\Crypt;

/**
 * Buscar un chat de correo por su asunto (0.96.0). El asunto va cifrado, así que la base no puede buscar en él: se leen los de los últimos
 * `CHATS` correos y se comparan aquí, sin guardar ni registrar lo que se busca (como `Inbox\Search\ChatSearch`).
 */
final class MailSubjects
{
    /** Cada asunto se descifra en unas centésimas de milisegundo: tres mil caben en una búsqueda sin que se note. */
    public const CHATS = 3000;

    /** @return list<string> */
    public static function matching(string $workspaceId, string $typed): array
    {
        $term = SearchTerm::of($typed);
        $boxes = $term !== null ? ChannelAccount::query()->where('workspace_id', $workspaceId)->where('provider', ChannelAccount::MAILBOX)->pluck('id')->all() : [];
        if ($term === null || $boxes === []) {
            return [];
        }
        $rows = Conversation::query()->whereIn('channel_account_id', $boxes)->whereNotNull('subject')->orderByDesc('last_message_at')->limit(self::CHATS)->toBase()->get(['id', 'subject']);

        return array_values($rows->filter(fn (object $row): bool => $term->in((string) rescue(fn () => Crypt::decryptString((string) $row->subject), '', false)))->map(fn (object $row): string => (string) $row->id)->all());
    }
}
