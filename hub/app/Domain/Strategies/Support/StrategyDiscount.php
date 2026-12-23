<?php

declare(strict_types=1);

namespace App\Domain\Strategies\Support;

use App\Domain\Intelligence\Ai\Copilot\Support\Fmt;
use App\Domain\Strategies\Blocks\GivesDiscount;

/**
 * El cupón de una estrategia, dicho en palabras (0.84.0, revisión N6): «un cupón del 10 %», «un cupón de $20.000» o «un cupón de envío
 * gratis». Lo muestran la hoja de la estrategia, el asistente, Predicciones y las recomendaciones antes de prenderla.
 */
final class StrategyDiscount
{
    /** @return array{percent: int|null, label: string, expires_in_days: int, removable: bool, editable: bool, to: string|null}|null */
    public static function of(StrategyDefinition $definition, StrategyContext $ctx): ?array
    {
        $primary = $definition->primary();

        return $primary instanceof GivesDiscount ? $primary->discount($ctx) : null;
    }

    /**
     * El recomendado, que todavía se puede cambiar.
     *
     * @return array{percent: int|null, label: string, expires_in_days: int, removable: bool, editable: bool, to: string|null}
     */
    public static function recommended(int $percent, int $days, bool $removable): array
    {
        return ['percent' => $percent, 'label' => self::label(['kind' => 'percent', 'amount' => $percent], ''), 'expires_in_days' => $days, 'removable' => $removable, 'editable' => true, 'to' => null];
    }

    /**
     * El que ya tiene una automatización o un formulario que existe: se cambia allí (`to`).
     *
     * @param  array<string, mixed>  $coupon  `{kind, amount, expires_in_days}`
     * @return array{percent: int|null, label: string, expires_in_days: int, removable: bool, editable: bool, to: string|null}
     */
    public static function existing(array $coupon, StrategyContext $ctx, string $to): array
    {
        $amount = (float) ($coupon['amount'] ?? 0);

        return [
            'percent' => ($coupon['kind'] ?? 'percent') === 'percent' && $amount === floor($amount) ? (int) $amount : null,
            'label' => self::label($coupon, (string) ($ctx->workspace->currency ?: 'COP')),
            'expires_in_days' => max(1, (int) ($coupon['expires_in_days'] ?? 7)),
            'removable' => false, 'editable' => false, 'to' => $to,
        ];
    }

    /** @param  array<string, mixed>  $coupon */
    private static function label(array $coupon, string $currency): string
    {
        $amount = (float) ($coupon['amount'] ?? 0);

        return match ($coupon['kind'] ?? 'percent') {
            'percent' => __('strategies.discount.percent', ['percent' => rtrim(rtrim(number_format($amount, 2, ',', ''), '0'), ',')]),
            'free_shipping' => __('strategies.discount.free_shipping'),
            default => __('strategies.discount.amount', ['amount' => Fmt::money($amount, $currency)]),
        };
    }
}
