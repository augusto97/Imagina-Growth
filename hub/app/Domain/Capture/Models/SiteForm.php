<?php

declare(strict_types=1);

namespace App\Domain\Capture\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Un formulario del sitio que ya mandó envíos (0.75.0): sus preguntas (sin respuestas) y cuáles eligió el negocio no
 * guardar (`skip`, las claves).
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $site_id
 * @property string $form_plugin
 * @property string $form_id
 * @property string|null $name
 * @property list<array{key: string, label: string}>|null $questions
 * @property list<string>|null $skip
 * @property CarbonInterface|null $last_at
 */
class SiteForm extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'sf';

    /** Tope de preguntas y de formularios por sitio: un envío raro por la API no llena la tabla. */
    public const MAX_QUESTIONS = 60;

    public const MAX_PER_SITE = 200;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'questions' => 'array',
            'skip' => 'array',
            'last_at' => 'datetime',
        ];
    }
}
