<?php

declare(strict_types=1);

namespace App\Domain\Contacts\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Dos contactos que alguien del equipo dijo que no son la misma persona (0.33.0, K15): `PossibleDuplicates` no los
 * vuelve a sugerir. El par va ordenado (`contact_id` < `other_id`).
 *
 * @property int $id
 * @property string $workspace_id
 * @property string $contact_id
 * @property string $other_id
 * @property string|null $user_id
 * @property CarbonInterface|null $created_at
 */
class ContactNotDuplicate extends Model
{
    use BelongsToWorkspace;

    public const UPDATED_AT = null;

    protected $guarded = [];

    /** @return array{string, string} el par en orden */
    public static function pair(string $a, string $b): array
    {
        return strcmp($a, $b) < 0 ? [$a, $b] : [$b, $a];
    }
}
