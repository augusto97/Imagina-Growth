<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\WithoutCoupon;

use App\Domain\Campaigns\Actions\ReviewCampaign;
use App\Domain\Campaigns\Support\CampaignCoupon;
use App\Domain\Commerce\Coupons\BuyingHabit;
use App\Domain\Commerce\Coupons\BuyingHabits;
use App\Domain\Commerce\Coupons\NeedRule;
use Carbon\CarbonImmutable;

/**
 * Cuántos de los que reciben una campaña compran sin descuento y cuánto se deja de regalar si a ellos les va el mensaje sin cupón (0.94.0).
 * Lo llena la revisión con las personas que sí la reciben (`ReviewCampaign`) y queda en `compliance_check.coupon_split`.
 *
 * - **La cifra** es el descuento de verdad de la campaña sobre lo que esas personas suelen pagar por una compra, si todas compraran una vez.
 *   Por eso es «hasta», se redondea hacia abajo y con menos de `MIN_PRICED` personas no se dice. No lleva IA.
 * - **`cells`** es la misma cuenta por tramos (cuántas compras, qué parte pagó completa, hace cuánto): con ella se ve al instante qué
 *   cambiaría con otra regla (`with`), sin volver a leer las compras. No lleva nada de ninguna persona y no sale a la pantalla.
 */
final class CouponSplit
{
    /** Con menos personas de las que se sabe cuánto suelen pagar, no hay cifra. */
    public const MIN_PRICED = 10;

    /** Se ofrece si son al menos estas personas y al menos una de cada cien. */
    public const MIN_OFFER = 5;

    private readonly BuyingHabits $habits;

    private readonly CarbonImmutable $asOf;

    /** @var array<string, array{0: int, 1: float, 2: int}> por tramo: cuántas personas, el descuento que se les daría y de cuántas se sabe */
    private array $cells = [];

    /** @param array<string, mixed> $coupon las reglas del cupón de la campaña */
    public function __construct(string $workspaceId, private readonly array $coupon, CarbonImmutable $asOf)
    {
        $this->habits = new BuyingHabits($workspaceId);
        $this->asOf = $asOf->startOfSecond(); // el mismo instante que se guarda: con él se arma después la lista
    }

    /** @param list<string> $contactIds quienes reciben la campaña */
    public function add(array $contactIds): void
    {
        $habits = $this->habits->of($contactIds, $this->asOf);
        foreach ($contactIds as $id) {
            $habit = $habits[$id] ?? null;
            $worth = $habit === null ? null : CampaignCoupon::worth($this->coupon, $habit->ticket, $habit->shipping);
            $cell = self::cell($habit);
            [$people, $saving, $priced] = $this->cells[$cell] ?? [0, 0.0, 0];
            $this->cells[$cell] = [$people + 1, $saving + ($worth ?? 0.0), $priced + ($worth === null ? 0 : 1)];
        }
    }

    /**
     * @param  int  $receives  a cuántas personas les llega de verdad: con una muestra o una hora límite no son las mismas que se miraron
     * @return array<string, mixed>
     */
    public function result(NeedRule $rule, int $receives, string $currency, bool $estimated, bool $on): array
    {
        return self::with(['as_of' => $this->asOf->toIso8601String(), 'on' => $on, 'currency' => $currency, 'estimated' => $estimated, 'people' => $receives,
            'cells' => array_map(fn (array $c): array => [$c[0], round($c[1], 2), $c[2]], $this->cells)], $rule);
    }

    /**
     * Las mismas personas con otra regla.
     *
     * @param  array<string, mixed>  $split
     * @return array<string, mixed>
     */
    public static function with(array $split, NeedRule $rule): array
    {
        $counts = [NeedRule::FULL_PRICE => 0] + array_fill_keys(NeedRule::REASONS, 0);
        $saving = 0.0;
        $priced = 0;
        foreach ((array) ($split['cells'] ?? []) as $cell => [$people, $worth, $known]) {
            $reason = self::reason((string) $cell, $rule);
            $counts[$reason] += $people;
            if ($reason === NeedRule::FULL_PRICE) {
                $saving += $worth;
                $priced += $known;
            }
        }
        $checked = array_sum($counts);
        $receives = (int) $split['people'];
        $counts = ReviewCampaign::scale($counts, $receives);
        $plain = $counts[NeedRule::FULL_PRICE];
        unset($counts[NeedRule::FULL_PRICE]);
        $saving = $checked === 0 || $priced < self::MIN_PRICED ? 0.0 : self::rounded($saving * $receives / $checked);

        return [
            'rule' => $rule->toArray(),
            'plain' => $plain,
            'coupon' => array_sum($counts),
            'reasons' => $counts,
            'offer' => $plain >= self::MIN_OFFER && $plain * 100 >= $receives,
            'saving' => $saving > 0 ? $saving : null,
        ] + $split;
    }

    /** Hacia abajo y con dos cifras: «hasta $4.800.000», nunca más de lo que da la cuenta. */
    public static function rounded(float $amount): float
    {
        if ($amount < 1) {
            return round($amount, 2);
        }
        $unit = 10 ** max(0, (int) floor(log10($amount)) - 1);

        return floor($amount / $unit) * $unit;
    }

    /** El tramo de una persona, con los mismos cortes que tienen las opciones de la regla. */
    private static function cell(?BuyingHabit $habit): string
    {
        if ($habit === null) {
            return NeedRule::NEVER;
        }
        $percent = $habit->known > 0 ? $habit->full * 100 / $habit->known : 0;
        $share = match (true) {
            $percent >= 100 => 100,
            $percent >= 80 => 80,
            $percent > 50 => 51,
            default => 50,
        };
        $days = 0;
        foreach (NeedRule::DAYS as $limit) {
            if ($habit->days <= $limit) {
                $days = $limit;
                break;
            }
        }

        return min(max(NeedRule::MIN_ORDERS), $habit->known).'|'.$share.'|'.($days === 0 ? max(NeedRule::DAYS) + 1 : $days);
    }

    private static function reason(string $cell, NeedRule $rule): string
    {
        if ($cell === NeedRule::NEVER) {
            return NeedRule::NEVER;
        }
        [$known, $share, $days] = array_map(intval(...), explode('|', $cell));

        return $rule->decide($known, $share, $days);
    }
}
