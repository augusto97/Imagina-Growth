<?php

declare(strict_types=1);

namespace App\Domain\Billing\Usage;

use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\WorkspaceClosure;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Estado de cobro (M21), sin cortes bruscos: `trial` → `active`; con un motivo → `grace` (7 días, con aviso); si al
 * terminar la gracia sigue igual → `suspended`, que solo bloquea el marketing y las importaciones nuevas
 * (`PlanEntitlements`). Al resolverse vuelve a `active`.
 *
 * Desde la 0.81.0 son dos niveles:
 * - la cuenta (`accounts.billing_status`): una factura vencida o una prueba que terminó frenan a todos sus negocios;
 * - el negocio (`workspaces.usage_status`): pasarse del volumen del plan frena solo a ese.
 *
 * Lo que rige en un negocio es lo más grave de los dos (`forWorkspaces`), salvo que la plataforma haya puesto el estado de
 * la cuenta a mano: mientras dure, manda ese para todos.
 */
final class BillingStatus
{
    public const TRIAL = 'trial';

    public const ACTIVE = 'active';

    public const GRACE = 'grace';

    public const SUSPENDED = 'suspended';

    /** Por qué está frenado. */
    public const BY_HAND = 'manual';

    public const OVERDUE = 'overdue';

    public const TRIAL_ENDED = 'trial';

    public const OVERAGE = 'overage';

    private const WEIGHT = [self::ACTIVE => 0, self::TRIAL => 1, self::GRACE => 2, self::SUSPENDED => 3];

    /** El de la cuenta, sin mirar el volumen de sus negocios. */
    public static function of(string $accountId): string
    {
        return (string) (DB::table('accounts')->where('id', $accountId)->value('billing_status') ?: self::ACTIVE);
    }

    /** El que rige en un negocio. */
    public static function forWorkspace(Workspace $workspace): string
    {
        return self::forWorkspaces([(string) $workspace->id])[(string) $workspace->id]['status'];
    }

    /**
     * El que rige en varios negocios, en una consulta (`/api/me` con todos los de una agencia).
     *
     * @param  list<string>  $ids
     * @return array<string, array{status: string, reason: string|null, grace_ends_at: string|null, trial_ends_at: string|null}>
     */
    public static function forWorkspaces(array $ids): array
    {
        $now = CarbonImmutable::now();
        $rows = $ids === [] ? collect() : DB::table('workspaces')->join('accounts', 'accounts.id', '=', 'workspaces.account_id')->whereIn('workspaces.id', $ids)
            ->get(['workspaces.id', 'workspaces.usage_status', 'workspaces.usage_grace_ends_at', 'accounts.billing_status', 'accounts.grace_ends_at', 'accounts.trial_ends_at',
                'accounts.billing_manual_at', 'accounts.billing_manual_until'])->keyBy('id');
        $out = [];
        foreach ($ids as $id) {
            $row = $rows->get($id);
            $own = (string) ($row->billing_status ?? self::ACTIVE);
            $usage = (string) ($row->usage_status ?? self::ACTIVE);
            $byHand = $row !== null && self::byHand($row, $now);
            $byUsage = ! $byHand && self::weight($usage) > self::weight($own);
            $trialEnds = isset($row->trial_ends_at) ? CarbonImmutable::parse((string) $row->trial_ends_at) : null;
            $status = $byUsage ? $usage : $own;
            $out[$id] = [
                'status' => $status,
                'reason' => match (true) {
                    ! in_array($status, [self::GRACE, self::SUSPENDED], true) => null,
                    $byHand => self::BY_HAND,
                    $byUsage => self::OVERAGE,
                    $trialEnds !== null && $trialEnds->lessThanOrEqualTo($now) => self::TRIAL_ENDED,
                    default => self::OVERDUE,
                },
                'grace_ends_at' => self::iso($byUsage ? $row->usage_grace_ends_at : ($row->grace_ends_at ?? null)),
                'trial_ends_at' => $trialEnds?->toIso8601String(),
            ];
        }

        return $out;
    }

    /**
     * Cómo se cuenta cada cuenta en el resumen de la plataforma y en el lote del mes: el suyo o, si está activa pero todos sus
     * negocios abiertos están frenados por volumen, el del que menos. Así una cuenta de un solo negocio se factura (o se
     * salta) igual que antes de la 0.81.0.
     *
     * @return array<string, string> por id de cuenta
     */
    public static function overallFor(): array
    {
        $usage = DB::table('workspaces')->where('status', '!=', WorkspaceClosure::STATUS)->groupBy('account_id')
            ->selectRaw("account_id, SUM(usage_status IS NULL) AS free, SUM(usage_status = 'grace') AS grace")->get()->keyBy('account_id');
        $out = [];
        foreach (DB::table('accounts')->get(['id', 'billing_status', 'billing_manual_at', 'billing_manual_until']) as $account) {
            $own = (string) ($account->billing_status ?: self::ACTIVE);
            $row = $usage->get($account->id);
            if ($own === self::ACTIVE && $row !== null && (int) $row->free === 0 && ! self::byHand($account)) {
                $own = (int) $row->grace > 0 ? self::GRACE : self::SUSPENDED;
            }
            $out[(string) $account->id] = $own;
        }

        return $out;
    }

    /** ¿La plataforma puso el estado a mano y sigue vigente? Mientras dure, la revisión automática no lo toca. */
    public static function byHand(object $account, ?CarbonImmutable $now = null): bool
    {
        $at = $account->billing_manual_at ?? null;
        $until = $account->billing_manual_until ?? null;

        return $at !== null && ($until === null || CarbonImmutable::parse((string) $until)->greaterThan($now ?? CarbonImmutable::now()));
    }

    /** @return array{reason: string|null, until: string|null, at: string|null, by: string|null}|null lo puesto a mano, para la plataforma */
    public static function byHandArray(object $account, ?string $by): ?array
    {
        return ! self::byHand($account) ? null : [
            'reason' => $account->billing_manual_reason ?? null, 'until' => self::iso($account->billing_manual_until ?? null),
            'at' => self::iso($account->billing_manual_at ?? null), 'by' => $by,
        ];
    }

    /** En prueba, o la prueba terminó y nadie la convirtió en plan. */
    public static function onTrial(string $accountId): bool
    {
        return DB::table('accounts')->where('id', $accountId)
            ->where(fn ($q) => $q->where('billing_status', self::TRIAL)->orWhereNotNull('trial_ends_at'))->exists();
    }

    /** Tiene plan o ya pagó: deja de estar en prueba y su fecha de fin no la frena. */
    public static function endTrial(string $accountId): void
    {
        DB::table('accounts')->where('id', $accountId)->where('billing_status', self::TRIAL)->update(['billing_status' => self::ACTIVE, 'updated_at' => now()]);
        DB::table('accounts')->where('id', $accountId)->whereNotNull('trial_ends_at')->update(['trial_ends_at' => null, 'trial_notice_at' => null]);
    }

    public static function weight(string $status): int
    {
        return self::WEIGHT[$status] ?? 0;
    }

    private static function iso(mixed $value): ?string
    {
        return $value !== null ? CarbonImmutable::parse((string) $value)->toIso8601String() : null;
    }
}
