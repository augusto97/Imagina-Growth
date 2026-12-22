<?php

declare(strict_types=1);

namespace App\Domain\Loyalty\Support;

use App\Domain\Loyalty\Models\LoyaltyProgram;
use App\Domain\Loyalty\Models\LoyaltyReward;
use App\Domain\Loyalty\Models\LoyaltyTier;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * La página explicativa del programa, generada sola con sus reglas (modulos.md
 * M13): cómo ganar, cómo canjear, niveles, saldo y condiciones. La muestra el
 * plugin (`GET /p/{key}/program`) y la vista previa del panel.
 */
final class ProgramExplainer
{
    /**
     * @param  Collection<int, LoyaltyTier>  $tiers
     * @param  Collection<int, LoyaltyReward>  $rewards
     * @return array{title: string, intro: string, sections: list<array{key: string, title: string, items: list<string>}>}
     */
    public static function build(LoyaltyProgram $program, Collection $tiers, Collection $rewards, Workspace $workspace): array
    {
        $rules = $program->rules();
        $currency = $workspace->currency;
        $locale = $workspace->locale ?: 'es-CO';
        $name = $program->currency_name;
        $money = fn (string|float $v) => MoneyText::format($v, $currency, $locale);
        $pts = fn (int $p) => MoneyText::points($p, $locale);
        // «1 punto» y no «1 Puntos» (0.59.0).
        $unit = fn (int $p) => PointsName::of($program, $p);

        $earn = self::earn($program, $workspace);

        $redeem = [];
        foreach ($rewards->where('status', 'active')->sortBy('points_cost') as $reward) {
            $redeem[] = __(':points :name → :reward', ['points' => $pts($reward->points_cost), 'name' => $unit((int) $reward->points_cost), 'reward' => $reward->name]);
        }

        $levels = [];
        foreach ($tiers->sortBy('rank') as $tier) {
            $threshold = match ($tier->threshold_type) {
                'spend_12m' => __('compras por :amount en 12 meses', ['amount' => $money((string) $tier->threshold)]),
                'points_12m' => __(':points :name ganados en 12 meses', ['points' => $pts((int) $tier->threshold), 'name' => $unit((int) $tier->threshold)]),
                default => __(':n pedidos en 12 meses', ['n' => (int) $tier->threshold]),
            };
            $benefits = self::benefits($tier);
            $levels[] = (float) $tier->threshold > 0
                ? __(':tier: desde :threshold.', ['tier' => $tier->name, 'threshold' => $threshold]).($benefits !== [] ? ' '.implode(' · ', $benefits) : '')
                : $tier->name.($benefits !== [] ? ': '.implode(' · ', $benefits) : '');
        }

        $conditions = [];
        if ($rules->pendingDays > 0) {
            $conditions[] = __('Los :name de una compra se confirman :days días después de recibir tu pedido (periodo de devolución). Si devuelves la compra, se descuentan.', ['name' => $name, 'days' => $rules->pendingDays]);
        }
        $conditions[] = $rules->expiryMonths > 0
            ? __('Tus :name vencen :months meses después de ganados. Te avisaremos antes.', ['name' => $name, 'months' => $rules->expiryMonths])
            : __('Tus :name no vencen.', ['name' => $name]);
        $cheapest = $rewards->where('status', 'active')->min('points_cost');
        if ($cheapest !== null && $rules->minRedeemPoints > (int) $cheapest) {
            $conditions[] = __('Puedes canjear cuando tengas :points :name o más.', ['points' => $pts($rules->minRedeemPoints), 'name' => $unit($rules->minRedeemPoints)]);
        }
        $conditions[] = __('Cada canje te da un cupón de un solo uso para tu próxima compra.');

        $wallet = [];
        if ((float) $rules->cashbackPct > 0) {
            $wallet[] = __('Recibe el :pct% de tus compras como saldo a favor.', ['pct' => rtrim(rtrim($rules->cashbackPct, '0'), '.')]);
        }
        $wallet[] = __('Usa tu saldo a favor en el checkout con el botón «Usar saldo».');

        $sections = array_values(array_filter([
            ['key' => 'earn', 'title' => __('Cómo ganar :name', ['name' => $name]), 'items' => $earn],
            ['key' => 'redeem', 'title' => __('Cómo usar tus :name', ['name' => $name]), 'items' => $redeem],
            ['key' => 'tiers', 'title' => __('Niveles'), 'items' => $levels],
            ['key' => 'wallet', 'title' => __('Saldo a favor'), 'items' => $wallet],
            ['key' => 'conditions', 'title' => __('Condiciones'), 'items' => $conditions],
        ], fn (array $s) => $s['items'] !== []));

        return [
            'title' => __('Programa :name', ['name' => $name]),
            'intro' => __('Cada compra en :store te da :name que puedes cambiar por descuentos y regalos.', ['store' => $workspace->name, 'name' => $name]),
            'sections' => $sections,
        ];
    }

    /**
     * Las formas de ganar en frases (la sección «Cómo ganar»; «Mis recompensas» la muestra también, W6).
     *
     * @return list<string>
     */
    public static function earn(LoyaltyProgram $program, Workspace $workspace): array
    {
        $rules = $program->rules();
        $locale = $workspace->locale ?: 'es-CO';
        $money = fn (string|float $v) => MoneyText::format($v, $workspace->currency, $locale);
        $pts = fn (int $p) => MoneyText::points($p, $locale);
        $unit = fn (int $p) => PointsName::of($program, $p);

        $earn = [];
        if ($rules->pointsPer > 0) {
            $earn[] = __('Gana :points :name por cada :amount en tus compras.', ['points' => $pts($rules->pointsPer), 'name' => $unit($rules->pointsPer), 'amount' => $money($rules->amountPer)]);
        }
        $labels = [
            'signup' => __('Crea tu cuenta: :points :name.'),
            'birthday' => __('En tu cumpleaños: :points :name de regalo.'),
            'review' => __('Deja una reseña: :points :name.'),
            'review_media' => __('Reseña con foto o video: :points :name.'),
            'profile' => __('Completa tu perfil: :points :name.'),
        ];
        foreach ($labels as $reason => $text) {
            if ($rules->fixedPoints($reason) > 0) {
                $earn[] = strtr($text, [':points' => $pts($rules->fixedPoints($reason)), ':name' => $unit($rules->fixedPoints($reason))]);
            }
        }
        // Las que siguen en pie o vienen (0.78.0): una que ya terminó le promete al cliente puntos que no va a recibir.
        $today = CarbonImmutable::now($workspace->timezone ?: 'America/Bogota')->toDateString();
        $day = fn (string $date): string => CarbonImmutable::parse($date)->isoFormat('D [de] MMMM');
        foreach ($rules->campaigns as $c) {
            if ($c['ends_on'] < $today) {
                continue;
            }
            $campaign = ['name' => $c['name'] !== '' ? $c['name'] : __('Puntos extra'), 'm' => rtrim(rtrim(number_format($c['multiplier'], 2, ',', ''), '0'), ','), 'from' => $day($c['starts_on']), 'to' => $day($c['ends_on'])];
            $earn[] = $c['starts_on'] === $c['ends_on'] ? __(':name: puntos x:m solo el :from.', $campaign) : __(':name: puntos x:m del :from al :to.', $campaign);
        }

        return $earn;
    }

    /**
     * «Te faltan $50.000 en compras para llegar a Plata.» (0.81.0), también para quien no tiene nivel todavía.
     *
     * @param  array<string, mixed>  $tier  el avance de `MemberStatus::tierProgress`
     */
    public static function missing(array $tier, LoyaltyProgram $program, Workspace $workspace): ?string
    {
        if (! is_string($tier['next_name'] ?? null)) {
            return null;
        }
        $left = max(0.0, (float) $tier['next_threshold'] - (float) $tier['value']);
        $locale = $workspace->locale ?: 'es-CO';
        $n = (int) ceil($left);
        if ($n < 1) {
            return null; // ya llegó: el nivel cambia en la siguiente revisión
        }

        return match ($tier['next_threshold_type']) {
            'spend_12m' => __('Te faltan :amount en compras para llegar a :tier.', ['amount' => MoneyText::format($left, $workspace->currency, $locale), 'tier' => $tier['next_name']]),
            'points_12m' => $n === 1
                ? __('Te falta 1 :name para llegar a :tier.', ['name' => PointsName::of($program, 1), 'tier' => $tier['next_name']])
                : __('Te faltan :points :name para llegar a :tier.', ['points' => MoneyText::points($n, $locale), 'name' => PointsName::of($program, $n), 'tier' => $tier['next_name']]),
            default => $n === 1
                ? __('Te falta 1 pedido para llegar a :tier.', ['tier' => $tier['next_name']])
                : __('Te faltan :n pedidos para llegar a :tier.', ['n' => $n, 'tier' => $tier['next_name']]),
        };
    }

    /** @return list<string> beneficios de un nivel en texto */
    public static function benefits(LoyaltyTier $tier): array
    {
        $b = (array) ($tier->benefits ?? []);
        $out = [];
        if ($tier->multiplier() > 1) {
            $out[] = __(':m veces los puntos', ['m' => rtrim(rtrim(number_format($tier->multiplier(), 2, ',', ''), '0'), ',')]);
        }
        if (! empty($b['free_shipping'])) {
            $out[] = __('Envío gratis');
        }
        if (! empty($b['early_access'])) {
            $out[] = __('Acceso anticipado a lanzamientos y ofertas');
        }
        if ($tier->wc_role !== null && $tier->wc_role !== '') {
            $out[] = __('Precios especiales');
        }
        if (isset($b['gifts']) && is_string($b['gifts']) && trim($b['gifts']) !== '') {
            $out[] = mb_substr(trim($b['gifts']), 0, 120);
        }

        return $out;
    }
}
