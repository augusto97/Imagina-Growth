<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Llegó un mensaje de una persona (WhatsApp, más adelante Instagram y Messenger).
 * Lo emite `InboundHandler` después de guardar el mensaje (con su texto cifrado en
 * `messages.payload.text`). Lo escuchan la bandeja (no leídos, asignación, tiempo
 * real), el clasificador y el agente de IA. Las palabras de baja ya se procesaron.
 *
 * `hints` (0.42.0, rendimiento): pistas sin datos personales del mensaje (`InboundHints`) para que los oyentes que
 * solo atienden un botón, un «(ref: …)» o una respuesta corta no carguen ni encolen nada con un texto cualquiera.
 * Null en un evento armado a mano: cada oyente revisa el mensaje como antes.
 */
final class InboundMessageReceived implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public readonly string $workspaceId,
        public readonly string $messageId,
        public readonly ?string $conversationId,
        public readonly string $contactId,
        public readonly bool $optedOutByKeyword,
        public readonly ?InboundHints $hints = null,
        /** El reintento de un aviso que se cortó a mitad (0.84.0): la bandeja no cuenta otra vez lo que ya contó (`OnInboundMessage`). */
        public readonly bool $again = false,
    ) {}

    /**
     * ¿Puede ser un toque de botón (o, con `ref` o `short`, un «(ref: …)» o una respuesta corta)? Sin pistas, sí.
     * `whatsapp` exige además que haya llegado por WhatsApp.
     */
    public function mayBe(bool $ref = false, bool $short = false, bool $whatsapp = false): bool
    {
        $h = $this->hints;
        if ($h === null) {
            return true;
        }
        if ($whatsapp && ! $h->whatsapp) {
            return false;
        }

        return $h->button || ($ref && $h->ref) || ($short && $h->short);
    }
}
