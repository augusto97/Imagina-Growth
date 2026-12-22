<?php

declare(strict_types=1);

namespace App\Domain\Capture\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Lo que respondió una persona en un formulario del sitio (0.75.0): cada pregunta con su respuesta, cifrado (`data`). La
 * supresión del contacto lo borra (cumplimiento.md §9).
 *
 * @property string $id
 * @property string $workspace_id
 * @property string|null $site_id
 * @property string $contact_id
 * @property string|null $lead_id
 * @property string $event_id
 * @property string $form_plugin
 * @property string $form_id
 * @property string|null $form_name
 * @property string|null $page_path
 * @property list<array{key: string, question: string, answer: string}> $data
 * @property CarbonInterface $created_at
 */
class FormSubmission extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'fs';

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'data' => 'encrypted:array',
            'created_at' => 'datetime',
        ];
    }
}
