<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Says\Jobs;

use App\Domain\Inbox\Says\CheckIdea;
use App\Domain\Inbox\Says\Models\MessageCondition;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Revisa una vez, con la IA, si la idea que se acaba de poner en uso busca enterarse de algo delicado (0.93.0, `CheckIdea`). Cola `ai`. */
final class CheckIdeaJob implements ShouldBeUnique, ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public int $uniqueFor = 300;

    public function __construct(public string $workspaceIdValue, public string $conditionId)
    {
        $this->onQueue('ai');
    }

    public function uniqueId(): string
    {
        return $this->conditionId;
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

    public function handle(CheckIdea $check): void
    {
        $condition = MessageCondition::query()->find($this->conditionId);
        if ($condition !== null) {
            $check->handle($condition);
        }
    }
}
