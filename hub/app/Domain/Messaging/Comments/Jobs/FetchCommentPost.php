<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Comments\Jobs;

use App\Domain\Messaging\Comments\Models\SocialComment;
use App\Domain\Messaging\Comments\Support\CommentApi;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Trae de la red (Meta o LinkedIn) lo público de una publicación comentada (0.53.0: enlace, texto recortado y foto) y lo deja en sus
 * comentarios (`social_comments.post`), para que «Comentarios» muestre a qué publicación responde cada uno. Si la red no la
 * deja leer, el comentario se muestra sin ella.
 */
final class FetchCommentPost implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 2;

    public int $timeout = 30;

    public function __construct(public string $workspaceIdValue, public string $accountId, public string $postId)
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

    public function handle(CommentApi $api): void
    {
        $account = ChannelAccount::query()->find($this->accountId);
        if ($account === null || ! $account->isActive()) {
            return;
        }
        $post = $api->post($account, $this->postId);
        if ($post === null) {
            return;
        }
        SocialComment::query()->where('channel_account_id', $account->id)->where('post_id', $this->postId)->update(['post' => json_encode($post)]);
    }
}
