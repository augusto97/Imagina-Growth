<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Understanding\Vision;

/**
 * El monto de un comprobante tal como lo leyó la IA («$85.000», «85.000,50», «1,250.00 MXN») convertido a un decimal
 * con punto («85000», «85000.50», «1250.00»), para pintarlo con la moneda y que el agente lo cite. Con los dos
 * separadores, el último es el decimal; con uno solo, es de miles si lo siguen grupos de exactamente tres cifras.
 */
final class ReceiptAmount
{
    public static function parse(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $clean = preg_replace('/[^\d.,]/', '', $raw) ?? '';
        $clean = trim($clean, '.,');
        if ($clean === '' || preg_match('/\d/', $clean) !== 1) {
            return null;
        }
        $lastDot = strrpos($clean, '.');
        $lastComma = strrpos($clean, ',');
        if ($lastDot !== false && $lastComma !== false) {
            $decimal = $lastDot > $lastComma ? '.' : ',';
            $thousands = $decimal === '.' ? ',' : '.';
            $number = str_replace([$thousands, $decimal], ['', '.'], $clean);
        } elseif ($lastDot !== false || $lastComma !== false) {
            $sep = $lastDot !== false ? '.' : ',';
            $parts = explode($sep, $clean);
            $groups = array_slice($parts, 1);
            $thousands = $groups !== [] && array_reduce($groups, fn (bool $ok, string $g) => $ok && strlen($g) === 3, true);
            $number = $thousands ? implode('', $parts) : implode('', array_slice($parts, 0, -1)).'.'.end($parts);
        } else {
            $number = $clean;
        }
        if (preg_match('/^\d{1,13}(\.\d{1,2})?$/', $number) !== 1) {
            return null;
        }
        $number = ltrim($number, '0');

        return $number === '' || str_starts_with($number, '.') ? '0'.$number : $number;
    }
}
