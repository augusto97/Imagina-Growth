<?php

declare(strict_types=1);

namespace App\Domain\Billing\Plans;

use App\Domain\Billing\Usage\BillingStatus;
use App\Domain\Billing\Usage\EvaluateBillingStatus;
use App\Domain\Intelligence\Ai\Agent\Actions\EnforceAgentLimit;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Account;
use App\Domain\Workspaces\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Asigna (o quita) el plan de una cuenta: refresca los módulos de sus espacios, sale de la prueba al tener plan,
 * reevalúa la gracia por el nuevo volumen y deja auditoría. La usan la plataforma y los pedidos de cambio de plan.
 */
final class AssignPlan
{
    public function __construct(
        private readonly PlanResolver $plans,
        private readonly EvaluateBillingStatus $status,
        private readonly RecordAuditLog $audit,
        private readonly EnforceAgentLimit $agents,
    ) {}

    /** @param string|null $cycle monthly | annual; null: la forma de pago no cambia */
    public function handle(Account $account, ?string $planId, ?User $actor, ?string $cycle = null): void
    {
        $from = $account->plan_id;
        $fromCycle = (string) (DB::table('accounts')->where('id', $account->id)->value('billing_cycle') ?: PlanPricing::MONTHLY);
        $cycle = in_array($cycle, PlanPricing::CYCLES, true) ? $cycle : $fromCycle;
        $account->forceFill(['plan_id' => $planId, 'billing_cycle' => $cycle])->save();
        if ($cycle !== $fromCycle) {
            $this->audit->handle('platform.billing_cycle', $account, ['from' => $fromCycle, 'to' => $cycle], null, $account->id, $actor?->id);
        }
        if (BillingStatus::of($account->id) === BillingStatus::TRIAL && $planId !== null) {
            DB::table('accounts')->where('id', $account->id)->update(['billing_status' => BillingStatus::ACTIVE, 'updated_at' => now()]);
        }
        $this->plans->refreshAccount($account);
        $this->status->handle($account->refresh());
        // Cambiar solo la forma de pago no es asignar un plan.
        if ($from !== $planId || $cycle === $fromCycle) {
            $this->audit->handle('platform.plan_assigned', $account, ['from' => $from, 'to' => $planId], null, $account->id, $actor?->id);
        }
        // Un plan con menos agentes (0.23.0) pausa los activos de más y avisa.
        $this->agents->forAccounts([(string) $account->id]);
    }
}
