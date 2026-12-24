<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Says\Events;

/**
 * Se leyó lo que acaba de escribir una persona (0.93.0, «Si el cliente dice…»). `said` son las ideas que dijo ahora y no había dicho en esos mismos
 * mensajes: `phrase_key` → [mensaje, desde, largo]. Va también vacío, o si la IA no contestó: quien esperaba sigue.
 *
 * Es interno del hub: no sale como evento del contrato.
 */
final class SaysRead
{
    /** @param array<string, array{0: string, 1: int, 2: int}> $said */
    public function __construct(
        public readonly string $workspaceId,
        public readonly string $conversationId,
        public readonly string $contactId,
        public readonly string $messageId,
        public readonly array $said,
    ) {}
}
