<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Comments;

use App\Domain\Messaging\Comments\Models\SocialComment;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * La IA atiende un comentario nuevo (0.65.0, `AnswerComment`) en la cola `ai`, `CommentAi::DELAY_SECONDS` después de que
 * llega por el webhook. Solo lleva IDs: el texto se lee cifrado de `social_comments`. Una falla inesperada suelta el
 * comentario y se reintenta.
 */
final class AnswerCommentJob implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 300];

    public function __construct(public string $workspaceIdValue, public string $commentId)
    {
        $this->onQueue('ai:live');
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

    public function handle(AnswerComment $answer): void
    {
        $comment = SocialComment::query()->find($this->commentId);
        if ($comment !== null) {
            $answer->handle($comment);
        }
    }
}
