<?php

declare(strict_types=1);

namespace App\Domain\Measurement\Audiences\Platforms;

use App\Domain\Measurement\Models\AdDestination;

/** Plataformas que dicen qué parte de las personas enviadas reconocieron (0.80.0): Google. */
interface ReportsMatchRate
{
    /**
     * Si la lista sigue en la cuenta y qué porcentaje reconoció (null: todavía no lo calcula). Null si no se pudo saber.
     *
     * @return array{found: bool, rate: int|null}|null
     */
    public function matchRate(AdDestination $destination, string $audienceId): ?array;
}
