<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Push\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Una suscripción de push web de un comprador (0.57.0, modulos.md M07, cumplimiento.md §10.8): un navegador en un
 * sitio. `endpoint` y `keys` van cifrados (nunca salen en la API ni en los logs); `endpoint_hash` es su HMAC para
 * encontrarla. `contact_id` es null mientras el navegador no sea de nadie conocido; `anonymous_id` es el `aid` del
 * tracker. `consent` es la prueba del permiso (`text`, `page_url` sin consulta, `granted_at`).
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $site_id
 * @property string|null $contact_id
 * @property string|null $anonymous_id
 * @property string $endpoint
 * @property string $endpoint_hash
 * @property array{p256dh?: string, auth?: string} $keys
 * @property string $browser
 * @property string $platform
 * @property string $source
 * @property array{text?: string|null, page_url?: string|null, granted_at?: string}|null $consent
 * @property string $status
 * @property CarbonInterface|null $last_sent_at
 * @property CarbonInterface|null $last_clicked_at
 * @property int $failures
 * @property CarbonInterface|null $ended_at
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 */
class ShopperPushSubscription extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'sps';

    public const STATUSES = ['active', 'expired', 'unsubscribed'];

    protected $guarded = [];

    protected $hidden = ['endpoint', 'endpoint_hash', 'keys'];

    protected $attributes = ['status' => 'active', 'failures' => 0, 'browser' => 'other', 'platform' => 'other'];

    protected function casts(): array
    {
        return [
            'endpoint' => 'encrypted',
            'keys' => 'encrypted:array',
            'consent' => 'array',
            'failures' => 'integer',
            'last_sent_at' => 'datetime',
            'last_clicked_at' => 'datetime',
            'ended_at' => 'datetime',
        ];
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }
}
