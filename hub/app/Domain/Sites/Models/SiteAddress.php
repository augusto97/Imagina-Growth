<?php

declare(strict_types=1);

namespace App\Domain\Sites\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Otra dirección desde la que llegaron datos con las claves de una tienda (0.84.0, docs/api-connector.md §4.3).
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $site_id
 * @property string $address
 * @property string $address_key
 * @property string $url
 * @property string|null $environment
 * @property string $status
 * @property int $held_events
 * @property int $held_bytes
 * @property int $lost_events
 * @property Carbon|null $lost_from
 * @property Carbon $first_seen_at
 * @property Carbon|null $last_seen_at
 * @property Carbon|null $former_at
 * @property Carbon|null $alerted_at
 * @property Carbon|null $decided_at
 * @property string|null $decided_by
 * @property bool $no_auto
 */
class SiteAddress extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'sad';

    /** Sin respuesta: lo que llega se guarda aparte. */
    public const PENDING = 'pending';

    /** Copia de prueba (o la tienda vieja que ya no se usa): no entra nada. */
    public const COPY = 'copy';

    /** También es la tienda (otro idioma o país): entra todo. */
    public const ALLOWED = 'allowed';

    /** La tienda se mudó aquí. */
    public const CURRENT = 'current';

    /** La que tenía antes de mudarse. */
    public const FORMER = 'former';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'held_events' => 'integer', 'held_bytes' => 'integer', 'lost_events' => 'integer',
            'lost_from' => 'datetime', 'first_seen_at' => 'datetime', 'last_seen_at' => 'datetime', 'former_at' => 'datetime',
            'alerted_at' => 'datetime', 'decided_at' => 'datetime', 'no_auto' => 'boolean',
        ];
    }

    public function isCopy(): bool
    {
        return $this->status === self::COPY;
    }
}
