<?php

declare(strict_types=1);

namespace App\Domain\Loyalty\Jobs;

use App\Domain\Commerce\Models\CouponIssued;
use App\Domain\Loyalty\Actions\ReleaseWalletHolds;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Se canceló el pedido que usaba un cupón de saldo (0.75.0): primero se apaga el cupón en la tienda y después vuelve el
 * saldo, para que nadie lo gaste dos veces. Si la tienda no contesta se reintenta; si nunca contesta, lo cierra la
 * limpieza de las 24 horas (`igr:loyalty:settle`).
 */
final class ReleaseWalletCoupon implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 4;

    public function __construct(public string $workspaceIdValue, public string $couponId)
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

    public function handle(ReleaseWalletHolds $holds): void
    {
        $coupon = CouponIssued::query()->find($this->couponId);
        if ($coupon !== null && ! $holds->releaseCoupon($coupon) && $this->attempts() < $this->tries) {
            $this->release([60, 600, 3600][$this->attempts() - 1] ?? 3600);
        }
    }
}
