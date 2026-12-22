<?php

declare(strict_types=1);

namespace App\Domain\Payments\Jobs;

use App\Domain\Payments\Actions\ReportShortPayment;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Le cuenta al equipo que llegó un pago por menos (0.81.0), unos minutos después de que entró: si la persona pagó con dos
 * medios, la otra parte ya completó el enlace y no hay nada que avisar.
 */
final class TellShortPayment implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 60;

    public function __construct(public string $workspaceIdValue, public string $linkId, public string $paymentId, public string $total)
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

    public function handle(ReportShortPayment $report): void
    {
        $workspace = Workspace::query()->find($this->workspaceIdValue);
        $link = PaymentLink::query()->find($this->linkId);
        if ($workspace !== null && $link !== null) {
            $report->tell($workspace, $link, $this->paymentId, $this->total);
        }
    }
}
