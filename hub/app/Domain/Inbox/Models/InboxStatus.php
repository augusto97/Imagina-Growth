<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * En qué anda una persona que atiende (0.88.0, docs/diseno/equipo-en-orden.md §6): Disponible, En pausa, Almuerzo, En reunión,
 * No disponible o Ausente (la pone la app). Una fila por persona y negocio que se reemplaza: **no hay historial de pausas**. La
 * regla de cada estado está en `Support\TeamStatus` y solo la cambia `Actions\SetInboxStatus`.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $user_id
 * @property string $status available | pause | lunch | meeting | off | absent
 * @property CarbonImmutable|null $back_at a qué hora dijo que volvía (pause, lunch y meeting)
 * @property string|null $set_by quién lo puso: ella, alguien que administra o null si fue la app
 * @property CarbonImmutable|null $since desde cuándo vale lo de ahora
 */
class InboxStatus extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'ist';

    protected $fillable = ['workspace_id', 'user_id', 'status', 'back_at', 'set_by', 'since'];

    protected function casts(): array
    {
        return ['back_at' => 'immutable_datetime', 'since' => 'immutable_datetime'];
    }
}
