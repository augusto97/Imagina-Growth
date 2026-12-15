<?php

declare(strict_types=1);

namespace App\Domain\Referrals\Support;

use App\Domain\Commerce\Support\DiscountText;
use App\Domain\Referrals\Models\Affiliate;
use App\Support\Money\Decimal;
use Illuminate\Support\Facades\DB;

/**
 * Código de un solo uso por clic para afiliados (0.56.0, modulos.md M14): **la** lectura del ajuste
 * `affiliates.unique_codes` (`{enabled, kind, amount, expires_in_days}`, apagado por defecto), los topes del endpoint
 * público `POST /p/{clave}/affiliate/code` y los conteos de códigos entregados y usados (nunca la lista de códigos).
 */
final class UniqueCodes
{
    public const KINDS = ['percent', 'fixed_cart', 'free_shipping'];

    /** `coupons_issued.source_type` de los códigos únicos (con `source_id` = el afiliado). No es una fuente de mensajes. */
    public const SOURCE_TYPE = 'affiliate';

    public const DEFAULT_DAYS = 7;

    public const MAX_DAYS = 60;

    /** Códigos nuevos por IP (con hash) cada hora. Devolver el mismo código al mismo navegador no cuenta. */
    public const PER_IP_PER_HOUR = 10;

    /** Códigos nuevos por afiliado al día. */
    public const PER_AFFILIATE_PER_DAY = 500;

    /** Códigos nuevos por sitio cada minuto (cada uno es un `coupon.create` hacia la tienda). */
    public const PER_SITE_PER_MINUTE = 60;

    /**
     * El ajuste ya normalizado.
     *
     * @return array{enabled: bool, kind: string, amount: string, expires_in_days: int}
     */
    public static function of(Affiliate $affiliate): array
    {
        return self::normalize((array) ($affiliate->unique_codes ?? []));
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array{enabled: bool, kind: string, amount: string, expires_in_days: int}
     */
    public static function normalize(array $raw): array
    {
        $kind = in_array($raw['kind'] ?? null, self::KINDS, true) ? (string) $raw['kind'] : 'percent';
        $amount = $kind === 'free_shipping' || ! is_numeric($raw['amount'] ?? null) ? '0.00' : Decimal::of((string) $raw['amount']);
        if ($kind === 'percent' && (float) $amount > 100) {
            $amount = '100.00';
        }

        return [
            'enabled' => (bool) ($raw['enabled'] ?? false) && ($kind === 'free_shipping' || (float) $amount > 0),
            'kind' => $kind,
            'amount' => $kind === 'free_shipping' ? '0.00' : ((float) $amount > 0 ? $amount : '10.00'),
            'expires_in_days' => max(1, min(self::MAX_DAYS, (int) ($raw['expires_in_days'] ?? self::DEFAULT_DAYS))),
        ];
    }

    public static function enabled(Affiliate $affiliate): bool
    {
        return $affiliate->status === 'active' && self::of($affiliate)['enabled'];
    }

    /** ¿Algún afiliado activo da códigos únicos? (`affiliate_codes` de `/v1/s/config`). Debe correr en el espacio de trabajo. */
    public static function anyEnabled(): bool
    {
        return Affiliate::query()->where('status', 'active')->whereNotNull('unique_codes')->limit(1000)->get(['id', 'status', 'unique_codes'])
            ->contains(fn (Affiliate $a) => self::enabled($a));
    }

    /** «10 % de descuento». */
    public static function label(string $kind, string $amount, string $currency, string $locale = 'es-CO'): string
    {
        return DiscountText::describe($kind, $amount, $currency, $locale);
    }

    /** El nombre de pila del afiliado («Ana»), lo único suyo que ve el visitante. */
    public static function firstName(Affiliate $affiliate): string
    {
        return mb_substr(explode(' ', trim($affiliate->name))[0], 0, 40);
    }

    /** El hash del `anonymous_id` del navegador (nunca se guarda en claro). */
    public static function visitorHash(string $anonymousId): string
    {
        return hash_hmac('sha256', 'aff-visitor:'.$anonymousId, (string) config('app.key'));
    }

    /**
     * Códigos únicos entregados y usados por afiliado: de esos afiliados (null = todos) y, con `$between`, solo los
     * entregados en el rango. Un código «entregado» es uno que la tienda creó (no los que fallaron).
     *
     * @param  list<string>|null  $affiliateIds
     * @param  array{0: \DateTimeInterface, 1: \DateTimeInterface}|null  $between
     * @return array<string, array{issued: int, used: int}>
     */
    public static function counts(string $workspaceId, ?array $affiliateIds, ?array $between = null): array
    {
        if ($affiliateIds === []) {
            return [];
        }
        $query = DB::table('coupons_issued')->where('workspace_id', $workspaceId)->where('source_type', self::SOURCE_TYPE);
        if ($affiliateIds !== null) {
            $query->whereIn('source_id', $affiliateIds);
        }
        if ($between !== null) {
            $query->whereBetween('created_at', $between);
        }
        $rows = $query->groupBy('source_id')
            ->selectRaw("source_id, SUM(CASE WHEN status IN ('active', 'redeemed', 'expired', 'disabled') THEN 1 ELSE 0 END) AS issued, SUM(CASE WHEN redeemed_at IS NOT NULL OR status = 'redeemed' THEN 1 ELSE 0 END) AS used")
            ->get();
        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row->source_id] = ['issued' => (int) $row->issued, 'used' => (int) $row->used];
        }

        return $out;
    }
}
