<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Lo que hizo una fila del archivo al traer el embudo de otro programa (0.92.0). Dice de quién es, para poder deshacerla, y guarda
 * la huella de la venta (`ref`) para que el mismo archivo no la traiga dos veces. No guarda ningún dato del archivo en claro.
 *
 * @property int $id
 * @property string $workspace_id
 * @property string $lead_import_id
 * @property int $line
 * @property string|null $ref
 * @property string $outcome created (una venta nueva) | completed (completó la que ya estaba abierta aquí) | joined (quedó anotada en otra)
 * @property string|null $contact_id
 * @property string|null $lead_id
 * @property bool $new_contact
 * @property string|null $lead_mark
 * @property string|null $contact_mark
 * @property array{contact?: array<string, mixed>, lead?: array<string, mixed>, tags?: list<string>}|null $filled
 * @property string|null $undone
 * @property Carbon|null $created_at
 */
class LeadImportRow extends Model
{
    use BelongsToWorkspace;

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['line' => 'integer', 'new_contact' => 'boolean', 'filled' => 'encrypted:array', 'created_at' => 'datetime'];
    }
}
