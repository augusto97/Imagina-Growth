<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * «Enviar más tarde» (0.32.0, revisión de módulos C7): un mensaje de la bandeja que sale solo a `send_at` por
 * `SendInboxMessage` con la clave `inbox:{conversación}:sched-{id}`. `payload` (cifrado) es lo que se le pasa: `text`,
 * `template_id` y `variables`, o el archivo (`upload`: los datos de `InboxMedia::upload`). Con `part` es lo que falta de uno que
 * salió a medias (0.85.0).
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $conversation_id
 * @property string $user_id
 * @property CarbonInterface $send_at
 * @property string $type text | media | template
 * @property array<string, mixed> $payload
 * @property bool $keep_ai
 * @property bool $cancel_on_reply no sale si el cliente escribe antes (0.84.0)
 * @property string $status scheduled | sending | sent | failed | cancelled
 * @property CarbonInterface|null $locked_until
 * @property int $attempts
 * @property string|null $message_id
 * @property string|null $reason
 * @property CarbonInterface|null $sent_at
 * @property CarbonInterface|null $cancelled_at
 */
class ScheduledInboxMessage extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'ism';

    protected $table = 'inbox_scheduled_messages';

    protected $fillable = ['workspace_id', 'conversation_id', 'user_id', 'send_at', 'type', 'payload', 'keep_ai', 'cancel_on_reply', 'status', 'locked_until', 'attempts', 'message_id', 'reason', 'sent_at', 'cancelled_at'];

    protected function casts(): array
    {
        return [
            'send_at' => 'datetime', 'payload' => 'encrypted:array', 'keep_ai' => 'boolean', 'cancel_on_reply' => 'boolean', 'locked_until' => 'datetime',
            'attempts' => 'integer', 'sent_at' => 'datetime', 'cancelled_at' => 'datetime',
        ];
    }
}
