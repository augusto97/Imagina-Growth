<?php

declare(strict_types=1);

namespace App\Domain\Cases\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Un archivo de un caso (0.91.0): vive en el disco privado (`CaseFiles`) y siempre se baja como descarga.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $case_id
 * @property string|null $event_id el paso de la historia con el que llegó
 * @property string $actor customer | team | agent
 * @property string|null $user_id
 * @property bool $visible el cliente lo ve en su página
 * @property string $path
 * @property string $name cifrado
 * @property string $mime
 * @property int $size
 * @property CarbonInterface|null $created_at
 */
class SupportCaseFile extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'cfi';

    public const UPDATED_AT = null;

    protected $fillable = ['workspace_id', 'case_id', 'event_id', 'actor', 'user_id', 'visible', 'path', 'name', 'mime', 'size'];

    protected $hidden = ['path'];

    protected function casts(): array
    {
        return ['visible' => 'boolean', 'name' => 'encrypted', 'size' => 'integer', 'created_at' => 'datetime'];
    }

    public function isImage(): bool
    {
        return str_starts_with($this->mime, 'image/');
    }
}
