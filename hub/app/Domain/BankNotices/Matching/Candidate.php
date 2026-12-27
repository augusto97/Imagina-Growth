<?php

declare(strict_types=1);

namespace App\Domain\BankNotices\Matching;

/**
 * De quién puede ser un pago, y por qué (0.96.0, `PaymentMatcher`).
 */
final readonly class Candidate
{
    /**
     * @param  string|null  $diff  lo que llegó menos lo que esperaba: «-5000.00» si faltan; null si es justo o no se sabe cuánto esperaba
     * @param  string  $name  `PayerName`
     * @param  'reference'|'amount'|null  $receipt  mandó por el chat un comprobante con la misma referencia o el mismo valor
     */
    public function __construct(public ExpectedPayment $of, public ?string $diff, public string $name, public ?string $receipt) {}

    public function exact(): bool
    {
        return ! $this->of->paid && $this->of->amount !== null && $this->diff === null;
    }

    /** Además del valor, ¿algo dice que es de esta persona? */
    public function backed(): bool
    {
        return $this->receipt !== null || in_array($this->name, [PayerName::SAME, PayerName::LIKELY], true);
    }

    /** De más a menos seguro. */
    public function rank(): int
    {
        return ($this->of->paid ? 0 : 1000) + ($this->exact() ? 500 : 0) + match ($this->receipt) {
            'reference' => 200, 'amount' => 90, default => 0
        } + match ($this->name) {
            PayerName::SAME => 100, PayerName::LIKELY => 60, PayerName::UNKNOWN => 10, default => 0
        };
    }
}
