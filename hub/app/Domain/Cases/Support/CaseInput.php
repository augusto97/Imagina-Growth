<?php

declare(strict_types=1);

namespace App\Domain\Cases\Support;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Models\MessageAttachment;
use App\Domain\Messaging\Models\Conversation;
use Carbon\CarbonInterface;
use Illuminate\Http\UploadedFile;

/**
 * Lo que hace falta para abrir un caso (0.91.0). Los ID son los internos: quien llama ya los buscó en el espacio de trabajo y comprobó que
 * son de esa persona, si quien pide no es del equipo.
 */
final class CaseInput
{
    /**
     * @param  string|null  $reference  el número de pedido o de factura que escribió, si no se encontró
     * @param  bool  $known  sabemos que es esa persona: escribe ella por su canal o la atendió el equipo. En un formulario, no: cualquiera pone el teléfono de otro
     * @param  bool  $tell  escribirle que quedó abierto, con su número y su enlace
     * @param  CarbonInterface|null  $receivedAt  cuándo lo dijo, si fue antes de ahora (llamó ayer): de ahí se cuenta el plazo
     * @param  list<UploadedFile|MessageAttachment>  $files
     * @param  array{name: string|null, email: string|null, phone: string|null}|null  $sender  lo que escribió en el formulario, sin comprobar
     * @param  bool  $said  se lo dice quien lo abre, en su propia respuesta (0.92.0, el agente): aquí no se le escribe, y si esa respuesta no sale lo manda el reloj
     * @param  bool  $confirmed  la persona leyó lo que se iba a registrar y dijo que sí (0.92.0): lo ve en su página como suyo
     */
    public function __construct(
        public readonly string $kind,
        public readonly string $what,
        public readonly Contact $contact,
        public readonly ?string $subject = null,
        public readonly ?Conversation $chat = null,
        public readonly ?string $orderId = null,
        public readonly ?string $appointmentId = null,
        public readonly ?string $reference = null,
        public readonly ?string $parentId = null,
        public readonly ?string $ownerId = null,
        public readonly ?string $teamId = null,
        public readonly ?CarbonInterface $receivedAt = null,
        public readonly bool $known = true,
        public readonly bool $tell = true,
        public readonly array $files = [],
        public readonly ?array $sender = null,
        public readonly bool $said = false,
        public readonly bool $confirmed = false,
    ) {}
}
