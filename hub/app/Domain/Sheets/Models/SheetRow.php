<?php

declare(strict_types=1);

namespace App\Domain\Sheets\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Un registro que se guarda en una hoja (0.90.0): su lugar en la cola y qué se sabe de su fila. Nunca lleva datos de la persona: `hash`
 * es la huella de lo último que se escribió, con la clave de la app.
 *
 * @property int $id
 * @property string $workspace_id
 * @property string $link_id
 * @property string $record
 * @property string $record_id
 * @property string|null $contact_id
 * @property string $state new | sending | written | gone
 * @property bool $pending
 * @property bool $old
 * @property string|null $erase deleted | merged | person: hay que vaciar la fila (o quitarle la persona), también en una hoja en pausa
 * @property int $rev
 * @property string|null $hash
 * @property string|null $claim
 * @property Carbon|null $sent_at
 * @property Carbon|null $written_at
 * @property Carbon|null $created_at
 */
final class SheetRow extends Model
{
    use BelongsToWorkspace;

    public const UPDATED_AT = null;

    protected $table = 'sheet_rows';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['pending' => 'boolean', 'old' => 'boolean', 'rev' => 'integer', 'sent_at' => 'datetime', 'written_at' => 'datetime', 'created_at' => 'datetime'];
    }
}
