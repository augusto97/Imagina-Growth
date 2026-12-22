<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Forms\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Un formulario que salió en un chat (0.52.0) y en qué quedó. Su ID público (`cfs_…`) es el `flow_token` que Meta devuelve
 * con la respuesta: así se sabe de qué envío es sin confiar en nada más (`ChatFormReplies`). `data` (cifrado) guarda lo que
 * se le mostró (el servicio y los horarios); `result` solo el desenlace y los IDs de lo que se creó.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string|null $conversation_id null si salió en una plantilla (0.81.0)
 * @property string $contact_id
 * @property string $wa_form_id
 * @property string $kind booking | quote | qualify
 * @property string|null $source_id
 * @property string|null $message_id
 * @property array<string, mixed>|null $data
 * @property string $status sent | answered | failed
 * @property array<string, mixed>|null $result
 * @property string $actor team | ai | auto (una automatización o una campaña, 0.81.0)
 * @property string|null $created_by
 * @property CarbonInterface|null $answered_at
 * @property CarbonInterface|null $created_at
 */
class ChatFormSend extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'cfs';

    public const SENT = 'sent';

    public const ANSWERED = 'answered';

    public const FAILED = 'failed';

    protected $fillable = ['workspace_id', 'conversation_id', 'contact_id', 'wa_form_id', 'kind', 'source_id', 'message_id', 'data', 'status', 'result',
        'actor', 'created_by', 'answered_at'];

    protected $hidden = ['data'];

    protected function casts(): array
    {
        return ['data' => 'encrypted:array', 'result' => 'array', 'answered_at' => 'datetime'];
    }
}
