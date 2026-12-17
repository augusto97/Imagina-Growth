<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Comments\Support;

use App\Domain\Messaging\Comments\Jobs\FetchCommentPost;
use App\Domain\Messaging\Comments\Models\SocialComment;
use App\Domain\Messaging\Models\ChannelAccount;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;

/**
 * **El** registro de los comentarios de «Comentarios» (0.53.0) a partir del webhook de Meta (`MetaCommentWebhook`) y de la
 * consulta de la página de LinkedIn (`PollLinkedInComments`, 0.66.0), por
 * cuenta y comentario (`social_comments`, único por `channel_account_id` y `external_id`): repetir un webhook no duplica.
 * El nombre de quien comenta y el texto van cifrados. La primera vez que aparece una publicación se encola
 * `FetchCommentPost` (una vez al día por publicación) para mostrar su foto y su texto junto al comentario.
 */
final class CommentStore
{
    /** Los verbos de Meta que se atienden (Instagram solo manda comentarios nuevos). */
    public const VERBS = ['add', 'edited', 'remove', 'hide', 'unhide'];

    /**
     * @param  array{verb: string, id: string, post: string, parent: string|null, from: string, name: string|null, text: string|null, at: string|null}  $comment
     */
    public function apply(ChannelAccount $account, array $comment): ?SocialComment
    {
        $existing = SocialComment::withoutWorkspaceScope()->where('channel_account_id', $account->id)->where('external_id', $comment['id'])->first();
        if ($existing !== null) {
            $changes = match ($comment['verb']) {
                'edited' => ['body' => $comment['text']],
                'remove' => ['status' => SocialComment::REMOVED],
                'hide' => ['hidden' => true],
                'unhide' => ['hidden' => false],
                default => [],
            };
            if ($changes !== []) {
                $existing->forceFill($changes)->save();
            }

            return $existing;
        }
        if (! in_array($comment['verb'], ['add', 'edited'], true)) {
            return null;
        }
        try {
            $created = SocialComment::withoutWorkspaceScope()->create([
                'workspace_id' => $account->workspace_id, 'channel_account_id' => $account->id, 'network' => CommentApi::network($account),
                'external_id' => $comment['id'], 'post_id' => $comment['post'] !== '' ? $comment['post'] : null,
                'parent_external_id' => $comment['parent'], 'author_id' => $comment['from'], 'author_name' => $comment['name'],
                'body' => $comment['text'], 'status' => SocialComment::OPEN, 'hidden' => false,
                'commented_at' => $comment['at'] !== null ? CarbonImmutable::parse($comment['at']) : now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            return SocialComment::withoutWorkspaceScope()->where('channel_account_id', $account->id)->where('external_id', $comment['id'])->first();
        }
        $this->fetchPost($account, $created);

        return $created;
    }

    /**
     * La página o la cuenta contestó un comentario (desde Facebook, Instagram o desde aquí): queda contestado. Si ya tenía
     * una respuesta guardada (la de «Comentarios»), no se pisa.
     */
    public function ownerReplied(ChannelAccount $account, string $parentId, string $replyId, ?string $text): void
    {
        $comment = SocialComment::withoutWorkspaceScope()->where('channel_account_id', $account->id)->where('external_id', $parentId)->first();
        if ($comment === null || $comment->replied_at !== null || $comment->reply_external_id === $replyId) {
            return;
        }
        $comment->forceFill([
            'replied_at' => now(), 'reply_external_id' => $replyId, 'reply_body' => $text,
            'status' => $comment->status === SocialComment::OPEN ? SocialComment::DONE : $comment->status,
        ])->save();
    }

    private function fetchPost(ChannelAccount $account, SocialComment $comment): void
    {
        if ($comment->post_id === null) {
            return;
        }
        $known = SocialComment::withoutWorkspaceScope()->where('channel_account_id', $account->id)->where('post_id', $comment->post_id)
            ->whereNotNull('post')->first(['post']);
        if ($known !== null) {
            $comment->forceFill(['post' => $known->post])->save();

            return;
        }
        if (Cache::add("ws:{$account->workspace_id}:cmtpost:{$account->id}:".sha1($comment->post_id), 1, now()->addDay())) {
            FetchCommentPost::dispatch($account->workspace_id, $account->id, $comment->post_id);
        }
    }
}
