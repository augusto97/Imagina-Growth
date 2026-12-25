<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Feed\Catalog;

use App\Domain\Services\Leads\Import\Amounts;
use App\Domain\Services\Leads\Import\Currencies;

/**
 * Un precio como lo escribe cada tienda (0.95.0): «15.00 USD», «COP 15,000.00», «$ 15.000». Lo que no se entiende, un cero o dos cifras juntas no
 * es un precio: el producto queda sin él y el agente no lo inventa.
 *
 * «15.000» son quince o quince mil según quién lo escriba. En una moneda que no usa centavos en el día a día no hay duda (nadie vende por quince
 * pesos colombianos); en las demás lo dicen los otros precios del archivo o, si ninguno lo aclara, el dueño una sola vez.
 */
final class FeedMoney
{
    /** Las que en la calle no llevan centavos: ahí tres cifras después de un signo son miles. */
    private const WHOLE = ['COP', 'CLP', 'PYG', 'ARS', 'CRC'];

    /** Las demás monedas que puede traer un archivo. `Currencies` ya conoce las de la región por su nombre y su signo. */
    private const OTHERS = ['AED', 'AUD', 'AWG', 'BBD', 'BSD', 'BZD', 'CHF', 'CNY', 'CUP', 'CZK', 'DKK', 'GYD', 'HKD', 'HTG', 'HUF', 'ILS', 'INR', 'JMD', 'JPY', 'KRW', 'NOK', 'NZD', 'PLN', 'RON', 'SEK', 'SGD', 'SRD', 'THB', 'TRY', 'TTD', 'TWD', 'XCD', 'ZAR'];

    private const NUMBER = '/\d(?:[\d.,\'’´`\x{00A0}\x{202F} ]*\d)?/u';

    /** @var array<string, string|null> la moneda de lo que va junto al número: es lo mismo en casi todo el archivo */
    private static array $known = [];

    private function __construct(
        /** El número tal como venía, sin la moneda; null si no hay uno solo. */
        private readonly ?string $number,
        public readonly ?string $currency,
        /** El signo que se presta a dudas: «.» en «15.000». */
        public readonly ?string $doubt,
        /** Con qué signo separa los centavos este precio, si lo deja claro. */
        public readonly ?string $decimal,
    ) {}

    public static function read(?string $raw): self
    {
        $raw = trim((string) $raw);
        if ($raw === '') {
            return new self(null, null, null, null);
        }
        $around = (string) preg_replace('/[\d.,\s\x{00A0}\x{202F}]+/u', ' ', $raw);
        $currency = self::$known[$around] ??= self::currency($raw);
        if (count(self::$known) > 500) {
            self::$known = [];
        }
        $number = self::number($raw);
        if ($number === null) {
            return new self(null, $currency, null, null);
        }
        $doubt = preg_match('/^[1-9]\d{0,2}([.,])\d{3}$/', $number, $m) === 1 ? $m[1] : null;

        return new self($number, $currency, in_array($currency, self::WHOLE, true) ? null : $doubt, self::style($number));
    }

    /** ¿Trae un número que se pueda leer? */
    public function has(): bool
    {
        return $this->number !== null && $this->amount('.', 'USD') !== null;
    }

    /**
     * El valor con dos decimales; null si no es un precio o si no se sabe cómo leerlo.
     *
     * @param  string|null  $decimal  con qué signo separa los centavos el archivo
     * @param  string|null  $currency  la del archivo, para el que no dice la suya
     */
    public function amount(?string $decimal = null, ?string $currency = null): ?string
    {
        if ($this->number === null) {
            return null;
        }
        if (preg_match('/^[1-9]\d{0,2}([.,])\d{3}$/', $this->number, $m) === 1) {
            if (in_array($this->currency ?? $currency, self::WHOLE, true)) {
                $decimal = $m[1] === '.' ? ',' : '.';
            } elseif ($decimal === null) {
                return null;
            }
        }
        $value = Amounts::parse($this->number, $decimal);

        return $value === null || (float) $value <= 0 || (float) $value > Amounts::MAX ? null : $value;
    }

    private static function number(string $raw): ?string
    {
        if (preg_match_all(self::NUMBER, $raw, $m, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }
        [$number, $at] = $m[0][0];
        if (preg_match('/-\s*\p{Sc}?\s*$/u', substr($raw, 0, $at)) === 1) {
            return null; // un precio negativo no es un precio
        }
        $number = (string) preg_replace('/[\x{00A0}\x{202F}]/u', ' ', $number);
        // Un espacio adentro solo separa miles: «1 500,00».
        if (str_contains($number, ' ') && preg_match('/^\d{1,3}(?: \d{3})+(?:[.,]\d{1,4})?$/', $number) !== 1) {
            return null;
        }

        return str_replace(' ', '', $number);
    }

    /** «99.90» o «1.250.000» dicen cuál signo es el de los centavos; «15.000» y «15000», no. */
    private static function style(string $number): ?string
    {
        if (preg_match('/^\d{1,3}(?:[.,]\d{3})+([.,])\d{1,2}$/', $number, $m) === 1 || preg_match('/^\d+([.,])(?:\d{1,2}|\d{4,})$/', $number, $m) === 1 || preg_match('/^(?:0|\d{4,})([.,])\d{3}$/', $number, $m) === 1) {
            return $m[1];
        }

        return preg_match('/^\d{1,3}(?:([.,])\d{3})(?:\1\d{3})+$/', $number, $m) === 1 ? ($m[1] === '.' ? ',' : '.') : null;
    }

    private static function currency(string $raw): ?string
    {
        if (($known = Currencies::beside($raw)) !== null) {
            return $known;
        }

        return preg_match_all('/(?<!\p{L})([A-Z]{3})(?!\p{L})/u', $raw, $m) > 0 ? (array_values(array_intersect($m[1], self::OTHERS))[0] ?? null) : null;
    }
}
