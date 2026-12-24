<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Varios chats que pasan de una persona a otra, o de la cola a quienes están disponibles (0.88.0, `Actions\TransferChats`).
 *
 * @property string $id
 * @property string $workspace_id
 * @property string|null $from_user_id de quién son los chats; null: esperan sin dueño
 * @property string|null $team_id la cola de ese equipo (solo sin dueño)
 * @property string|null $to_user_id a quién; null: entre quienes están disponibles
 * @property string $status running | done | failed | undoing | undone
 * @property list<string> $conversation_ids los que había al pedirlo, en orden
 * @property int $total
 * @property int $position cuántos se han revisado (al deshacer, cuántos de los que se movieron)
 * @property array<string, array{0: string, 1: int}> $moved por chat, a quién quedó y su línea en la historia (`conversation_events.id`)
 * @property int $moved_count
 * @property int $unplaced los que nadie pudo tomar: nadie disponible o todos en el tope
 * @property int $undone los que volvieron al deshacer
 * @property string $requested_by
 * @property CarbonImmutable|null $finished_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class ChatTransfer extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'itr';

    public const RUNNING = 'running';

    public const DONE = 'done';

    public const FAILED = 'failed';

    public const UNDOING = 'undoing';

    public const UNDONE = 'undone';

    protected $table = 'inbox_transfers';

    protected $fillable = ['workspace_id', 'from_user_id', 'team_id', 'to_user_id', 'status', 'conversation_ids', 'total', 'position', 'moved', 'moved_count', 'unplaced', 'undone', 'requested_by', 'finished_at'];

    protected function casts(): array
    {
        return ['conversation_ids' => 'array', 'moved' => 'array', 'total' => 'integer', 'position' => 'integer', 'moved_count' => 'integer', 'unplaced' => 'integer', 'undone' => 'integer',
            'finished_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }

    /** Sigue moviendo o devolviendo chats. */
    public function working(): bool
    {
        return in_array($this->status, [self::RUNNING, self::UNDOING], true);
    }
}
