<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;

/**
 * Respuesta rápida de la bandeja: se inserta escribiendo `/atajo` en el chat. Desde la 0.32.0 (C6) el texto lleva datos
 * del contacto del chat (`{{ contacto.nombre }}`, `Support\QuickReplyContent`), un archivo y la ubicación del local.
 * Desde la 0.88.0, «Y además»: lo que se hace con el chat después de enviarla (`Support\QuickReplySteps`); con pasos puede ir sin texto.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $shortcut
 * @property string $title
 * @property string $body
 * @property array{path: string, name: string, kind: string, mime: string, size: int}|null $attachment
 * @property array{lat: float, lng: float, name?: string, address?: string}|null $location
 * @property list<array<string, mixed>>|null $steps
 * @property string|null $created_by
 */
class QuickReply extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'qr';

    /** «Responderles a todos» (0.93.0): el mensaje se escribió para los que escriben por este problema (`chat_incidents.id`). No se guarda aquí. */
    public ?string $incident = null;

    protected $fillable = ['workspace_id', 'shortcut', 'title', 'body', 'attachment', 'location', 'steps', 'created_by'];

    protected function casts(): array
    {
        return ['attachment' => 'array', 'location' => 'array', 'steps' => 'array'];
    }

    /** ¿Lleva algo que enviar? Si no, es una acción: sus pasos corren de una vez. */
    public function hasMessage(): bool
    {
        return trim((string) $this->body) !== '' || $this->attachment !== null || $this->location !== null;
    }
}
