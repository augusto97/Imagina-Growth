<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Says\Models;

use App\Domain\Inbox\Says\PhraseList;
use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Una frase de «Si el cliente dice…» que el negocio usa, y cuánto acierta (0.93.0). Sale de los lugares donde se usa (`PhraseList::sync`).
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $phrase «pide que le devuelvan el dinero»
 * @property string $phrase_key
 * @property string|null $blocked de qué quiere enterarse que no se puede (`SensitiveIdea`)
 * @property CarbonInterface|null $checked_at
 * @property int $hits
 * @property CarbonInterface|null $last_hit_at
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 *
 * @see PhraseList
 */
class MessageCondition extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'mco';

    protected $table = 'message_conditions';

    protected $fillable = ['workspace_id', 'phrase', 'phrase_key', 'blocked', 'checked_at', 'hits', 'last_hit_at'];

    protected function casts(): array
    {
        return ['hits' => 'integer', 'checked_at' => 'datetime', 'last_hit_at' => 'datetime'];
    }
}
