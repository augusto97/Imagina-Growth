<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Jobs;

use App\Domain\Intelligence\Ai\Agent\Actions\ReportHiddenOrder;
use App\Domain\Intelligence\Ai\Agent\Support\HiddenOrders;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Avisa que una fuente trae una orden escondida (0.87.0, `HiddenOrders`), fuera de la respuesta al cliente. Cifrado: lleva un pedazo del
 * texto. Uno a la vez por fuente.
 */
final class WarnHiddenOrder implements ShouldBeEncrypted, ShouldBeUniqueUntilProcessing, ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = 60;

    public int $uniqueFor = 600;

    /** @param  array{type: string, ref: string, name: string, url: string|null, text: string}  $found */
    public function __construct(public string $workspaceIdValue, public array $found)
    {
        $this->onQueue('default');
    }

    public function workspaceId(): string
    {
        return $this->workspaceIdValue;
    }

    public function uniqueId(): string
    {
        return $this->workspaceIdValue.':'.HiddenOrders::fingerprint($this->found['type'], $this->found['ref']);
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new SetWorkspaceContext];
    }

    public function handle(ReportHiddenOrder $report): void
    {
        $workspace = Workspace::query()->find($this->workspaceIdValue);
        if ($workspace !== null) {
            $report->handle($workspace, $this->found);
        }
    }
}
