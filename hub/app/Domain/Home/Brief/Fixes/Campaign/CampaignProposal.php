<?php

declare(strict_types=1);

namespace App\Domain\Home\Brief\Fixes\Campaign;

use App\Domain\Intelligence\Models\Insight;
use Carbon\CarbonImmutable;

/** La campaña que propone un punto de «Para hoy» (0.89.0): a quién, con qué diseños y para cuándo. Todavía no se ha creado nada. */
final readonly class CampaignProposal
{
    /**
     * @param  string  $name  el nombre con el que queda en Campañas
     * @param  string  $about  para quién o para qué es, para decirlo en la hoja («quienes dejaron de comprar», «el Día de la Madre»)
     * @param  array<string, mixed>  $audience  `AudienceQuery::normalize`
     * @param  string|null  $email  el diseño de la biblioteca para el correo
     * @param  list<string>  $whatsapp  las plantillas de WhatsApp que sirven, la mejor primero
     * @param  string  $purpose  para qué es, dicho para la IA
     * @param  array<string, string>  $copy  los textos propios del correo (los de la fecha)
     * @param  bool  $whatsappFirst  por dónde sale si el negocio tiene los dos canales y nadie eligió
     * @param  string|null  $group  dónde se ven esas personas
     * @param  int|null  $expected  las que dice el punto
     * @param  CarbonImmutable|null  $on  desde cuándo conviene enviarla
     * @param  string|null  $calendar  la fecha del calendario comercial, «clave:año» (`CreateCalendarCampaign`)
     * @param  string|null  $existing  ya hay una campaña para esa fecha: su ID público
     */
    public function __construct(
        public string $name,
        public string $about,
        public array $audience,
        public ?string $email,
        public array $whatsapp,
        public string $purpose,
        public array $copy = [],
        public bool $whatsappFirst = false,
        public ?string $group = null,
        public ?int $expected = null,
        public ?CarbonImmutable $on = null,
        public ?string $calendar = null,
        public ?string $existing = null,
        public ?Insight $insight = null,
    ) {}
}
