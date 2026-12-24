<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Email\Mailbox;

use App\Domain\Messaging\Inbound\InboundRetry;
use App\Domain\Messaging\Models\InboundEmail;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Lee un correo que llegó y lo deja en su lugar (`HandleInboundEmail`). Si no termina, `igr:mail:pending` lo vuelve a intentar.
 */
final class ReadInboundEmail implements ShouldQueue, WorkspaceAware
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [15, 60];

    /** La firma del remitente se busca en el DNS, y un correo puede traer 40 MB. */
    public int $timeout = 150;

    public function __construct(private readonly string $workspaceId, private readonly string $emailId)
    {
        $this->onQueue('triggers');
    }

    public function workspaceId(): string
    {
        return $this->workspaceId;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new SetWorkspaceContext];
    }

    public function handle(HandleInboundEmail $handle): void
    {
        $email = InboundEmail::query()->find($this->emailId);
        if ($email === null || $email->state !== InboundEmail::RECEIVED) {
            return;
        }
        try {
            $handle->handle($email);
        } catch (InboundRetry) {
            $this->release(30); // otro proceso lo tiene
        }
    }
}
