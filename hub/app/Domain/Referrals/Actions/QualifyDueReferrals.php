<?php

declare(strict_types=1);

namespace App\Domain\Referrals\Actions;

use App\Domain\Commerce\Models\Order;
use App\Domain\Referrals\Models\AffiliateConversion;
use App\Domain\Referrals\Models\Referral;
use App\Domain\Referrals\Support\OrderState;
use App\Domain\Referrals\Support\Programs;
use App\Domain\Referrals\Support\ReferralEvents;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Lo que pasó el periodo de devolución (cada hora, por espacio de trabajo):
 *
 * - Referidos `ordered` con `qualifies_at` vencido y fuera de revisión: se revisa el
 *   pedido una última vez → `qualified` (emite `referral.converted`) → recompensa.
 * - Referidos `qualified` sin recompensa (falló antes o se aprobó en revisión): reintento.
 * - Comisiones `pending` con `qualifies_at` vencido → `approved`.
 * - Pedidos pagados, completados o anulados sin `qualifies_at` (el evento llegó antes que
 *   la atribución, o la tienda nunca los completa): se sincronizan.
 * - Lo que la tienda nunca completó y ya habría cumplido el plazo el día de actualizar a la
 *   0.78.0 no se paga de golpe: queda `held` hasta que el negocio lo apruebe. El corte es la
 *   primera pasada, guardada una vez por espacio de trabajo; lo que se cumple después sigue solo.
 *
 * Debe correr dentro del contexto del espacio de trabajo.
 */
final class QualifyDueReferrals
{
    private const FIRST_PASS = 'referrals_first_pass_at';

    public function __construct(
        private readonly SyncReferralOrder $sync,
        private readonly Programs $programs,
        private readonly RewardReferrer $reward,
        private readonly ReferralEvents $events,
        private readonly CurrentWorkspace $current,
    ) {}

    /** @return array{qualified: int, rewarded: int, approved: int} */
    public function handle(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $counts = ['qualified' => 0, 'rewarded' => 0, 'approved' => 0];
        $firstPass = $this->firstPass($now);

        // Solo los que ya se pueden mover: uno sin pagar espera, y muchos así no le quitan el turno a los demás (0.78.0).
        $ready = fn ($q) => $q->select('id')->from('orders')->where('workspace_id', $this->current->id())
            ->where(fn ($w) => $w->where('is_paid', true)->orWhereIn('status', ['completed', ...OrderState::VOID_STATUSES]));
        $missing = Referral::query()->where('status', Referral::ORDERED)->whereNull('qualifies_at')->whereIn('order_id', $ready)->limit(500)->pluck('order_id')
            ->merge(AffiliateConversion::query()->where('status', 'pending')->whereNull('qualifies_at')->whereIn('order_id', $ready)->limit(500)->pluck('order_id'))
            ->unique()->all();
        foreach (Order::query()->whereIn('id', $missing)->get() as $order) {
            $this->sync->handle($order, $now);
        }

        $due = Referral::query()->where('status', Referral::ORDERED)->where('qualifies_at', '<=', $now)
            ->where(fn ($q) => $q->whereNull('review_status')->orWhere('review_status', 'approved'))->limit(500)->get();
        foreach ($due as $referral) {
            if ($this->qualify($referral, $now, $firstPass)) {
                $counts['qualified']++;
            }
        }

        $toReward = Referral::query()->where('status', Referral::QUALIFIED)
            ->where(fn ($q) => $q->whereNull('review_status')->orWhere('review_status', 'approved'))->limit(500)->get();
        foreach ($toReward as $referral) {
            if ($this->reward->handle($referral, $now)) {
                $counts['rewarded']++;
            }
        }

        foreach (AffiliateConversion::query()->where('status', 'pending')->whereNull('held_at')->where('qualifies_at', '<=', $now)->limit(1000)->get() as $conversion) {
            $order = Order::query()->find($conversion->order_id);
            if ($order !== null) {
                $this->sync->handle($order, $now);
                $conversion->refresh();
                if ($conversion->status === 'pending' && $this->dueBefore($firstPass, $conversion->qualifies_at, $order)) {
                    $conversion->forceFill(['held_at' => $now])->save();

                    continue;
                }
            }
            if ($conversion->status === 'pending' && $conversion->qualifies_at !== null) {
                $conversion->forceFill(['status' => 'approved', 'approved_at' => $now])->save();
                $counts['approved']++;
            }
        }

        return $counts;
    }

    /**
     * Revisa el pedido una última vez y, si el referido ya cumplió el plazo, lo califica (la recompensa va aparte).
     * Sin `$firstPass`, quien llama ya tiene la aprobación del negocio.
     */
    public function qualify(Referral $referral, CarbonImmutable $now, ?CarbonImmutable $firstPass = null): bool
    {
        $order = $referral->order_id !== null ? Order::query()->find($referral->order_id) : null;
        if ($order === null) {
            return false;
        }
        $this->sync->handle($order, $now);
        $referral->refresh();
        if ($referral->status !== Referral::ORDERED || $referral->qualifies_at === null || $referral->qualifies_at->gt($now) || OrderState::isVoid($order)) {
            return false;
        }
        // Uno que alguien del equipo ya aprobó en la revisión no se vuelve a preguntar.
        if ($firstPass !== null && $referral->review_status === null && $this->dueBefore($firstPass, $referral->qualifies_at, $order)) {
            $referral->forceFill(['review_status' => Referral::HELD])->save();

            return false;
        }
        $referral->forceFill(['status' => Referral::QUALIFIED])->save();
        $this->events->converted($referral, $order);

        return true;
    }

    /** ¿Solo cuenta por la regla nueva (la tienda no completó el pedido) y ya estaba cumplido en la primera pasada? */
    private function dueBefore(CarbonImmutable $firstPass, ?CarbonInterface $due, Order $order): bool
    {
        return $due !== null && $due->lte($firstPass) && ! OrderState::isComplete($order, $this->programs->settings()?->qualifiesOnPaid() ?? false);
    }

    /** La primera pasada de la 0.78.0 en este negocio. Se guarda una vez; solo esta clave, sin pisar los demás ajustes. */
    private function firstPass(CarbonImmutable $now): CarbonImmutable
    {
        $workspace = $this->current->get();
        $saved = $workspace->setting(self::FIRST_PASS);
        if (! is_string($saved)) {
            $path = '$.'.self::FIRST_PASS;
            DB::update("UPDATE workspaces SET settings = JSON_SET(COALESCE(settings, '{}'), '{$path}', ?) WHERE id = ? AND JSON_VALUE(settings, '{$path}') IS NULL", [$now->toIso8601String(), $workspace->id]);
            $saved = DB::scalar("SELECT JSON_VALUE(settings, '{$path}') FROM workspaces WHERE id = ?", [$workspace->id]);
        }

        return is_string($saved) ? CarbonImmutable::parse($saved) : $now;
    }
}
