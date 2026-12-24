<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Algo pasó con una cotización (0.92.0): lo lanza `QuoteDesk` cuando ya quedó guardado, y un oyente que falla no deshace nada. Es para
 * los avisos, el valor del lead, los cobros pendientes y la franja del chat. No es el evento del contrato (`QuoteEvents`).
 */
final class QuoteMoved
{
    use Dispatchable;

    /**
     * @param  string  $quoteId  ULID de `sales_quotes`
     * @param  string  $kind  uno de `SalesQuoteEvent::KINDS`; `expiring`: mañana se vence y no ha contestado; `paid_anyway`: entró un pago de una que el
     *                        negocio ya había cambiado o retirado, así que no quedó aceptada y el equipo tiene que decirle al cliente qué sigue
     * @param  bool  $tell  si esta vez hay que avisarle al equipo. Al abrirla: la primera vez, cuando abre una versión nueva y, después, una al día
     * @param  string|null  $userId  quien lo hizo; null: el cliente o el sistema
     */
    public function __construct(
        public readonly string $workspaceId,
        public readonly string $quoteId,
        public readonly string $kind,
        public readonly int $version,
        public readonly bool $tell = true,
        public readonly ?string $userId = null,
    ) {}
}
