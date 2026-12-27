<?php

declare(strict_types=1);

namespace App\Domain\Services\Data;

use Carbon\CarbonImmutable;

final class LeadIntakeInput
{
    /**
     * @param  'form'|'whatsapp'|'messenger'|'instagram'|'web_chat'|'email'|'quote'|'booking'|'manual'|'api'|'landing'|'meta_lead_ads'|'google_lead_form'|'linkedin_lead_form'  $origin
     * @param  array<string, mixed>  $source  canal, campaña, página, gclid/fbclid
     * @param  string|null  $pipelineId  el embudo que eligió una persona (0.78.0); sin él, lo decide la regla de entrada
     * @param  string|null  $stage  la etapa abierta de ese embudo donde entra; sin ella, la primera
     * @param  CarbonImmutable|null  $recoveredAt  cuándo llegó de verdad uno que se trajo después (0.80.0): entra con esa fecha y en
     *                                             silencio, sin automatizaciones, avisos ni IA
     * @param  string|null  $ownerId  quien ya lo está atendiendo (0.92.0): si es nuevo queda a su cargo, sin turnos y sin avisarle a nadie
     */
    public function __construct(
        public readonly string $workspaceId,
        public readonly string $contactId,
        public readonly string $origin,
        public readonly ?string $originRef = null,
        public readonly ?string $service = null,
        public readonly ?string $value = null,
        public readonly array $source = [],
        public readonly ?string $siteId = null,
        public readonly ?string $message = null,     // el texto que dejó la persona (para la calificación con IA); no se guarda en claro
        public readonly ?string $pipelineId = null,
        public readonly ?string $stage = null,
        public readonly ?CarbonImmutable $recoveredAt = null,
        public readonly ?string $ownerId = null,
    ) {}
}
