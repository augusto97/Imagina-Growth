<?php

declare(strict_types=1);

namespace App\Domain\BankNotices\Matching;

use Carbon\CarbonImmutable;

/**
 * Algo que espera un pago, o que ya lo recibió (0.96.0, `ExpectedPayments`).
 */
final readonly class ExpectedPayment
{
    /** Un pedido de la tienda. */
    public const ORDER = 'order';

    /** Un enlace de cobro: del chat, el anticipo de una cita, un paquete. */
    public const LINK = 'link';

    /** Lo que falta de una cita. */
    public const BALANCE = 'balance';

    public const QUOTE = 'quote';

    /** La venta abierta de una persona: no se sabe cuánto espera. */
    public const LEAD = 'lead';

    /** Una persona, sin nada pendiente. */
    public const CONTACT = 'contact';

    public const KINDS = [self::ORDER, self::LINK, self::BALANCE, self::QUOTE, self::LEAD, self::CONTACT];

    /**
     * @param  string|null  $amount  lo que falta por pagar
     * @param  string|null  $first  lo que toca pagar ahora, si es menos: el anticipo de una cotización
     * @param  CarbonImmutable|null  $since  desde cuándo lo espera
     * @param  bool  $paid  ya se pagó por otro lado
     * @param  bool  $agreed  el cliente ya dijo que sí; una cotización sin aceptar, no
     */
    public function __construct(
        public string $kind,
        public string $id,
        public ?string $contactId,
        public ?string $conversationId,
        public ?string $ownerId,
        public string $label,
        public ?string $amount,
        public string $currency,
        public ?CarbonImmutable $since = null,
        public ?string $first = null,
        public bool $paid = false,
        public bool $agreed = true,
    ) {}

    public function key(): string
    {
        return $this->kind.':'.$this->id;
    }

    /** ¿Pide justo eso? */
    public function asks(string $amount): bool
    {
        return $this->amount !== null && ($this->amount === $amount || $this->first === $amount);
    }
}
