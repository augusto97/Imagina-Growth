<?php

declare(strict_types=1);

namespace App\Domain\Billing\Usage;

use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Account;
use App\Domain\Workspaces\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * El estado de cobro que pone la plataforma (0.81.0, modulos.md M21). Antes la revisión de cada hora lo deshacía.
 *
 * - `active` y `suspended`: a mano, con motivo y hasta una fecha o sin ella. Mientras dure rige en toda la cuenta y nadie lo
 *   cambia solo.
 * - `grace`: unos días más; al terminar se suspende si sigue el motivo y si no vuelve a activa. Se levanta antes si paga.
 * - `trial`: en prueba hasta una fecha. No queda a mano: una factura vencida la frena igual.
 * - `auto`: se quita lo puesto a mano (o termina la prueba) y vuelve a regirse por sus facturas y su volumen.
 */
final class SetBillingStatus
{
    public const AUTO = 'auto';

    public const OPTIONS = [self::AUTO, BillingStatus::TRIAL, BillingStatus::ACTIVE, BillingStatus::GRACE, BillingStatus::SUSPENDED];

    public function __construct(private readonly EvaluateBillingStatus $evaluate, private readonly RecordAuditLog $audit) {}

    /** @return string el estado en que quedó */
    public function handle(Account $account, string $status, User $by, ?string $reason = null, ?CarbonImmutable $until = null, ?int $graceDays = null): string
    {
        $from = BillingStatus::of($account->id);
        if ($status === BillingStatus::GRACE) {
            $until = CarbonImmutable::now()->addDays($graceDays ?? (int) config('igr-plans.grace_days', 7));
        }
        $byHand = in_array($status, [BillingStatus::ACTIVE, BillingStatus::GRACE, BillingStatus::SUSPENDED], true);
        $update = [
            'billing_status' => $status === self::AUTO ? ($from === BillingStatus::TRIAL ? BillingStatus::ACTIVE : $from) : $status,
            'grace_ends_at' => $status === BillingStatus::GRACE ? $until : null,
            'billing_manual_at' => $byHand ? now() : null,
            'billing_manual_until' => $byHand ? $until : null,
            'billing_manual_reason' => $byHand ? $reason : null,
            'billing_manual_by' => $byHand ? $by->id : null,
            'updated_at' => now(),
        ];
        if ($status === self::AUTO && $from === BillingStatus::GRACE) {
            unset($update['grace_ends_at']); // sigue con el plazo que ya tenía
        }
        if ($status === BillingStatus::TRIAL) {
            $update += ['trial_ends_at' => $until, 'trial_notice_at' => null];
        } elseif (in_array($status, [BillingStatus::ACTIVE, self::AUTO], true)) {
            $update += ['trial_ends_at' => null, 'trial_notice_at' => null];
        }
        DB::table('accounts')->where('id', $account->id)->update($update);
        if ($status === BillingStatus::ACTIVE) {
            // Activarla a mano también suelta a los negocios frenados por volumen.
            DB::table('workspaces')->where('account_id', $account->id)->whereNotNull('usage_status')->update(['usage_status' => null, 'usage_grace_ends_at' => null]);
        }
        $result = $byHand ? $status : $this->evaluate->handle($account);
        $this->audit->handle('platform.billing_status', $account, array_filter([
            'from' => $from, 'to' => $status, 'reason' => $reason, 'until' => $until?->toDateString(),
        ], fn ($v) => $v !== null && $v !== ''), null, $account->id, $by->id);

        return $result;
    }
}
