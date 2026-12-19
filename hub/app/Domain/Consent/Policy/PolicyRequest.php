<?php

declare(strict_types=1);

namespace App\Domain\Consent\Policy;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;

/**
 * Lo que SendPolicy necesita para decidir. `contact` es null en los avisos al
 * equipo (van a `to`); `isTest` es el modo prueba de un flujo o una campaña.
 * `to` (0.57.0) es el destino explícito cuando la política lo necesita: en los avisos del navegador, el ID público de
 * la suscripción (`sps_…`), que puede no tener contacto.
 */
final class PolicyRequest
{
    public function __construct(
        public readonly Workspace $workspace,
        public readonly ?Contact $contact,
        public readonly Channel $channel,
        public readonly MessageKind $kind,
        public readonly string $sourceType = 'flow',
        public readonly ?ChannelAccount $account = null,
        public readonly ?CarbonImmutable $at = null,
        public readonly bool $isTest = false,
        public readonly bool $hasExplicitRecipient = false,
        public readonly bool $humanAgent = false, // Fase 5: lo escribe una persona de la bandeja (habilita HUMAN_AGENT en Messenger e Instagram)
        public readonly ?string $to = null,
    ) {}

    public function at(): CarbonImmutable
    {
        return ($this->at ?? CarbonImmutable::now())->utc();
    }
}
