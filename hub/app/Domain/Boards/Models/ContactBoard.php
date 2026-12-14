<?php

declare(strict_types=1);

namespace App\Domain\Boards\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

/**
 * Un tablero con columnas propias (0.43.0): lo arma un asesor con los nombres y el orden que quiera. `Support\BoardColumns`
 * es la regla de las columnas; las personas están en `ContactBoardCard`.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $name
 * @property list<array{key: string, label: string, color: string}> $columns
 * @property bool $shared
 * @property string|null $created_by
 */
class ContactBoard extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'brd';

    public const MAX_PER_WORKSPACE = 50;

    public const NAME_MAX = 60;

    protected $fillable = ['workspace_id', 'name', 'columns', 'shared', 'created_by'];

    protected function casts(): array
    {
        return ['columns' => 'array', 'shared' => 'boolean'];
    }

    /**
     * Los tableros que ve una persona: los compartidos y los suyos.
     *
     * @param  Builder<ContactBoard>  $query
     * @return Builder<ContactBoard>
     */
    public static function visibleTo(Builder $query, string $userId): Builder
    {
        return $query->where(fn (Builder $w) => $w->where('shared', true)->orWhere('created_by', $userId));
    }

    /** ¿Puede cambiar el nombre, las columnas o borrarlo? Quien lo creó o quien administra la bandeja. */
    public function editableBy(string $userId): bool
    {
        return $this->created_by === $userId || Gate::allows('ws.manageInbox');
    }

    /** @return list<string> */
    public function columnKeys(): array
    {
        return array_values(array_map(fn (array $c) => (string) $c['key'], (array) $this->columns));
    }

    /** @return array{key: string, label: string, color: string}|null */
    public function column(string $key): ?array
    {
        foreach ((array) $this->columns as $c) {
            if ($c['key'] === $key) {
                return $c;
            }
        }

        return null;
    }
}
