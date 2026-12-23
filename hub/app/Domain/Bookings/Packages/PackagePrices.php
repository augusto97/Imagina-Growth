<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Packages;

use App\Domain\Bookings\Models\BookingPackage;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Models\PackagePurchase;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\Decimal;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Las cuentas de dinero de un paquete (0.83.0, docs/diseno/paquetes-sesiones.md §2 y §6.2): lo que sale cada sesión, lo que se ahorra
 * y lo que se devuelve. Siempre hacia abajo a la unidad de la moneda: nunca se promete un ahorro ni una devolución de más.
 */
final class PackagePrices
{
    /** Monedas que se cobran sin decimales. */
    private const WHOLE = ['COP', 'CLP'];

    /** Lo que sale cada sesión: «45000.00». */
    public static function perSession(string $price, int $sessions, string $currency): string
    {
        return self::down(BigDecimal::of(Decimal::of($price))->dividedBy(max(1, $sessions), 6, RoundingMode::Down), $currency);
    }

    /**
     * Lo que se ahorra en cada sesión frente a agendarla suelta, con el servicio más barato del paquete; null si alguno no
     * tiene precio o no hay ahorro.
     *
     * @param  list<BookingService>  $services  los del paquete
     */
    public static function savings(BookingPackage $package, array $services, string $currency): ?string
    {
        $prices = array_map(fn (BookingService $s): float => (float) $s->price, $services);
        if ($prices === [] || min($prices) <= 0) {
            return null;
        }
        $saved = BigDecimal::of(Decimal::of((string) min($prices)))->minus(self::perSession($package->price, $package->sessions, $currency));

        return $saved->isPositive() ? self::down($saved, $currency) : null;
    }

    /** Lo que el negocio todavía tiene de esa compra: es lo más que puede devolver. */
    public static function kept(PackagePurchase $p): string
    {
        if (in_array($p->status, ['pending', 'refunded'], true)) {
            return '0.00';
        }
        $link = self::link($p);

        return match (true) {
            $link === null => $p->counts ? '0.00' : Decimal::of($p->price),
            $link->status === 'paid' => Decimal::of((string) $link->paid_amount),
            default => '0.00',
        };
    }

    /** Lo que ya se devolvió a medias de esa compra (0.84.0): lo avisó la pasarela y el paquete sigue activo. */
    public static function returned(PackagePurchase $p): string
    {
        return Decimal::of(self::link($p)->refunded_amount ?? '0');
    }

    /** Lo que se propone devolver: lo no usado (precio ÷ sesiones × disponibles) menos lo que ya se devolvió, sin pasar de lo que pagó. */
    public static function refund(PackagePurchase $p): string
    {
        $unused = self::down(BigDecimal::of(Decimal::of($p->price))->multipliedBy($p->remaining)->dividedBy(max(1, $p->sessions), 6, RoundingMode::Down), $p->currency);
        $kept = self::kept($p);
        $left = Decimal::sub($unused, self::returned($p));

        return match (true) {
            (float) $left <= 0 => '0.00', (float) $left > (float) $kept => $kept, default => $left,
        };
    }

    private static function link(PackagePurchase $p): ?PaymentLink
    {
        return $p->payment_link_id !== null ? PaymentLink::query()->find($p->payment_link_id) : null;
    }

    public static function currency(Workspace $ws): string
    {
        return strtoupper((string) ($ws->currency ?: 'COP'));
    }

    private static function down(BigDecimal $amount, string $currency): string
    {
        return Decimal::of((string) $amount->toScale(in_array(strtoupper($currency), self::WHOLE, true) ? 0 : 2, RoundingMode::Down));
    }
}
