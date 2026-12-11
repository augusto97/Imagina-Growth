<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Comments;

use App\Domain\Messaging\Models\ChannelAccount;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Encola la respuesta privada a un comentario (0.32.0, C12) fuera del webhook, en `messages:live` (es una respuesta a
 * una persona que espera). Cifrado: lleva el mensaje y los IDs de Meta. Una falla temporal de Meta se reintenta.
 */
final class ReplyToCommentJob implements ShouldBeEncrypted, ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 4;

    /** @var list<int> */
    public array $backoff = [30, 120, 600];

    public function __construct(
        public string $workspaceIdValue,
        public string $accountId,
        public string $commentId,
        public string $postId,
        public string $fromId,
        public string $keyword,
        public string $text,
        public ?string $at = null,
    ) {
        $this->onQueue('messages:live');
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

    public function handle(ReplyToComment $reply): void
    {
        $account = ChannelAccount::query()->find($this->accountId);
        if ($account === null) {
            return;
        }
        $status = $reply->handle($account, $this->commentId, $this->postId, $this->fromId, $this->keyword, $this->text,
            $this->at !== null ? CarbonImmutable::parse($this->at) : null);
        if ($status === 'retry' && $this->attempts() < $this->tries) {
            $this->release($this->backoff[min(count($this->backoff) - 1, max(0, $this->attempts() - 1))]);
        }
    }
}
