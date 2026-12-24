<?php

declare(strict_types=1);

namespace App\Domain\Flows\Suggestions\Rules;

use App\Domain\Flows\Suggestions\FlowCase;
use App\Domain\Flows\Suggestions\Proposal;

/** Una forma de mejorar una automatización (0.89.0), con su mínimo de datos. Null: no aplica, o todavía no hay cómo saberlo. */
interface SuggestionRule
{
    /** La clave con la que se guarda (`flow_suggestions.rule`) y se escriben sus textos (`lang/es/flow_suggestions.php`). */
    public function key(): string;

    public function propose(FlowCase $case): ?Proposal;
}
