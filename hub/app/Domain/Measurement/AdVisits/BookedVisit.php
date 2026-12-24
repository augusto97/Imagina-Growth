<?php

declare(strict_types=1);

namespace App\Domain\Measurement\AdVisits;

use App\Domain\Bookings\Support\VisitOutcome;

/** Una cita como la necesita el informe de los anuncios (0.94.0): quién, cuándo la pidió y cómo terminó. */
final readonly class BookedVisit
{
    /**
     * @param  int  $askedAt  cuándo la pidió (Unix): si apartó la hora y pagó después, cuando la apartó
     * @param  string  $outcome  uno de `VisitOutcome`: llegó, no llegó, por venir, sin marcar o cancelada
     * @param  bool  $old  ya pasó hace más de `VisitOutcome::MARKABLE_DAYS` días
     * @param  array<string, mixed>|null  $link  lo que traía el enlace con el que la apartó (etiquetas y clic del anuncio)
     */
    public function __construct(
        public string $id,
        public string $contactId,
        public int $askedAt,
        public string $outcome,
        public bool $old,
        public ?string $purchaseId,
        public ?array $link,
    ) {}
}
