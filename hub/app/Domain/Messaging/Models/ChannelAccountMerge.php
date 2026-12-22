<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Una tanda de la unión de dos cuentas del mismo número o página (0.77.0, `JoinSplitAccounts`): los IDs de lo que pasó de
 * `dropped_id` a `kept_id`, sin textos de las conversaciones ni datos de las personas.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $kept_id
 * @property string $dropped_id
 * @property array<string, mixed>|null $snapshot
 * @property CarbonInterface|null $reverted_at
 * @property CarbonInterface|null $created_at
 */
class ChannelAccountMerge extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'cam';

    protected $fillable = ['workspace_id', 'kept_id', 'dropped_id', 'snapshot', 'reverted_at'];

    protected function casts(): array
    {
        return ['snapshot' => 'array', 'reverted_at' => 'datetime'];
    }
}
