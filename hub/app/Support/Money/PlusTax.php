<?php

declare(strict_types=1);

namespace App\Support\Money;

/**
 * «+ IVA» al final de un precio (0.98.0, docs/modulos.md M18 y M21): solo lo dice, no calcula ni suma nada. Lo que se cobra siempre es el precio que
 * puso el negocio. Va en los precios de lista; lo que alguien paga en ese momento (un enlace de pago, un anticipo, una factura) se escribe tal cual.
 */
final class PlusTax
{
    public static function label(): string
    {
        return (string) __('+ IVA');
    }

    /** El precio ya escrito, con «+ IVA» si lo lleva: «$80.000 + IVA». Uno vacío queda vacío. */
    public static function add(string $price, bool $marked): string
    {
        return $marked && $price !== '' ? $price.' '.self::label() : $price;
    }

    /**
     * Lo que se le dice a la IA junto a unos datos donde algo trae `plus_tax`: que lo escriba y que no haga la cuenta. Vacío si nada lo lleva.
     *
     * @return array{price_note?: string}
     */
    public static function note(bool $any): array
    {
        return $any ? ['price_note' => 'Un precio con plus_tax lleva «'.self::label().'»: escríbelo siempre justo después («$80.000 '.self::label().'»). No calcules el impuesto ni lo sumes; si preguntan cuánto es con él, que lo confirme el equipo.'] : [];
    }
}
