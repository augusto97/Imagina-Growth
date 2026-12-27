<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Coupons;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * **La** regla de quién necesita un cupón para comprar (0.94.0, docs/diseno/reglas-y-ritmo.md §6). La usan la revisión y el envío de una
 * campaña y el paso «Dar un cupón» de una automatización; está escrita en la pantalla y se puede cambiar:
 *
 * - **Compra sin descuento** quien pagó completas más de la mitad de sus compras (`share`: 50, 80 o 100 %), con al menos `minOrders`
 *   compras que lo digan, y compró en los últimos `days` días.
 * - **Necesita el empujón** quien nunca ha comprado, quien se está yendo (pasaron más días de los que suele tardar) y quien casi siempre
 *   compró con descuento. De quien no se sabe todavía tampoco se arriesga la venta: también lleva cupón.
 *
 * Es una cuenta sobre sus compras (`BuyingHabits`), sin IA: con los mismos datos siempre da lo mismo.
 */
final readonly class NeedRule
{
    /** «Más de la mitad», «casi siempre» (8 de cada 10) y «siempre». */
    public const SHARES = [50, 80, 100];

    public const MIN_ORDERS = [1, 2, 3];

    public const DAYS = [30, 60, 90, 120, 180, 365];

    public const FULL_PRICE = 'full_price';

    public const NEVER = 'never';

    public const LEAVING = 'leaving';

    public const DISCOUNT = 'discount';

    public const UNKNOWN = 'unknown';

    /** Por qué alguien lleva el cupón, en el orden en que se revisa. */
    public const REASONS = [self::NEVER, self::LEAVING, self::DISCOUNT, self::UNKNOWN];

    public function __construct(public int $share = 50, public int $minOrders = 2, public int $days = 180) {}

    /** La regla de siempre para este negocio: «se está yendo» es el doble de lo que sus clientes suelen tardar entre una compra y otra. */
    public static function forWorkspace(string $workspaceId): self
    {
        return new self(days: Cache::remember("ws:{$workspaceId}:commerce:usual-days", 3600, function () use ($workspaceId): int {
            $gaps = DB::table('contacts')->where('workspace_id', $workspaceId)->whereNotNull('avg_days_between_orders');
            $n = (clone $gaps)->count();
            $median = $n === 0 ? 90.0 : (float) (clone $gaps)->orderBy('avg_days_between_orders')->offset(intdiv($n, 2))->limit(1)->value('avg_days_between_orders');

            return self::nearest((int) round($median * 2), self::DAYS);
        }));
    }

    /**
     * La que se eligió; lo que falte o no sirva, de la de siempre.
     *
     * @param  array<string, mixed>|null  $raw
     */
    public static function from(?array $raw, string $workspaceId): self
    {
        $pick = fn (string $key, array $options): ?int => is_int($raw[$key] ?? null) && in_array($raw[$key], $options, true) ? $raw[$key] : null;
        [$share, $orders, $days] = [$pick('share', self::SHARES), $pick('min_orders', self::MIN_ORDERS), $pick('days', self::DAYS)];
        if ($share !== null && $orders !== null && $days !== null) {
            return new self($share, $orders, $days);
        }
        $usual = self::forWorkspace($workspaceId);

        return new self($share ?? $usual->share, $orders ?? $usual->minOrders, $days ?? $usual->days);
    }

    /** ¿Es una regla completa y con las opciones que hay? */
    public static function valid(mixed $raw): bool
    {
        return is_array($raw) && in_array($raw['share'] ?? null, self::SHARES, true) && in_array($raw['min_orders'] ?? null, self::MIN_ORDERS, true)
            && in_array($raw['days'] ?? null, self::DAYS, true);
    }

    /** @return array{share: int, min_orders: int, days: int} */
    public function toArray(): array
    {
        return ['share' => $this->share, 'min_orders' => $this->minOrders, 'days' => $this->days];
    }

    /** `FULL_PRICE` si compra sin descuento; si no, por qué lleva el cupón (`REASONS`). */
    public function reason(?BuyingHabit $habit): string
    {
        return $habit === null ? self::NEVER : $this->decide($habit->known, $habit->known > 0 ? $habit->full * 100 / $habit->known : 0, $habit->days);
    }

    /** Lo mismo con las tres cosas que se miran: de cuántas compras se sabe, qué porcentaje pagó completas y hace cuántos días fue la última. */
    public function decide(int $known, float $percent, int $days): string
    {
        return match (true) {
            $days > $this->days => self::LEAVING,
            $known > 0 && ! $this->reaches($percent) => self::DISCOUNT,
            $known < $this->minOrders => self::UNKNOWN,
            default => self::FULL_PRICE,
        };
    }

    public function buysAtFullPrice(?BuyingHabit $habit): bool
    {
        return $this->reason($habit) === self::FULL_PRICE;
    }

    /** ¿Ese porcentaje de compras completas alcanza? 50 es «más de la mitad»; 80 y 100, desde ahí. */
    public function reaches(float $percent): bool
    {
        return $this->share === 50 ? $percent > 50 : $percent >= $this->share;
    }

    /** @param  non-empty-list<int>  $options */
    private static function nearest(int $value, array $options): int
    {
        $best = $options[0];
        foreach ($options as $option) {
            $best = abs($option - $value) < abs($best - $value) ? $option : $best;
        }

        return $best;
    }
}
