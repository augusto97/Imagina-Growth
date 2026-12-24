<?php

declare(strict_types=1);

namespace App\Domain\Messaging\OtherAssistant;

use Carbon\CarbonImmutable;

/**
 * Lo que mandó el otro asistente (0.87.0, `standby.message_echoes`): Meta entrega el mismo cuerpo que él le envió. De una foto
 * o un archivo se guarda el pie y qué era, nunca su dirección: la puso un tercero y no se descarga nada de ahí.
 */
final readonly class OtherAssistantReply
{
    public function __construct(
        public string $providerMessageId,
        public CarbonImmutable $at,
        public ?string $phone,        // dígitos, sin el +
        public ?string $userId,       // BSUID, si la persona solo usa nombre de usuario
        public string $type,          // text | image | audio | video | document | sticker | location | contacts | template | other
        public ?string $text = null,
        public ?string $template = null,
        /** @var array<string, mixed>|null */
        public ?array $location = null,
        /** @var list<array<string, mixed>>|null */
        public ?array $contacts = null,
    ) {}

    /** Una plantilla la puede mandar cualquier herramienta del número: no prueba que el chat sea suyo. */
    public function isTemplate(): bool
    {
        return $this->type === 'template';
    }
}
