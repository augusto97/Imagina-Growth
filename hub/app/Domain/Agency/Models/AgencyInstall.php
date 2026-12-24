<?php

declare(strict_types=1);

namespace App\Domain\Agency\Models;

use App\Support\Ids\HasPrefixedUlid;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Una pieza de un cliente que vino de una plantilla de la agencia (0.94.0, docs/diseno/para-la-agencia.md §7): en qué versión y cómo quedó al
 * llegar. La lleva `Rollout\Installs`.
 *
 * No usa `BelongsToWorkspace`: es de la agencia y se mira para varios clientes a la vez. Siempre se consulta con su cuenta (`ofAccount`), que
 * además exige que el negocio siga siendo de ella.
 *
 * @property string $id
 * @property string $account_id
 * @property string $template_id
 * @property string $workspace_id
 * @property string $unit
 * @property string $kind
 * @property string|null $piece_id
 * @property int $version
 * @property array<string, string|null>|null $delta
 * @property array<string, string>|null $aliases
 * @property array<string, mixed>|null $names
 * @property Carbon|null $detached_at
 * @property string|null $stamp
 * @property bool|null $changed
 * @property array{templates?: list<string>, segments?: list<string>}|null $uses
 * @property Carbon|null $checked_at
 */
class AgencyInstall extends Model
{
    use HasPrefixedUlid;

    public const ID_PREFIX = 'agi';

    protected $fillable = ['account_id', 'template_id', 'workspace_id', 'unit', 'kind', 'piece_id', 'version', 'delta', 'aliases', 'names', 'detached_at', 'stamp', 'changed', 'uses', 'checked_at'];

    protected function casts(): array
    {
        return ['version' => 'integer', 'delta' => 'array', 'aliases' => 'array', 'names' => 'encrypted:array', 'detached_at' => 'datetime', 'changed' => 'boolean', 'uses' => 'array', 'checked_at' => 'datetime'];
    }

    /**
     * Las de una cuenta, solo en negocios que siguen siendo suyos.
     *
     * @param  Builder<AgencyInstall>  $query
     */
    public function scopeOfAccount(Builder $query, string $accountId): void
    {
        $query->where('agency_installs.account_id', $accountId)
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('workspaces')->whereColumn('workspaces.id', 'agency_installs.workspace_id')->where('workspaces.account_id', $accountId));
    }
}
