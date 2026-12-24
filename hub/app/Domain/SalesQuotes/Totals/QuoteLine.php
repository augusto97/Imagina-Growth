<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Totals;

use Brick\Math\BigDecimal;
use InvalidArgumentException;

/**
 * Un renglón de una cotización, con lo que hace falta para sumarlo (0.92.0, docs/diseno/venta-en-el-chat.md §2.1). Los montos van en
 * texto («159900.00»), nunca en `float`. Fuera de rango lanza un error: quien recibe lo que escribió una persona lo valida antes con
 * estos mismos topes.
 */
final readonly class QuoteLine
{
    /** Hasta tres decimales: 2,5 horas o 12,375 m². */
    public const MAX_QUANTITY = '999999.999';

    public const MAX_PRICE = '9999999999.99';

    /** Un porcentaje del renglón, o un valor que se le quita al renglón entero (no a cada unidad). */
    public const DISCOUNTS = ['percent', 'amount'];

    /**
     * @param  string|null  $price  lo que vale cada unidad; null si todavía no tiene precio («falta el precio»), que no es lo mismo que cero («sin costo»)
     * @param  string|null  $discount  null = sin descuento
     * @param  string|null  $taxRate  el impuesto de este renglón si no es el de la cotización («0» = no lleva); null = el de la cotización
     * @param  bool  $optional  el cliente decide en la página si lo quiere
     * @param  bool  $chosen  lo quiere (solo cuenta en los opcionales)
     */
    public function __construct(
        public string $quantity,
        public ?string $price,
        public string $discountType = 'percent',
        public ?string $discount = null,
        public ?string $taxRate = null,
        public bool $optional = false,
        public bool $chosen = false,
    ) {
        self::check('quantity', $quantity, '0.001', self::MAX_QUANTITY, 3);
        self::check('price', $price, '0', self::MAX_PRICE, 2);
        self::check('discount', $discount, '0', $discountType === 'percent' ? '100' : self::MAX_PRICE, 2);
        self::check('tax_rate', $taxRate, '0', '100', 2);
        if (! in_array($discountType, self::DISCOUNTS, true)) {
            throw new InvalidArgumentException("quote line: discount type «{$discountType}»");
        }
    }

    /** Entra en el total: los fijos siempre; los opcionales, si los eligieron. */
    public function counts(): bool
    {
        return ! $this->optional || $this->chosen;
    }

    public function with(bool $chosen): self
    {
        return new self($this->quantity, $this->price, $this->discountType, $this->discount, $this->taxRate, $this->optional, $chosen);
    }

    /** @param int<0, max> $scale */
    public static function check(string $what, ?string $value, string $min, string $max, int $scale): void
    {
        if ($value === null) {
            return;
        }
        if (preg_match('/^\d{1,15}(\.\d+)?$/', $value) !== 1) {
            throw new InvalidArgumentException("quote: {$what} «{$value}»");
        }
        $number = BigDecimal::of($value)->strippedOfTrailingZeros();
        if ($number->isLessThan($min) || $number->isGreaterThan($max) || $number->getScale() > $scale) {
            throw new InvalidArgumentException("quote: {$what} «{$value}» out of range");
        }
    }
}
