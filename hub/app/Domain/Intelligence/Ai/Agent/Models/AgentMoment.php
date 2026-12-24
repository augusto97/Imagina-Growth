<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Un aviso del momento (0.93.0, docs/diseno/reglas-y-ritmo.md §4): lo que el agente tiene que saber ahora y deja de valer solo
 * («Hoy cerramos a las 3»). Cómo lo usa: `Moments\AgentMoments`.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $text
 * @property Carbon $ends_at
 * @property string|null $incident_id el problema por el que muchos escribían, si salió de ahí
 * @property string|null $created_by
 * @property Carbon|null $removed_at
 * @property string|null $removed_by
 * @property Carbon $created_at
 * @property Carbon|null $updated_at
 */
class AgentMoment extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'amo';

    protected $table = 'agent_moments';

    protected $fillable = ['workspace_id', 'text', 'ends_at', 'incident_id', 'created_by', 'removed_at', 'removed_by'];

    protected function casts(): array
    {
        return ['ends_at' => 'datetime', 'removed_at' => 'datetime'];
    }

    /** @param Builder<self> $query */
    public function scopeLive(Builder $query, ?CarbonInterface $now = null): void
    {
        $query->whereNull('removed_at')->where('ends_at', '>', $now ?? now());
    }
}
