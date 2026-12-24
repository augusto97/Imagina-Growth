<?php

declare(strict_types=1);

namespace App\Domain\Billing\Subscriptions;

use App\Domain\Billing\Models\BillingSubscription;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Carbon;

/**
 * «El 10 de abril se cobra tu plan» (0.87.0, modulos.md M21): un correo unos días antes de cada cobro automático, con cuánto,
 * cuándo, con qué y dónde cancelar. En México es obligatorio avisar al menos cinco días antes de una renovación automática
 * (cumplimiento.md §6); se le avisa a todo el mundo, para que nadie desconozca un cobro.
 *
 * Una vez por cobro (`told_charge_at`). Si el correo no salió, la siguiente revisión lo intenta otra vez. Del primer cobro ya se
 * dijo la fecha al activarlo: solo se recuerda si pasó tiempo.
 */
final class UpcomingCharges
{
    /** Lo mínimo que pide la ley en México: la configuración no puede bajar de aquí. */
    public const MIN_DAYS = 5;

    public function __construct(private readonly SubscriptionNotifier $notifier) {}

    public static function days(): int
    {
        return max(self::MIN_DAYS, (int) config('igr-plans.subscriptions.notice_days', 7));
    }

    /** @return int a cuántas cuentas se les avisó */
    public function tell(): int
    {
        $until = now()->addDays(self::days());
        $told = 0;
        BillingSubscription::query()->where('status', BillingSubscription::ACTIVE)
            ->where(fn ($q) => $q->whereNull('told_charge_at')->orWhere('told_charge_at', '<', now()))
            ->where(fn ($q) => $q->whereBetween('next_charge_at', [now(), $until])
                ->orWhere(fn ($first) => $first->whereNull('next_charge_at')->whereNull('last_charge_at')->whereBetween('start_at', [now(), $until])))
            ->orderBy('id')->each(function (BillingSubscription $s) use (&$told): void {
                $at = $s->nextCharge();
                if ($at === null || $this->justSaid($s, $at)) {
                    return;
                }
                $before = $s->told_charge_at;
                $taken = BillingSubscription::query()->whereKey($s->id)->where('status', BillingSubscription::ACTIVE)
                    ->where(fn ($q) => $q->whereNull('told_charge_at')->orWhere('told_charge_at', '<', now()))->update(['told_charge_at' => $at]);
                if ($taken !== 1) {
                    return;
                }
                if ($this->notifier->upcoming($s, $at->toImmutable()->setTimezone($this->timezone($s)))) {
                    $told++;
                } else {
                    BillingSubscription::query()->whereKey($s->id)->update(['told_charge_at' => $before]);
                }
            });

        return $told;
    }

    /** El correo de «Tu cobro automático está activo» acaba de decir la fecha del primero. */
    private function justSaid(BillingSubscription $s, Carbon $at): bool
    {
        return $s->last_charge_at === null && $s->activated_at !== null && $s->activated_at->greaterThan($at->copy()->subDays(2 * self::days()));
    }

    /** La fecha es la del negocio, no la del servidor. */
    private function timezone(BillingSubscription $s): string
    {
        $zone = Workspace::query()->where('account_id', $s->account_id)->orderBy('created_at')->value('timezone');

        return is_string($zone) && $zone !== '' ? $zone : 'America/Bogota';
    }
}
