<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Rules;

use App\Support\Money\Decimal;

/** Si una persona puede agendar un servicio y si lo paga (0.79.0, docs/diseno/acciones-chat-citas-pago.md §6.1). La da `BookingRules`. */
final readonly class BookingDecision
{
    /**
     * @param  bool  $allowed  si lo puede agendar
     * @param  string|null  $reason  por qué no: inactive | plan | restricted | place | max_reached | payment_off
     * @param  string  $payment  none (no se cobra) | before (paga antes) | free (se cobra, pero esta persona no paga)
     * @param  string|null  $amount  lo que paga ahora, solo con `before` («80000.00»); con anticipo, el anticipo
     * @param  string|null  $currency  la moneda de `amount` y de `total`
     * @param  int  $holdMinutes  cuánto se le guarda la hora mientras paga
     * @param  string|null  $because  la etiqueta o el grupo que le dio el acceso o la gratuidad, para «Probar con una persona»
     * @param  string|null  $total  lo que vale el servicio, solo con `before` (0.82.0); igual a `amount` si paga todo
     */
    public function __construct(
        public bool $allowed,
        public ?string $reason = null,
        public string $payment = 'none',
        public ?string $amount = null,
        public ?string $currency = null,
        public int $holdMinutes = 30,
        public ?string $because = null,
        public ?string $total = null,
    ) {}

    /** Lo que queda para después de reservar: «0.00» si paga todo o no paga. */
    public function balance(): string
    {
        return $this->total === null || $this->amount === null || (float) $this->total <= (float) $this->amount ? '0.00' : Decimal::sub($this->total, $this->amount);
    }

    /** La misma decisión, pero que no puede, con lo que pagaría. */
    public function denied(string $reason): self
    {
        return new self(false, $reason, $this->payment, $this->amount, $this->currency, $this->holdMinutes, total: $this->total);
    }
}
