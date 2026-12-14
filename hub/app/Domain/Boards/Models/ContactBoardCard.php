<?php

declare(strict_types=1);

namespace App\Domain\Boards\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Una persona en un tablero (0.43.0): una vez por tablero, en una columna y en un lugar de esa columna (`position`, de
 * menor a mayor). Solo IDs: el nombre y el chat se leen al mostrarla.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $board_id
 * @property string $contact_id
 * @property string $column_key
 * @property int $position
 * @property string|null $added_by
 * @property string|null $moved_by
 * @property CarbonInterface|null $moved_at
 * @property CarbonInterface $created_at
 */
class ContactBoardCard extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'bcd';

    /** Personas por tablero: un tablero es para seguir a mano, no una lista de toda la base. */
    public const MAX_PER_BOARD = 2000;

    protected $fillable = ['workspace_id', 'board_id', 'contact_id', 'column_key', 'position', 'added_by', 'moved_by', 'moved_at'];

    protected function casts(): array
    {
        return ['position' => 'integer', 'moved_at' => 'datetime'];
    }
}
