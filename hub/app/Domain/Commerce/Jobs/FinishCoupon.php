<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Jobs;

use App\Domain\Commerce\Actions\SiteCouponIssuer;
use App\Domain\Commerce\Exceptions\CouponIssueException;
use App\Domain\Commerce\Models\CouponIssued;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Support\SiteLine;
use App\Domain\Sites\Support\SiteLineBusy;
use App\Support\Net\PublicLimit;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

/**
 * Termina el cupón que la tienda no alcanzó a crear (0.84.0): con su mismo código, a su ritmo y durante tres días. La espera
 * entre intentos crece con la edad del cupón (segundos al principio, horas al final).
 *
 * `then` es lo que sigue cuando ya sirve (mandárselo a la persona) y `otherwise`, lo que toca si no se pudo (devolver los
 * puntos). Cada uno se encola una sola vez.
 */
final class FinishCoupon implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const GIVE_UP_HOURS = 72;

    /** Con tres días de intentos alcanza de sobra: es el freno si la hora no avanza. */
    private const MAX_ROUNDS = 60;

    private const FIRST_WAIT = 15;

    private const LONGEST_WAIT = 6 * 3600;

    public int $tries = 3;

    public function __construct(
        public string $workspaceIdValue,
        public string $couponId,
        public ?ShouldQueue $then = null,
        public ?ShouldQueue $otherwise = null,
        public int $hours = self::GIVE_UP_HOURS,
        public int $round = 0,
    ) {
        $this->onQueue('default');
        $this->afterCommit();
    }

    /** El cupón queda pendiente y se empieza a intentar ya mismo. */
    public static function later(CouponIssued $coupon, ?ShouldQueue $then = null, ?ShouldQueue $otherwise = null, int $hours = self::GIVE_UP_HOURS): void
    {
        $coupon->forceFill(['status' => 'pending'])->save();
        self::dispatch($coupon->workspace_id, $coupon->id, $then, $otherwise, $hours);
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

    public function handle(SiteCouponIssuer $issuer): void
    {
        $coupon = CouponIssued::query()->find($this->couponId);
        if ($coupon === null || $coupon->status !== 'pending') {
            return;
        }
        $age = (int) max(0, now()->getTimestamp() - ($coupon->getAttribute('created_at')?->getTimestamp() ?? 0));
        if ($age >= $this->hours * 3600 || $this->round >= self::MAX_ROUNDS) {
            $this->giveUp($coupon);

            return;
        }
        $site = Site::query()->find($coupon->site_id);
        $wait = $site !== null && SiteLine::resting($site) > 0 ? SiteLine::resting($site) : self::pace($coupon);
        if ($wait === null) {
            try {
                $issuer->finish($coupon);
                if ($this->then !== null) {
                    dispatch($this->then);
                }

                return;
            } catch (CouponIssueException $e) {
                $busy = $e->getPrevious();
                $wait = $busy instanceof SiteLineBusy ? $busy->retryAfter : 0;
            }
        }
        self::dispatch($this->workspaceIdValue, $this->couponId, $this->then, $this->otherwise, $this->hours, $this->round + 1)
            ->delay(now()->addSeconds(max(self::FIRST_WAIT, $wait, min(self::LONGEST_WAIT, intdiv($age, 2))) + random_int(0, 10)));
    }

    /** Lo que falta para poder crear otro de los que quedaron para después: a la tienda no le llegan todos juntos. */
    private static function pace(CouponIssued $coupon): ?int
    {
        return PublicLimit::attempt([['igr-coupons:late:'.$coupon->site_id, (int) config('igr-public.forms.coupons_late_per_site_per_minute', 20), 60]]);
    }

    private function giveUp(CouponIssued $coupon): void
    {
        $coupon->forceFill(['status' => 'failed'])->save();
        Log::warning('igr.coupon.given_up', ['coupon' => $coupon->id, 'site' => $coupon->site_id, 'source' => $coupon->source_type]);
        if ($this->otherwise !== null) {
            dispatch($this->otherwise);
        }
    }
}
