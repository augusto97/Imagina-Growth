<?php

declare(strict_types=1);

namespace App\Domain\Measurement\Audiences\Platforms;

use App\Domain\Measurement\Audiences\Models\AudienceSync;
use App\Domain\Measurement\Conversions\DeliveryResult;
use App\Domain\Measurement\Models\AdDestination;

/**
 * Una plataforma que no crea audiencias vacías: la audiencia nace con su primer lote de miembros (TikTok con la API
 * de archivos de clientes, 0.69.7). `SyncAudience` no llama a `create()` para estas: espera a tener el lote, revisa
 * el mínimo y llama a `createWith()`; los lotes siguientes van por `add()`.
 */
interface CreatesWithMembers
{
    /** Cuántas personas hacen falta, como mínimo, para crear la audiencia. */
    public function minimumMembers(): int;

    /**
     * Crea la audiencia con estos miembros.
     *
     * @param  list<array<string, string>>  $members  identificadores por miembro
     * @return array{0: DeliveryResult, 1: string|null} resultado e ID de la audiencia
     */
    public function createWith(AdDestination $destination, AudienceSync $sync, array $members): array;
}
