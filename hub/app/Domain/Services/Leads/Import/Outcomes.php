<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Import;

/** Si una etapa o un estado de otro programa dice que la venta se ganó, se perdió o sigue abierta (es/en/pt); null si no lo dice. */
final class Outcomes
{
    private const WON = '/\b(ganad[oa]s?|gano|won|ganh[oa]s?|exito|exitos[oa]s?|vendid[oa]s?|pagad[oa]s?|facturad[oa]s?|compro)\b|^(ventas?|negocios?) (cerrad[oa]s?|realizad[oa]s?|fechad[oa]s?)$|^contrato firmado$|^clientes?$/';

    private const LOST = '/\b(perdid[oa]s?|perdeu|perdio|lost|fracaso|failure|descartad[oa]s?|rechazad[oa]s?|cancelad[oa]s?|junk|spam)\b|^no (compro|interesad[oa]s?|le intereso|realizad[oa]s?|contesta mas|cerrad[oa]s?)$|cerrado y no realizado/';

    private const OPEN = '/^(open|abiert[oa]s?|abert[oa]s?|en curso|en progreso|en proceso|in progress|em andamento|activ[oa]s?|active|pendientes?|pending|new|nuev[oa]s?|nov[oa]s?)$/';

    public static function of(string $text): ?string
    {
        $key = Words::key($text);

        return match (true) {
            $key === '' => null,
            preg_match(self::LOST, $key) === 1, preg_match('/^(no|not|nao) .*\b(ganad[oa]|won|vendid[oa])\b/', $key) === 1 => 'lost',
            preg_match(self::WON, $key) === 1 && preg_match('/\b(por|sin|falta|pendiente)\b/', $key) !== 1 => 'won',
            preg_match(self::OPEN, $key) === 1 => 'open',
            default => null,
        };
    }

    /**
     * ¿Esa columna solo dice si está abierta, ganada o perdida? Con eso no hay etapas: hay un estado.
     *
     * @param  list<string>  $values
     */
    public static function onlyStates(array $values): bool
    {
        return $values !== [] && array_filter($values, fn (string $value) => self::of($value) === null) === [];
    }
}
