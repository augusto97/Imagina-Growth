<?php

declare(strict_types=1);

namespace App\Domain\Loyalty\Support;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Loyalty\Models\LedgerEntry;
use App\Domain\Loyalty\Models\LoyaltyProgram;
use App\Domain\Loyalty\Models\LoyaltyTier;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Puntos por compras en el local desde la bandeja (0.56.0, modulos.md M13): **la** lectura del ajuste
 * `earn_rules.in_store` (`{enabled, max_amount}`; apagado por defecto y sin tope no se enciende) y la regla de cuántos
 * puntos da una compra: la base del programa por el multiplicador del nivel de la persona y el de la campaña de puntos
 * activa (sin el de categorías: no hay productos). No es un pedido ni una venta atribuida.
 */
final class InStore
{
    /** Motivo de la suma en el libro. */
    public const REASON = 'in_store';

    /** Motivo de la anulación en el libro. */
    public const VOID_REASON = 'in_store_void';

    /** Días en los que un administrador puede anular una suma. */
    public const VOID_DAYS = 30;

    /** @return array{enabled: bool, max_amount: string|null} */
    public static function of(?LoyaltyProgram $program): array
    {
        return self::normalize($program !== null ? (((array) $program->earn_rules)['in_store'] ?? null) : null);
    }

    /** @return array{enabled: bool, max_amount: string|null} */
    public static function normalize(mixed $raw): array
    {
        $raw = is_array($raw) ? $raw : [];
        $max = is_numeric($raw['max_amount'] ?? null) && (float) $raw['max_amount'] > 0 ? Decimal::of((string) $raw['max_amount']) : null;

        return ['enabled' => (bool) ($raw['enabled'] ?? false) && $max !== null, 'max_amount' => $max];
    }

    /** Puntos de una compra de `$amount` (moneda del espacio de trabajo) con los multiplicadores dados. */
    public static function points(ProgramRules $rules, string $amount, float $tierMultiplier, float $campaignMultiplier): int
    {
        if ($rules->pointsPer <= 0 || (float) $amount <= 0) {
            return 0;
        }

        return (int) floor(((float) $amount / (float) $rules->amountPer) * $rules->pointsPer * max(1.0, $tierMultiplier) * max(1.0, $campaignMultiplier) + 1e-9);
    }

    /** El multiplicador del nivel de la persona (1 sin nivel). */
    public static function tierMultiplier(Contact $contact): float
    {
        $tierId = $contact->getAttribute('tier_id');
        $tier = is_string($tierId) ? LoyaltyTier::query()->whereKey($tierId)->first() : null;

        return $tier?->multiplier() ?? 1.0;
    }

    /**
     * Lo que necesita «Sumar compra en el local» en el panel del chat para la vista previa «Gana N puntos» (la misma
     * cuenta de `points`): null si el programa no está activo o la opción está apagada.
     *
     * @return array{max_amount: string, currency_name: string, currency_singular: string, points_per: int, amount_per: string, multiplier: float}|null
     */
    public static function panel(?LoyaltyProgram $program, Contact $contact, Workspace $workspace): ?array
    {
        $settings = self::of($program);
        if ($program === null || ! $program->isActive() || ! $settings['enabled'] || $settings['max_amount'] === null) {
            return null;
        }
        $rules = $program->rules();
        $campaign = $rules->campaignMultiplier(CarbonImmutable::now(), $workspace->timezone ?: 'America/Bogota');

        return [
            'max_amount' => $settings['max_amount'],
            'currency_name' => $program->currency_name,
            'currency_singular' => PointsName::singular($program),
            'points_per' => $rules->pointsPer,
            'amount_per' => $rules->amountPer,
            'multiplier' => round(max(1.0, self::tierMultiplier($contact)) * max(1.0, $campaign), 4),
        ];
    }

    /** ¿Aún se puede anular? (una suma confirmada de hace menos de `VOID_DAYS` días) */
    public static function voidable(LedgerEntry $credit): bool
    {
        return $credit->reason === self::REASON && $credit->status === 'confirmed' && $credit->created_at !== null
            && $credit->created_at->gt(CarbonImmutable::now()->subDays(self::VOID_DAYS));
    }

    /**
     * El detalle de las compras en el local de una página del libro del contacto: el valor y la nota (de la auditoría,
     * donde quedan con quién la sumó), si ya se anuló y si quien mira la puede anular ahora.
     *
     * @param  iterable<LedgerEntry>  $entries
     * @return array<string, array{amount: string|null, note: string|null, by: string|null, voided: bool, voidable: bool}>
     */
    public static function details(string $workspaceId, iterable $entries, bool $canVoid): array
    {
        $credits = [];
        foreach ($entries as $e) {
            if ($e->kind === 'points' && $e->reason === self::REASON) {
                $credits[$e->id] = $e;
            }
        }
        if ($credits === []) {
            return [];
        }
        $ids = array_map('strval', array_keys($credits));
        $voided = array_flip(LedgerEntry::query()->whereIn('idempotency_key', array_map(fn (string $id) => 'in_store_void:'.$id, $ids))
            ->pluck('ref_id')->map(fn ($id) => (string) $id)->all());
        // La auditoría se escribe en el mismo momento que la suma: la franja de fechas usa el índice (workspace_id, created_at).
        $dates = array_map(fn (LedgerEntry $e) => CarbonImmutable::instance($e->created_at ?? now()), array_values($credits));
        $from = min($dates)->subMinutes(5);
        $to = max($dates)->addMinutes(5);
        $audits = DB::table('audit_logs')->leftJoin('users', 'users.id', '=', 'audit_logs.user_id')
            ->where('audit_logs.workspace_id', $workspaceId)->whereBetween('audit_logs.created_at', [$from, $to])
            ->where('audit_logs.action', 'loyalty.in_store_credited')
            ->where('audit_logs.subject_type', 'LedgerEntry')->whereIn('audit_logs.subject_id', $ids)
            ->get(['audit_logs.subject_id', 'audit_logs.changes', 'users.name'])->keyBy('subject_id');
        $out = [];
        foreach ($credits as $id => $e) {
            $audit = $audits->get($id);
            $changes = $audit !== null && is_string($audit->changes) ? (array) json_decode($audit->changes, true) : [];
            $isVoided = isset($voided[(string) $id]);
            $out[(string) $id] = [
                'amount' => is_string($changes['amount'] ?? null) ? $changes['amount'] : null,
                'note' => is_string($changes['note'] ?? null) ? $changes['note'] : null,
                'by' => $audit !== null && is_string($audit->name) ? $audit->name : null,
                'voided' => $isVoided,
                'voidable' => $canVoid && ! $isVoided && self::voidable($e),
            ];
        }

        return $out;
    }
}
