<?php

declare(strict_types=1);

namespace App\Domain\Measurement\Conversions;

use App\Domain\Measurement\Models\AdDestination;

/** Envíos que van a una acción o regla de conversión que elige la persona (0.80.0): Google Ads y LinkedIn. */
interface NeedsAction
{
    /** ¿Este envío admite el evento, pero falta elegir su acción o su regla? */
    public function lacksAction(AdDestination $destination, string $event): bool;
}
