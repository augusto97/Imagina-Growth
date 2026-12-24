<?php

declare(strict_types=1);

namespace App\Domain\Privacy\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Solicitud de un titular (habeas data / ARCO, cumplimiento.md §9). Estados: `pending` → `completed`, y las de borrar pasan
 * por `erasing` (0.84.0): la persona ya no está en MariaDB y falta su actividad en ClickHouse (`EraseActivity`).
 *
 * @property string $id
 * @property string $workspace_id
 * @property string|null $contact_id
 * @property string $kind
 * @property string|null $requester
 * @property string $status
 * @property CarbonInterface|null $due_at
 * @property CarbonInterface|null $completed_at
 * @property array<string, mixed>|null $evidence
 * @property array{contacts?: list<string>, anonymous?: list<string>, files?: list<string>, sheets?: array<string, list<string>>, audit?: bool}|null $erase_pending
 */
class DataRequest extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'dr';

    public const PENDING = 'pending';

    public const ERASING = 'erasing';

    public const COMPLETED = 'completed';

    protected $guarded = [];

    protected $hidden = ['requester', 'erase_pending'];

    protected function casts(): array
    {
        return ['requester' => 'encrypted', 'evidence' => 'array', 'erase_pending' => 'encrypted:array', 'due_at' => 'datetime', 'completed_at' => 'datetime'];
    }
}
