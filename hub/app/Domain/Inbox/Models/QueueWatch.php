<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * «Avísame» (0.88.0, `Actions\WatchQueue`): esta persona quiere un aviso cuando `chats` clientes lleven más de `minutes` minutos
 * esperando. La fila existe si está prendido.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $user_id
 * @property int $chats
 * @property int $minutes
 * @property CarbonImmutable|null $notified_at
 */
class QueueWatch extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'iqw';

    public const CHATS = 5;

    public const MINUTES = 15;

    public const CHATS_MAX = 100;

    public const MINUTES_MIN = 5;

    public const MINUTES_MAX = 240;

    protected $table = 'inbox_queue_watches';

    protected $fillable = ['workspace_id', 'user_id', 'chats', 'minutes', 'notified_at'];

    protected function casts(): array
    {
        return ['chats' => 'integer', 'minutes' => 'integer', 'notified_at' => 'immutable_datetime'];
    }
}
