<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Insights\Support;

use App\Domain\Intelligence\Insights\Money;
use App\Domain\Intelligence\Models\Insight;
use App\Domain\Messaging\Calls\Support\CallingRequirements;
use App\Domain\Services\Leads\Support\LeadFacts;
use Illuminate\Support\Str;

/**
 * Los datos de una recomendación como los lee una persona (0.84.0): sin las claves que solo usa el hub y con los valores
 * en palabras («Celular», «En pausa», «Meta Ads»). Son los que reciben la pantalla, la IA y el servidor MCP. El nombre de
 * cada dato está en `insights.facts` de la SPA: `insightsOf` (tests/Feature/Insights) falla si un detector guarda uno sin
 * nombre, y la SPA no muestra el que no lo tenga.
 */
final class InsightFacts
{
    /** Lo que solo usa el hub, por detector (`*`: en todos). `days_left` del calendario: el número guardado envejece. */
    private const INTERNAL = [
        '*' => ['magnitude', 'timezone'],
        'commercial_moment' => ['moment', 'days_left', 'template_key', 'audience', 'for'],
        'conversion_drop' => ['z', 'p_value'],
        'data_drift' => ['ok'],
        'payment_method' => ['payment_method', 'z', 'p_value'],
    ];

    /** De qué grupo de `lang/es/insight.php` sale el nombre de cada valor. */
    private const NAMES = [
        'channel' => 'channel', 'best_channel' => 'channel', 'worst_channel' => 'channel', 'volume_source' => 'channel', 'best_source' => 'channel',
        'platform' => 'platform', 'quality_rating' => 'quality', 'metric' => 'step', 'dimension' => 'dimension', 'stock_status' => 'stock', 'change' => 'site_change',
        'abandoned_cart_flow' => 'flow', 'second_purchase_flow' => 'flow', 'flow_status' => 'flow',
    ];

    /** @return array<string, mixed> */
    public static function of(Insight $insight): array
    {
        $internal = [...self::INTERNAL['*'], ...(self::INTERNAL[(string) $insight->detector_key] ?? [])];
        $facts = self::named((array) $insight->facts, $internal);

        return array_filter($facts, fn (mixed $value) => $value !== null);
    }

    /**
     * @param  array<array-key, mixed>  $facts
     * @param  list<string>  $internal
     * @return array<array-key, mixed>
     */
    private static function named(array $facts, array $internal): array
    {
        $dimension = $facts['dimension'] ?? null;
        $out = [];
        foreach ($facts as $key => $value) {
            // «Todo el sitio» no tiene un «cuál».
            if (in_array($key, $internal, true) || ($key === 'value' && $dimension === 'all')) {
                continue;
            }
            $out[$key] = match (true) {
                is_array($value) => self::named($value, $internal),
                ! is_string($key) || ! is_string($value) || $value === '' => $value,
                $key === 'value' => $dimension === 'device' ? self::name('device', $value) : $value,
                $key === 'messaging_limit_tier' => self::limit($value),
                isset(self::NAMES[$key]) => self::name(self::NAMES[$key], $value),
                default => $value,
            };
        }

        return $out;
    }

    /** El valor en palabras y con mayúscula, o como viene si no lo conocemos. */
    private static function name(string $group, string $value): string
    {
        $key = "insight.{$group}.{$value}";
        $text = __($key);
        if (is_string($text) && $text !== $key) {
            return Str::ucfirst($text);
        }
        // Los canales que solo tienen los posibles clientes (el chat de la web, la página de reservas…).
        $lead = $group === 'channel' ? LeadFacts::channelLabel($value) : null;

        return $lead === null || $lead === $value ? $value : Str::ucfirst($lead);
    }

    /** El límite de mensajes de Meta (`TIER_2K`) en personas al día. */
    private static function limit(string $tier): string
    {
        $limit = CallingRequirements::limitOf($tier);

        return match (true) {
            $limit === null => $tier,
            $limit === PHP_INT_MAX => __('Sin límite'),
            default => __(':n personas al día', ['n' => Money::number($limit)]),
        };
    }
}
