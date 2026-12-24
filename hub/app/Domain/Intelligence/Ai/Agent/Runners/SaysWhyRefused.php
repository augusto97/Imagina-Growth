<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Runners;

use App\Domain\Intelligence\Ai\Agent\Data\ActionCall;

/** Quien, cuando no se puede hacer con esos datos (`ActionRunner::refuses`), sabe decirle a la IA cuál falta (0.90.0). */
interface SaysWhyRefused
{
    /** Qué debe hacer la IA, en una frase; null: la de siempre. */
    public function whyRefused(ActionCall $call): ?string;
}
