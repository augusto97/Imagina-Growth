<?php

declare(strict_types=1);

namespace App\Domain\BankNotices\Reading;

/**
 * Lo que dice un aviso (0.96.0, `NoticeReader`).
 */
final readonly class NoticeRead
{
    /**
     * @param  string  $amount  con dos decimales
     * @param  string|null  $payer  como lo escribe el banco
     * @param  string|null  $time  la fecha y la hora, como las escribe el banco
     */
    public function __construct(public string $amount, public string $currency, public ?string $payer = null, public ?string $time = null, public ?string $reference = null) {}
}
