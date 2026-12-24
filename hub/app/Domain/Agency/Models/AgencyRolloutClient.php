<?php

declare(strict_types=1);

namespace App\Domain\Agency\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Una mejora en un cliente (0.94.0): qué se hizo, en qué va y cómo estaba antes, para deshacerla. `before` y `after` van cifrados: tienen lo de
 * ese negocio (su teléfono, sus enlaces).
 *
 * @phpstan-type Learned array{do: string, kind: string, title: string, question: string|null, body: string|null}
 *
 * @property string $id
 * @property string $rollout_id
 * @property string $workspace_id
 * @property string $unit
 * @property string $kind
 * @property string $action
 * @property string $status
 * @property string|null $doing
 * @property bool $forced
 * @property string|null $asked_by
 * @property string|null $piece_id
 * @property string|null $piece_name
 * @property list<string>|null $kept
 * @property list<string>|null $notes
 * @property string|null $error
 * @property string|null $ask
 * @property array<string, mixed>|null $before
 * @property array{hold?: bool, created?: list<array{kind: string, id: string}>, later?: array{knowledge?: list<Learned>}, own?: bool, drafted?: bool, said?: string}|null $after
 * @property string|null $after_hash
 * @property int $attempts
 * @property Carbon|null $applied_at
 * @property Carbon|null $published_at
 * @property Carbon|null $undone_at
 * @property Carbon $updated_at
 */
class AgencyRolloutClient extends Model
{
    use HasUlids;

    // Qué se hace en ese cliente.
    public const UPDATE = 'update';

    public const MERGE = 'merge';

    public const REPLACE = 'replace';

    public const ADD = 'add';

    // En qué va.
    public const PENDING = 'pending';

    /** Llegó y falta publicarla. */
    public const DRAFT = 'draft';

    /** Espera que Meta apruebe un mensaje. */
    public const WAITING = 'waiting';

    /** Ya quedó como la nueva. */
    public const LIVE = 'live';

    public const FAILED = 'failed';

    public const SKIPPED = 'skipped';

    public const UNDONE = 'undone';

    // Lo que está en la cola.
    public const APPLY = 'apply';

    public const PUBLISH = 'publish';

    public const UNDO = 'undo';

    /** Las que se pueden deshacer. */
    public const APPLIED = [self::DRAFT, self::WAITING, self::LIVE];

    protected $fillable = ['rollout_id', 'workspace_id', 'unit', 'kind', 'action', 'status', 'doing', 'forced', 'asked_by', 'piece_id', 'piece_name', 'kept', 'notes', 'error', 'ask', 'before', 'after', 'after_hash', 'attempts',
        'applied_at', 'published_at', 'undone_at'];

    protected $attributes = ['status' => self::PENDING, 'attempts' => 0, 'forced' => false];

    protected function casts(): array
    {
        return ['forced' => 'boolean', 'kept' => 'array', 'notes' => 'array', 'before' => 'encrypted:array', 'after' => 'encrypted:array', 'attempts' => 'integer',
            'applied_at' => 'datetime', 'published_at' => 'datetime', 'undone_at' => 'datetime'];
    }

    public function canUndo(): bool
    {
        return in_array($this->status, self::APPLIED, true) && $this->before !== null && $this->applied_at !== null && $this->applied_at->gt(now()->subDays(AgencyRollout::UNDO_DAYS));
    }
}
