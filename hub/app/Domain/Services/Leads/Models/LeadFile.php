<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Un archivo de un lead (0.92.0): la copia de uno que llegó al chat, o uno que subió el equipo. Vive en el disco privado (`Close\LeadFiles`).
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $lead_id
 * @property string $contact_id
 * @property string|null $conversation_id de qué chat salió; null si lo subió el equipo
 * @property string|null $message_id
 * @property string|null $added_by
 * @property string $path
 * @property string $name cifrado
 * @property string $mime
 * @property int $size
 * @property string $sha256
 * @property CarbonInterface|null $created_at
 */
class LeadFile extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'lfi';

    public const UPDATED_AT = null;

    protected $fillable = ['workspace_id', 'lead_id', 'contact_id', 'conversation_id', 'message_id', 'added_by', 'path', 'name', 'mime', 'size', 'sha256'];

    protected $hidden = ['path', 'sha256'];

    protected function casts(): array
    {
        return ['name' => 'encrypted', 'size' => 'integer', 'created_at' => 'datetime'];
    }
}
