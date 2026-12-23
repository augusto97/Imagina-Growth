<?php

declare(strict_types=1);

namespace App\Domain\Loyalty\Jobs;

use App\Domain\Commerce\Models\CouponIssued;
use App\Domain\Loyalty\Ledger\DatabaseLoyaltyLedger;
use App\Domain\Loyalty\Models\LedgerEntry;
use App\Domain\Loyalty\Models\LoyaltyReward;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Cómo terminó un canje cuyo cupón la tienda no alcanzó a crear en el momento (0.84.0, `FinishCoupon`): si lo creó, el evento
 * `points.redeemed` con su código; si no se pudo, los puntos vuelven. Repetirlo no cambia nada.
 */
final class SettleRedemption implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [30, 120, 600, 3600];

    public function __construct(public string $workspaceIdValue, public string $debitId, public string $couponId, public bool $created)
    {
        $this->onQueue('default');
        $this->afterCommit();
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

    public function handle(DatabaseLoyaltyLedger $ledger): void
    {
        $debit = LedgerEntry::query()->find($this->debitId);
        $coupon = CouponIssued::query()->find($this->couponId);
        if ($debit === null || $coupon === null) {
            return;
        }
        if (! $this->created) {
            $ledger->earnBack($debit->contact_id, abs($debit->points()), 'redeem-undo:'.$debit->id, $debit->id);

            return;
        }
        $reward = LoyaltyReward::query()->find((string) $coupon->source_id);
        $ledger->announceRedeemed($debit, array_filter(['reward_id' => $reward?->publicId(), 'reward_kind' => $reward?->kind, 'coupon_code' => $coupon->code], fn ($v) => $v !== null));
    }
}
