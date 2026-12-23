<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * La historia de un lead. Las notas guardan el texto cifrado en `data.body`.
 *
 * @property int $id
 * @property string $workspace_id
 * @property string $lead_id
 * @property string $kind created | stage | stage_undone | note | score | alert | owner | message | value | proposal
 * @property string $actor usuario | system | ai
 * @property array<string, mixed>|null $data
 * @property Carbon $created_at
 */
class LeadActivity extends Model
{
    use BelongsToWorkspace;

    public const UPDATED_AT = null;

    /** Los cambios de etapa, también el que se deshizo (0.84.0): la cuenta de los dos hace único el ID de cada evento. */
    public const MOVES = ['stage', 'stage_undone'];

    protected $fillable = ['workspace_id', 'lead_id', 'kind', 'actor', 'data', 'created_at'];

    protected function casts(): array
    {
        return ['data' => 'array', 'created_at' => 'datetime'];
    }

    /** @param array<string, mixed> $data */
    public static function log(Lead $lead, string $kind, string $actor, array $data = [], ?CarbonInterface $at = null): self
    {
        return self::query()->create([
            'workspace_id' => $lead->workspace_id, 'lead_id' => $lead->id, 'kind' => $kind, 'actor' => mb_substr($actor, 0, 32),
            'data' => $data === [] ? null : $data, 'created_at' => $at ?? now(),
        ]);
    }
}
