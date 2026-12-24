<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * «Recuérdame» en un chat (0.32.0, revisión de módulos C7): a `remind_at` el chat sube en la bandeja y quien lo pidió
 * recibe un aviso (`ChatReminders::fire`). Con `cancel_on_reply` se cancela solo si el cliente escribe antes. Con `snooze` (0.88.0,
 * «Posponer», `Actions\SnoozeChat`) el chat está en espera hasta esa hora.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $conversation_id
 * @property string $user_id
 * @property CarbonInterface $remind_at
 * @property bool $cancel_on_reply
 * @property bool $snooze
 * @property string|null $note
 * @property string $status pending | done | cancelled
 * @property string|null $cancel_reason manual | replied | replaced (0.88.0: pospusieron el chat otra vez)
 * @property CarbonInterface|null $fired_at
 * @property CarbonInterface|null $cancelled_at
 */
class InboxReminder extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'irm';

    protected $fillable = ['workspace_id', 'conversation_id', 'user_id', 'remind_at', 'cancel_on_reply', 'snooze', 'note', 'status', 'cancel_reason', 'fired_at', 'cancelled_at'];

    protected function casts(): array
    {
        return [
            'remind_at' => 'datetime', 'cancel_on_reply' => 'boolean', 'snooze' => 'boolean', 'note' => 'encrypted',
            'fired_at' => 'datetime', 'cancelled_at' => 'datetime',
        ];
    }
}
