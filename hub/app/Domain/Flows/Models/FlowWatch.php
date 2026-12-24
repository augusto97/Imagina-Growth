<?php

declare(strict_types=1);

namespace App\Domain\Flows\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Una automatización prendida que empieza «Cuando algo no pasa» (0.93.0). La fila la crea y la borra sola `Watches\WatchList` al encender,
 * pausar o cambiar la automatización: nadie más la escribe.
 *
 * @property string $flow_id
 * @property string $workspace_id
 * @property string $moment
 * @property string $signature
 * @property CarbonInterface|null $counts_from solo entra lo que cumple su tiempo después; null: también lo que ya estaba así
 * @property CarbonInterface $next_at cuándo toca volver a mirarla
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 */
class FlowWatch extends Model
{
    use BelongsToWorkspace;

    protected $primaryKey = 'flow_id';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = ['flow_id', 'workspace_id', 'moment', 'signature', 'counts_from', 'next_at'];

    protected function casts(): array
    {
        return ['counts_from' => 'datetime', 'next_at' => 'datetime'];
    }
}
