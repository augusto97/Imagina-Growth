<?php

declare(strict_types=1);

namespace App\Domain\BankNotices\Reading;

use Illuminate\Support\Str;

/**
 * Las palabras con las que un banco dice qué pasó con la plata (0.96.0): si entró, si salió o si algo no terminó. Un aviso solo se da por conocido si
 * todas sus líneas con estas palabras son las del que se enseñó: «Tipo: débito» no pasa por «Tipo: crédito» aunque el valor esté en el mismo sitio.
 */
final class MoneyWords
{
    private const IN = ['recib', 'abon', 'ingres', 'deposit', 'consign', 'acredit', 'transfer', 'transfir', 'te envi', 'a tu favor', 'te pag', 'credito', 'te hi(?:cieron|zo) un pago', 'te (?:ha )?realiz(?:o|aron|ado) un', 'te llego', 'nuevo pago'];

    /** Lo que sale y lo que se cobra. */
    private const OUT = ['compra(?!\w*nte)', 'compro\b', 'retir', 'pagaste', 'pago', 'transferiste', 'enviaste', 'debit', 'cargo', 'cobr', 'avance', 'giraste', 'sali[od]', 'vence', 'solicit'];

    /** Lo que quedó a medias o se deshizo. */
    private const HALT = ['rechaz', 'anul', 'revers', 'devol', 'declin', 'fallid', 'no fue', 'no se (?:pudo|completo|realizo)', 'pendiente', 'program', 'en proceso', 'por confirmar', 'validacion', 'retenid'];

    /** @return list<string> las que trae, en orden alfabético */
    public static function roots(string $line): array
    {
        $line = strtolower(Str::ascii($line));
        $out = array_values(array_filter([...self::IN, ...self::OUT, ...self::HALT], fn (string $root): bool => preg_match('/\b'.$root.'/', $line) === 1));
        sort($out);

        return $out;
    }

    /** ¿Dice que no terminó? */
    public static function halts(string $line): bool
    {
        return array_intersect(self::roots($line), self::HALT) !== [];
    }

    /** ¿Dice que salió, o que no terminó? */
    public static function doubts(string $line): bool
    {
        return array_intersect(self::roots($line), [...self::OUT, ...self::HALT]) !== [];
    }

    /** ¿Habla de plata que entra? */
    public static function comesIn(string $line): bool
    {
        return array_intersect(self::roots($line), self::IN) !== [];
    }
}
