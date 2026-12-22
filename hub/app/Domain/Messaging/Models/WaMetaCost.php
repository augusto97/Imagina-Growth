<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Lo que Meta dice que cobra por los mensajes de un número de WhatsApp en un mes del negocio (0.80.0). Lo trae
 * `igr:whatsapp:costs` cada noche y «Consumo» lo muestra junto al estimado.
 *
 * @property string $workspace_id
 * @property string $phone solo los números del teléfono
 * @property string $month `Y-m`
 * @property int $messages
 * @property float|null $cost null: Meta no lo muestra (la cuenta paga por medio de un socio)
 * @property string|null $currency
 * @property CarbonInterface $synced_at
 */
class WaMetaCost extends Model
{
    use BelongsToWorkspace;

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['messages' => 'integer', 'cost' => 'float', 'synced_at' => 'datetime'];
    }
}
