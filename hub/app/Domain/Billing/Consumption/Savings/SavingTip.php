<?php

declare(strict_types=1);

namespace App\Domain\Billing\Consumption\Savings;

/**
 * Un consejo de «Cómo pagar menos» (0.94.0, docs/diseno/reglas-y-ritmo.md §7): mira lo que ya pasó en el negocio y dice cuánto costó y cuánto se
 * habría ahorrado. No cambia nada. Ningún mensaje cuenta en dos consejos.
 *
 * @phpstan-type Rate array{country: string, messages: int, from: float, to: float, since: string|null}
 * @phpstan-type Found array{messages: int, cost: array{usd: float, local: float|null}, share: float, rates: list<Rate>, facts: array<string, mixed>}
 */
interface SavingTip
{
    /**
     * `cost`: lo que costaron esos mensajes; `share`: la parte que se ahorra (0 a 1); `facts`: lo propio de cada consejo. Null: no aplica.
     *
     * @return Found|null
     */
    public function find(SavingsPeriod $period): ?array;
}
