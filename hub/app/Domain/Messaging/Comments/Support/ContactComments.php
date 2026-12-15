<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Comments\Support;

use App\Domain\Messaging\Comments\Models\SocialComment;
use Illuminate\Database\Eloquent\Builder;

/**
 * Los comentarios de una persona (0.53.0) para exportar y borrar sus datos (cumplimiento.md §9): los ligados a ella
 * (`contact_id`, desde que se le escribió por privado) y todos los demás que dejó la misma persona en esas mismas cuentas
 * (`channel_account_id` + `author_id`), aunque no se le haya escrito. Siempre con el `workspace_id`.
 */
final class ContactComments
{
    /**
     * @param  list<string>  $contactIds
     * @return Builder<SocialComment>
     */
    public static function query(string $workspaceId, array $contactIds): Builder
    {
        $pairs = SocialComment::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->whereIn('contact_id', $contactIds)
            ->distinct()->get(['channel_account_id', 'author_id']);

        return SocialComment::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->where(function (Builder $q) use ($contactIds, $pairs): void {
            $q->whereIn('contact_id', $contactIds === [] ? [''] : $contactIds);
            foreach ($pairs as $pair) {
                $q->orWhere(fn (Builder $p) => $p->where('channel_account_id', $pair->channel_account_id)->where('author_id', $pair->author_id));
            }
        });
    }

    /**
     * Para la exportación: lo que la persona escribió y lo que se le contestó.
     *
     * @param  list<string>  $contactIds
     * @return list<array<string, mixed>>
     */
    public static function export(string $workspaceId, array $contactIds): array
    {
        return array_values(self::query($workspaceId, $contactIds)->orderBy('commented_at')->get()->map(fn (SocialComment $c): array => [
            'network' => $c->network, 'comment' => $c->body, 'commented_at' => $c->commented_at->toIso8601String(),
            'public_reply' => $c->reply_body, 'replied_at' => $c->replied_at?->toIso8601String(),
            'private_message_at' => $c->private_replied_at?->toIso8601String(), 'status' => $c->status,
        ])->all());
    }
}
