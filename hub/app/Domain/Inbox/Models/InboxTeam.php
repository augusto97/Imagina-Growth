<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Models;

use App\Support\Cache\RequestMemo;
use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Database\Eloquent\Model;

/**
 * Un equipo de la bandeja (0.39.0): Ventas, Soporte, Cobranza… Las reglas del reparto (`Support\InboxRouting`) y las
 * personas le pasan chats; el equipo los reparte entre sus miembros disponibles por turnos o a quien tiene menos chats
 * abiertos, y si no hay nadie el chat queda en su cola.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $name
 * @property list<string> $member_ids IDs de usuarios; quien ya no atiende la bandeja se ignora al repartir
 * @property string $method round_robin | least_busy
 */
class InboxTeam extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'itm';

    public const METHODS = ['round_robin', 'least_busy'];

    public const MAX_PER_WORKSPACE = 20;

    public const NAME_MAX = 60;

    private const MEMO_BUCKET = 'inbox.team_ids';

    protected $fillable = ['workspace_id', 'name', 'member_ids', 'method'];

    protected function casts(): array
    {
        return ['member_ids' => 'array'];
    }

    /** @return list<string> */
    public function members(): array
    {
        return array_values(array_unique(array_map('strval', (array) $this->member_ids)));
    }

    /**
     * Los equipos de una persona en el espacio de trabajo actual (el *global scope*).
     *
     * @return list<string>
     */
    public static function idsOf(string $userId): array
    {
        // La lista de la bandeja la pide varias veces por petición (la lista y cada conteo): una vez por petición de lectura.
        $current = app(CurrentWorkspace::class);

        return RequestMemo::current()->remember(self::MEMO_BUCKET, ($current->has() ? $current->id() : '-').'|'.$userId,
            fn (): array => array_values(self::query()->whereJsonContains('member_ids', $userId)->pluck('id')->map(fn ($v) => (string) $v)->all()), 16);
    }

    protected static function booted(): void
    {
        $forget = fn () => RequestMemo::current()->forget(self::MEMO_BUCKET);
        static::saved($forget);
        static::deleted($forget);
    }
}
