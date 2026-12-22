<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Rules;

/** Si una persona puede agendar un servicio y si lo paga (0.79.0, docs/diseno/acciones-chat-citas-pago.md §6.1). La da `BookingRules`. */
final readonly class BookingDecision
{
    /**
     * @param  bool  $allowed  si lo puede agendar
     * @param  string|null  $reason  por qué no: inactive | plan | restricted | place | max_reached | payment_off
     * @param  string  $payment  none (no se cobra) | before (paga antes) | free (se cobra, pero esta persona no paga)
     * @param  string|null  $amount  lo que paga, solo con `before` («80000.00»)
     * @param  string|null  $currency  la moneda de `amount`
     * @param  int  $holdMinutes  cuánto se le guarda la hora mientras paga
     * @param  string|null  $because  la etiqueta o el grupo que le dio el acceso o la gratuidad, para «Probar con una persona»
     */
    public function __construct(
        public bool $allowed,
        public ?string $reason = null,
        public string $payment = 'none',
        public ?string $amount = null,
        public ?string $currency = null,
        public int $holdMinutes = 30,
        public ?string $because = null,
    ) {}
}
