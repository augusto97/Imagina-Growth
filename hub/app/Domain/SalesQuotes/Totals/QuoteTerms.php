<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Totals;

use InvalidArgumentException;

/** Lo que vale para toda la cotización: la moneda, los impuestos y el anticipo (0.92.0, docs/diseno/venta-en-el-chat.md §2.1). */
final readonly class QuoteTerms
{
    /** Sin decir nada de impuestos, «los precios ya los incluyen» o «se suman aparte». */
    public const TAXES = ['none', 'included', 'added'];

    /** Todo al aceptar no es un anticipo: es `none` y la página cobra el total. */
    public const DEPOSITS = ['none', 'percent', 'amount'];

    /**
     * @param  string|null  $taxRate  «19», «8.5». Con `included` puede faltar: la página dice que ya están incluidos, sin decir cuánto son
     * @param  string|null  $deposit  el porcentaje (1 a 100) o el valor
     */
    public function __construct(
        public string $currency,
        public string $taxes = 'none',
        public ?string $taxRate = null,
        public string $depositType = 'none',
        public ?string $deposit = null,
    ) {
        if (! in_array($taxes, self::TAXES, true) || ! in_array($depositType, self::DEPOSITS, true) || preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            throw new InvalidArgumentException("quote terms: {$currency} {$taxes} {$depositType}");
        }
        if (($taxes === 'added' && $taxRate === null) || ($depositType !== 'none' && $deposit === null)) {
            throw new InvalidArgumentException("quote terms: {$taxes} {$depositType} without a value");
        }
        QuoteLine::check('tax_rate', $taxRate, '0', '100', 2);
        QuoteLine::check('deposit', $deposit, $depositType === 'percent' ? '1' : '0.01', $depositType === 'percent' ? '100' : QuoteLine::MAX_PRICE, 2);
    }
}
