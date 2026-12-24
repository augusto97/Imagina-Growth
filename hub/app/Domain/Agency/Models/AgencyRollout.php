<?php

declare(strict_types=1);

namespace App\Domain\Agency\Models;

use App\Support\Ids\HasPrefixedUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Una mejora que se lleva a varios clientes (0.94.0, docs/diseno/para-la-agencia.md §2): qué versión, quién y qué pasó en cada uno.
 *
 * @property string $id
 * @property string $account_id
 * @property string|null $template_id
 * @property string $name
 * @property string $kind
 * @property int $version
 * @property bool $publish
 * @property list<string>|null $summary
 * @property string|null $created_by
 * @property Carbon $created_at
 */
class AgencyRollout extends Model
{
    use HasPrefixedUlid;

    public const ID_PREFIX = 'aro';

    /** Cuánto tiempo se puede deshacer. */
    public const UNDO_DAYS = 7;

    protected $fillable = ['account_id', 'template_id', 'name', 'kind', 'version', 'publish', 'summary', 'created_by'];

    protected function casts(): array
    {
        return ['version' => 'integer', 'publish' => 'boolean', 'summary' => 'array'];
    }

    /** @return HasMany<AgencyRolloutClient, $this> */
    public function clients(): HasMany
    {
        return $this->hasMany(AgencyRolloutClient::class, 'rollout_id');
    }
}
