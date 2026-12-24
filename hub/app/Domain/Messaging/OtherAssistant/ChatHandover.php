<?php

declare(strict_types=1);

namespace App\Domain\Messaging\OtherAssistant;

use Carbon\CarbonImmutable;

/**
 * Un chat que cambió de manos en Meta (0.87.0, campo `messaging_handovers`): `passed`, otra herramienta nos lo pasó; `taken`, otra
 * se lo llevó. `role` es lo que hace la otra herramienta según Meta (`ai_agent`, `escalation`, `marketing`…).
 */
final readonly class ChatHandover
{
    public const PASSED = 'passed';

    public const TAKEN = 'taken';

    public const ROLES = ['customer_service', 'marketing', 'utility', 'ctwa', 'ai_agent', 'escalation', 'calls'];

    public function __construct(
        public string $state,
        public CarbonImmutable $at,
        public string $phone,         // dígitos, sin el +
        public ?string $role = null,
    ) {}
}
