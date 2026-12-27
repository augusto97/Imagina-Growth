<?php

declare(strict_types=1);

namespace App\Domain\BankNotices\Reading;

use App\Support\Money\Decimal;

/**
 * Un valor como lo escribe un banco (0.96.0): `1.250.000,00` y `1'250.000` en Colombia, `1,250,000.00` en México, `1.250,50` en Venezuela, o sin
 * separar. **Nunca se adivina:** `1.250` puede ser mil doscientos cincuenta o uno con veinticinco, y salen las dos lecturas para que lo diga una
 * persona. Después manda lo que se dijo la primera vez (`$style`).
 */
final readonly class NoticeAmount
{
    /** Cómo nombran su moneda: la que dice cada marca; null, la del negocio. */
    private const CURRENCIES = [
        '$' => null, 'pesos' => null, 'peso' => null, 'cop' => 'COP', 'col' => 'COP', 'mxn' => 'MXN', 'mx' => 'MXN', 'mn' => 'MXN', 'usd' => 'USD', 'us' => 'USD', 'dolares' => 'USD', 'dolar' => 'USD',
        'bs' => 'VES', 'bss' => 'VES', 'ves' => 'VES', 'ved' => 'VES', 'bolivares' => 'VES', 'bolivar' => 'VES',
    ];

    private const MAX = 999_999_999_999.0;

    /**
     * @param  string  $value  con dos decimales, listo para comparar
     * @param  string|null  $thousands  lo que separa los miles; null si no se sabe
     * @param  string|null  $decimal  lo que separa los decimales; null si no se sabe
     * @param  bool  $doubtful  se puede leer de otra forma: `1.250`
     */
    private function __construct(public string $value, public ?string $thousands, public ?string $decimal, public bool $doubtful = false) {}

    /**
     * De cuántas formas se puede leer.
     *
     * @param  array{thousands: string|null, decimal: string|null}|null  $style  cómo los escribe ese banco, si ya se sabe
     * @return list<self> ninguna si no es un valor; dos si no se puede saber
     */
    public static function readings(string $raw, ?array $style = null): array
    {
        $raw = str_replace('’', "'", trim($raw));
        $loose = str_contains($raw, "'"); // el apóstrofo de los millones: siempre separa miles
        if ($loose && preg_match("/'(?!\d{3}(?:\D|$))/", $raw) === 1) {
            return [];
        }
        $raw = str_replace("'", '', $raw);
        if (preg_match('/^\d{1,15}(?:[.,]\d+)*$/', $raw) !== 1) {
            return [];
        }
        $dots = substr_count($raw, '.');
        $commas = substr_count($raw, ',');
        $all = match (true) {
            $dots === 0 && $commas === 0 => [self::make($raw, null, null)],
            $dots > 0 && $commas > 0 => strrpos($raw, '.') > strrpos($raw, ',') ? [self::both($raw, ',', '.', $loose)] : [self::both($raw, '.', ',', $loose)],
            $dots + $commas > 1 => [self::grouped($raw, $dots > 0 ? '.' : ',', $loose)],
            default => self::once($raw, $dots > 0 ? '.' : ',', $loose),
        };

        return array_values(array_filter($all, fn (?self $r): bool => $r !== null && $r->fits($style)));
    }

    /**
     * La moneda de un valor, por las marcas que tiene al lado.
     *
     * @param  list<string>  $marks
     * @return string|null null: se contradicen
     */
    public static function currency(array $marks, string $own): ?string
    {
        $named = array_values(array_unique(array_filter(array_map(fn (string $m): ?string => self::CURRENCIES[$m] ?? null, $marks))));
        if (count($named) > 1) {
            return null;
        }

        // En Venezuela «$» son dólares.
        return $named[0] ?? ($own === 'VES' && in_array('$', $marks, true) ? 'USD' : $own);
    }

    public static function isCurrency(string $fold): bool
    {
        return array_key_exists($fold, self::CURRENCIES);
    }

    /** @return array{thousands: string|null, decimal: string|null} */
    public function style(): array
    {
        return ['thousands' => $this->thousands, 'decimal' => $this->decimal];
    }

    /** @param array{thousands: string|null, decimal: string|null}|null $style */
    private function fits(?array $style): bool
    {
        if ($style === null) {
            return true;
        }
        [$t, $d] = [$style['thousands'] ?? null, $style['decimal'] ?? null];
        if ($this->doubtful) {
            // Con tres números detrás solo son miles, y solo si ya se sabe cómo escribe ese banco. Nadie paga con milésimas.
            return $this->thousands !== null && ($t !== null ? $this->thousands === $t : $d !== null && $this->thousands !== $d);
        }

        return ($this->thousands === null || ($t !== null ? $this->thousands === $t : $this->thousands !== $d))
            && ($this->decimal === null || ($d !== null ? $this->decimal === $d : $this->decimal !== $t));
    }

    private static function make(string $number, ?string $thousands, ?string $decimal, bool $doubtful = false): ?self
    {
        $value = Decimal::of($number);

        return (float) $value > 0 && (float) $value <= self::MAX ? new self($value, $thousands, $decimal, $doubtful) : null;
    }

    /**
     * @param  non-empty-string  $thousands
     * @param  non-empty-string  $decimal
     */
    private static function both(string $raw, string $thousands, string $decimal, bool $loose): ?self
    {
        [$whole, $cents] = explode($decimal, $raw, 2);

        return preg_match('/^\d{1,2}$/', $cents) === 1 && self::isGrouped($whole, $thousands, $loose) ? self::make(str_replace($thousands, '', $whole).'.'.$cents, $thousands, $decimal) : null;
    }

    private static function grouped(string $raw, string $thousands, bool $loose): ?self
    {
        return self::isGrouped($raw, $thousands, $loose) ? self::make(str_replace($thousands, '', $raw), $thousands, null) : null;
    }

    /**
     * Un solo separador: con tres números detrás pueden ser miles o decimales.
     *
     * @param  non-empty-string  $sign
     * @return list<self|null>
     */
    private static function once(string $raw, string $sign, bool $loose): array
    {
        [$whole, $rest] = explode($sign, $raw);

        return match (true) {
            strlen($rest) <= 2 => [self::make($whole.'.'.$rest, null, $sign)],
            $loose => [self::grouped($raw, $sign, true)],
            strlen($rest) === 3 && self::isGrouped($raw, $sign, false) => [self::make($whole.$rest, $sign, null, true), self::make($whole.'.'.$rest, null, $sign, true)],
            default => [],
        };
    }

    private static function isGrouped(string $whole, string $sign, bool $loose): bool
    {
        return preg_match('/^(?:'.($loose ? '\d{1,9}' : '[1-9]\d{0,2}').')(?:'.preg_quote($sign, '/').'\d{3})*$/', $whole) === 1;
    }
}
