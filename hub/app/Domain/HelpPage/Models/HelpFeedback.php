<?php

declare(strict_types=1);

namespace App\Domain\HelpPage\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Lo que pasa en la página de ayuda, sumado por día y sin nada de la persona (0.91.0, modelo-de-datos.md «La página de ayuda»). Lo escribe `RecordHelpFeedback`.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $day
 * @property string $kind search | yes | no
 * @property string $ref la respuesta (`kns_…` o `profile:shipping`); vacío en una búsqueda
 * @property string|null $query lo que buscaba, cifrado
 * @property string $query_hash
 * @property int $times
 * @property Carbon|null $last_at
 * @property Carbon|null $done_at ya la contestaron o la quitaron de la lista
 */
class HelpFeedback extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'hfb';

    /** Buscó y no encontró. */
    public const SEARCH = 'search';

    public const YES = 'yes';

    public const NO = 'no';

    public $timestamps = false;

    protected $table = 'help_feedback';

    protected $fillable = ['workspace_id', 'day', 'kind', 'ref', 'query', 'query_hash', 'times', 'last_at', 'done_at'];

    protected function casts(): array
    {
        return ['query' => 'encrypted', 'times' => 'integer', 'last_at' => 'datetime', 'done_at' => 'datetime'];
    }
}
