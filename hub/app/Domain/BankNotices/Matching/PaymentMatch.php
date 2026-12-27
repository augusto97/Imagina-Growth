<?php

declare(strict_types=1);

namespace App\Domain\BankNotices\Matching;

/**
 * Lo que se encontró para un pago (0.96.0). Son tres cosas distintas: uno claro, varios posibles y ninguno.
 */
final readonly class PaymentMatch
{
    /** Uno solo, con el valor justo. Se propone; lo confirma una persona. */
    public const ONE = 'one';

    /** Dos o más pueden ser: se muestran y se escoge. Ninguno sale marcado. */
    public const SEVERAL = 'several';

    /** Nadie espera ese valor. Los que se parecen se muestran igual. */
    public const NONE = 'none';

    /**
     * @param  self::ONE|self::SEVERAL|self::NONE  $state
     * @param  list<Candidate>  $candidates  del más seguro al menos seguro; con `one`, el primero es el que se propone
     */
    public function __construct(public string $state, public array $candidates) {}

    public function proposed(): ?Candidate
    {
        return $this->state === self::ONE ? $this->candidates[0] : null;
    }
}
