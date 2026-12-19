<?php

declare(strict_types=1);

namespace App\Domain\Measurement\Audiences\Platforms;

use App\Domain\Measurement\Conversions\DeliveryResult;
use App\Domain\Measurement\Models\AdDestination;

/**
 * Una plataforma que borra la audiencia cuando se borra en el hub (0.69.9). Una audiencia que ya no existe allá cuenta
 * como borrada.
 */
interface DeletesAudiences
{
    public function delete(AdDestination $destination, string $audienceId): DeliveryResult;
}
