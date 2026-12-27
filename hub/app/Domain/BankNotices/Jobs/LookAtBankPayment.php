<?php

declare(strict_types=1);

namespace App\Domain\BankNotices\Jobs;

use App\Domain\BankNotices\Models\BankPayment;
use App\Domain\BankNotices\Notices\BankPaymentNotice;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Llegó un aviso del banco (0.96.0): lo que se hace con él, aparte de recibir el correo.
 */
final class LookAtBankPayment implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = 90;

    public int $backoff = 20;

    /** @param bool $quiet alguien está mirando la pantalla de los avisos: no hace falta avisarle */
    public function __construct(public string $workspaceIdValue, public string $paymentId, public bool $quiet = false)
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

    public function handle(): void
    {
        $workspace = Workspace::query()->find($this->workspaceIdValue);
        $payment = BankPayment::query()->find($this->paymentId);
        if ($workspace === null || $payment === null || $this->quiet) {
            return;
        }
        if ($payment->state === BankPayment::UNREAD) {
            BankPaymentNotice::toTeach($workspace, $payment);
        }
    }
}
