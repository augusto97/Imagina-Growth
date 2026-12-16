<?php

declare(strict_types=1);

namespace App\Domain\ImaginaBase\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Qué registro de Base es cada contacto, lead o pedido (0.64.0). `field_hashes` guarda una huella por campo
 * (`{clave@campo: huella}`) de lo último que quedó igual en los dos lados: se manda solo lo que cambió y un cambio que
 * vuelve de Base igual a lo que mandamos no se aplica dos veces.
 *
 * `error = deleted_in_base` (`DELETED`) marca un registro que alguien borró en Base: no se vuelve a crear hasta
 * «Volver a enviar».
 *
 * @property int $id
 * @property string $workspace_id
 * @property string $sync_id
 * @property string $source_id
 * @property int|null $record_id
 * @property array<string, string>|null $field_hashes
 * @property string $origin growth | base
 * @property CarbonInterface|null $synced_at
 * @property string|null $error
 * @property CarbonInterface|null $failed_at
 * @property int $failures
 */
class BaseRecord extends Model
{
    use BelongsToWorkspace;

    public const DELETED = 'deleted_in_base';

    public $timestamps = false;

    protected $fillable = ['workspace_id', 'sync_id', 'source_id', 'record_id', 'field_hashes', 'origin', 'synced_at', 'error', 'failed_at', 'failures'];

    protected function casts(): array
    {
        return [
            'record_id' => 'integer',
            'field_hashes' => 'array',
            'synced_at' => 'datetime',
            'failed_at' => 'datetime',
            'failures' => 'integer',
        ];
    }
}
