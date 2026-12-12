<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Calls\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Un «¿Te podemos llamar?» que salió (0.36.0, docs/diseno/llamadas-whatsapp.md §3.2): el mensaje interactivo de Meta
 * dentro de la ventana de 24 h (`interactive`) o una plantilla con el botón de permiso fuera de ella (`template`), y la
 * respuesta. Cuenta para los topes de Meta (1 cada 24 h y 2 cada 7 días por persona). Lo pide siempre una persona del
 * equipo: la IA nunca pide el permiso.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $channel_account_id
 * @property string $contact_id
 * @property string|null $conversation_id
 * @property string|null $requested_by
 * @property string $via interactive | template
 * @property string|null $message_id el ID público del mensaje que lo pidió (`msg_…`)
 * @property CarbonInterface $sent_at
 * @property string|null $response accepted | rejected
 * @property CarbonInterface|null $responded_at
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 */
class CallPermissionRequest extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'cpr';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'sent_at' => 'datetime',
            'responded_at' => 'datetime',
        ];
    }
}
