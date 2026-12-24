<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Comments\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Cómo responde la IA en los comentarios de las redes (0.86.0): una fila por espacio de trabajo. La forma, los topes y los
 * valores de fábrica los dice `CommentStyle`; aquí solo se guardan, cifrados.
 *
 * @property string $id
 * @property string $workspace_id
 * @property array<string, mixed> $settings
 * @property string|null $updated_by
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 */
class CommentAiStyle extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'cas';

    protected $fillable = ['workspace_id', 'settings', 'updated_by'];

    protected $hidden = ['settings'];

    protected function casts(): array
    {
        return ['settings' => 'encrypted:array'];
    }
}
