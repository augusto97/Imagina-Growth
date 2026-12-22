<?php

declare(strict_types=1);

namespace App\Domain\Billing\Usage;

use App\Domain\Billing\Mail\BillingNoticeMail;
use App\Domain\Billing\Models\BillingSubscription;
use App\Domain\Billing\Plans\PlanResolver;
use App\Domain\Workspaces\Contracts\Branding;
use App\Domain\Workspaces\Models\Account;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\WorkspaceClosure;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Transiciones del estado de cobro (`BillingStatus`). Una factura vencida o una prueba que terminó frenan la cuenta entera;
 * pasar el 100 % del volumen del plan este mes, solo al negocio que se pasó (0.81.0). Avisa por correo al entrar en gracia
 * y al suspender. No toca una cuenta con el estado puesto a mano mientras dure.
 */
final class EvaluateBillingStatus
{
    public function __construct(private readonly PlanResolver $plans, private readonly Branding $branding) {}

    /**
     * @param  Workspace|null  $only  revisa el volumen de ese negocio y no el de todos los de la cuenta
     * @param  bool  $settled  se acaba de pagar o anular una factura: los días de gracia dados a mano ya no hacen falta
     * @return string el estado de la cuenta
     */
    public function handle(Account $account, ?CarbonImmutable $now = null, ?Workspace $only = null, bool $settled = false): string
    {
        $now ??= CarbonImmutable::now();
        $row = DB::table('accounts')->where('id', $account->id)->first(['id', 'billing_status', 'grace_ends_at', 'trial_ends_at', 'billing_manual_at', 'billing_manual_until']);
        if ($row === null) {
            return BillingStatus::ACTIVE;
        }
        $current = (string) ($row->billing_status ?: BillingStatus::ACTIVE);
        $reasons = $this->reasons($account, $now);
        if (BillingStatus::byHand($row, $now) && ! ($settled && $current === BillingStatus::GRACE && $reasons === [])) {
            return $current;
        }
        $status = $this->account($account, $row, $current, $reasons, $now);
        $workspaces = $only !== null ? [$only] : Workspace::query()->where('account_id', $account->id)->get();
        foreach ($workspaces as $workspace) {
            $this->workspace($account, $workspace, $status, $now);
        }

        return $status;
    }

    /** @return list<string> por qué se frena la cuenta entera: overdue | trial */
    public function reasons(Account $account, ?CarbonImmutable $now = null): array
    {
        $reasons = [];
        if (DB::table('billing_invoices')->where('account_id', $account->id)->where('status', 'overdue')->exists()) {
            $reasons[] = BillingStatus::OVERDUE;
        }
        // La prueba terminó y nadie la convirtió en plan. Con el cobro automático ya autorizado, sigue sola.
        $ended = DB::table('accounts')->where('id', $account->id)->where('billing_status', '!=', BillingStatus::ACTIVE)
            ->where('trial_ends_at', '<=', $now ?? CarbonImmutable::now())->exists();
        if ($ended && BillingSubscription::liveFor($account->id) === null) {
            $reasons[] = BillingStatus::TRIAL_ENDED;
        }

        return $reasons;
    }

    /** @param list<string> $reasons */
    private function account(Account $account, \stdClass $row, string $current, array $reasons, CarbonImmutable $now): string
    {
        $trialEnds = $row->trial_ends_at !== null ? CarbonImmutable::parse((string) $row->trial_ends_at) : null;
        $trialOver = $trialEnds !== null && $trialEnds->lessThanOrEqualTo($now);
        $held = $row->billing_manual_at !== null;
        [$next, $graceEnds] = $this->next($current, $reasons !== [], $row->grace_ends_at, $now);
        if ($next === BillingStatus::ACTIVE && $current !== BillingStatus::ACTIVE && $trialEnds !== null && ! $trialOver) {
            $next = BillingStatus::TRIAL; // se anuló lo vencido y la prueba todavía corre
        } elseif ($current === BillingStatus::TRIAL && $trialOver && $reasons === []) {
            $next = BillingStatus::ACTIVE; // terminó la prueba y el cobro automático ya está autorizado
        }
        if ($next === $current && ! $held) {
            return $current;
        }
        $update = ['billing_status' => $next, 'grace_ends_at' => $graceEnds, 'updated_at' => now(),
            'billing_manual_at' => null, 'billing_manual_until' => null, 'billing_manual_reason' => null, 'billing_manual_by' => null];
        if ($next === BillingStatus::ACTIVE) {
            $update['trial_ends_at'] = null;
        }
        // Dos revisiones a la vez, o alguien que lo cambia a mano en este momento: solo una lo mueve y avisa.
        $moved = DB::table('accounts')->where('id', $account->id)->where('billing_status', $current)->where('billing_manual_at', $row->billing_manual_at)->update($update);
        if ($moved === 0) {
            return BillingStatus::of($account->id);
        }
        if ($next !== $current && in_array($next, [BillingStatus::GRACE, BillingStatus::SUSPENDED], true)) {
            $workspace = Workspace::query()->where('account_id', $account->id)->orderBy('created_at')->first();
            if ($workspace !== null) {
                $this->notify(BillingRecipients::for($account), $workspace, $account->name, $next, $reasons[0] ?? BillingStatus::OVERDUE, $graceEnds);
            }
        }

        return $next;
    }

    /** El volumen de un negocio: se frena él, no los demás de la cuenta. */
    private function workspace(Account $account, Workspace $workspace, string $accountStatus, CarbonImmutable $now): void
    {
        $row = DB::table('workspaces')->where('id', $workspace->id)->first(['status', 'usage_status', 'usage_grace_ends_at']);
        if ($row === null) {
            return;
        }
        $current = (string) ($row->usage_status ?? BillingStatus::ACTIVE);
        $over = $row->status !== WorkspaceClosure::STATUS && $this->over($workspace);
        [$next, $graceEnds] = $this->next($current, $over, $row->usage_grace_ends_at, $now);
        if ($next === $current) {
            return;
        }
        $moved = DB::table('workspaces')->where('id', $workspace->id)->where('usage_status', $row->usage_status)
            ->update(['usage_status' => $next === BillingStatus::ACTIVE ? null : $next, 'usage_grace_ends_at' => $graceEnds]);
        // Si la cuenta entera ya está igual o peor, ese correo ya salió; que se pasó del volumen lo dijo el aviso del 100 %.
        if ($moved > 0 && $next !== BillingStatus::ACTIVE && BillingStatus::weight($next) > BillingStatus::weight($accountStatus)) {
            $this->notify(BillingRecipients::for($account, $workspace), $workspace, $workspace->name, $next, BillingStatus::OVERAGE, $graceEnds);
        }
    }

    /**
     * activa o en prueba → gracia → suspendida mientras haya un motivo; sin motivo, activa.
     *
     * @return array{0: string, 1: CarbonImmutable|null} el estado y hasta cuándo va la gracia
     */
    private function next(string $current, bool $stopped, mixed $graceEnds, CarbonImmutable $now): array
    {
        $until = $graceEnds !== null ? CarbonImmutable::parse((string) $graceEnds) : null;
        if (! $stopped) {
            return [$current === BillingStatus::TRIAL ? $current : BillingStatus::ACTIVE, null];
        }

        return match (true) {
            $current === BillingStatus::GRACE && $until !== null && $now->greaterThanOrEqualTo($until) => [BillingStatus::SUSPENDED, $until],
            in_array($current, [BillingStatus::GRACE, BillingStatus::SUSPENDED], true) => [$current, $until],
            default => [BillingStatus::GRACE, $now->addDays((int) config('igr-plans.grace_days', 7))],
        };
    }

    private function over(Workspace $workspace): bool
    {
        $metric = $this->plans->metric($workspace);
        $limit = $this->plans->limit($workspace, $metric);

        return $limit !== null && (int) DB::table('usage_counters')->where('workspace_id', $workspace->id)
            ->where('period', UsageCalculator::currentPeriod($workspace))->value($metric) >= $limit;
    }

    /** @param list<string> $recipients */
    private function notify(array $recipients, Workspace $workspace, string $name, string $status, string $reason, ?CarbonImmutable $graceEnds): void
    {
        $brand = $this->branding->for($workspace);
        foreach ($recipients as $to) {
            try {
                Mail::to($to)->send(new BillingNoticeMail($name, $status, $reason, $graceEnds, $brand, UsageAlerts::url($workspace)));
            } catch (Throwable $e) {
                Log::warning('igr.billing.notice_failed', ['account' => $workspace->account_id, 'error' => class_basename($e)]);
            }
        }
    }
}
