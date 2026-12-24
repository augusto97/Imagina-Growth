<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Tasks;

use RuntimeException;

/** Una acción del chat no se puede iniciar (0.79.0). `reason` es una de `ChatActionBlock` (features/inbox/types.ts) o null. */
final class ChatTaskBlocked extends RuntimeException
{
    /** @param string|null $by con `running`, quién inició la que está en curso */
    public function __construct(string $message, public readonly ?string $reason = null, public readonly ?string $by = null)
    {
        parent::__construct($message);
    }

    /** El mensaje de cada motivo (docs/diseno/acciones-chat-citas-pago.md §4.1). */
    public static function because(string $reason, ?string $by = null): self
    {
        return new self(match ($reason) {
            'window_closed' => __('Pasaron más de 24 horas desde su último mensaje. Envía una plantilla y, cuando responda, inicia la acción.'),
            'human_agent' => __('En Messenger e Instagram, después de 24 horas solo puede escribir una persona.'),
            'plan' => __('Tu plan no incluye la agenda.'),
            'no_services' => __('Crea un servicio en la Agenda para usar esta acción.'),
            'channel_down' => __('Este número no está enviando mensajes ahora.'),
            'other_assistant' => __('Otro asistente está atendiendo este chat. Recupéralo en Meta para usar esta acción.'),
            'running' => $by !== null ? __('Ya hay una acción en curso en este chat. La inició :name.', ['name' => $by]) : __('Ya hay una acción en curso en este chat.'),
            default => __('Este chat no permite esta acción.'),
        }, $reason, $by);
    }
}
