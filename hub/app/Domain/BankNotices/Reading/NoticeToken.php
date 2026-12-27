<?php

declare(strict_types=1);

namespace App\Domain\BankNotices\Reading;

/**
 * Una palabra, un número o un signo del aviso de un banco (0.96.0, `NoticeText`).
 */
final readonly class NoticeToken
{
    public const WORD = 'word';

    public const NUMBER = 'number';

    /** Letras y números juntos: una referencia. */
    public const CODE = 'code';

    /** Parte de una fecha u hora: «diciembre», «p. m.». */
    public const DATE = 'date';

    public const MARK = 'mark';

    /** El nombre o el signo de una moneda junto a un número: «$», «COP», «Bs». */
    public const CURRENCY = 'currency';

    /**
     * @param  string  $fold  en minúsculas y sin tildes
     * @param  int  $line  en qué línea está; el asunto es la 0
     * @param  bool  $spaced  va separado del anterior
     */
    public function __construct(public string $text, public string $fold, public string $type, public int $line, public bool $spaced) {}

    /** ¿Cambia de un aviso a otro? */
    public function varies(): bool
    {
        return in_array($this->type, [self::NUMBER, self::CODE, self::DATE], true);
    }
}
