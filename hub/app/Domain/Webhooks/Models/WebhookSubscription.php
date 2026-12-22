<?php

declare(strict_types=1);

namespace App\Domain\Webhooks\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Una suscripción de webhooks salientes (M19): a qué URL se mandan qué eventos, firmados
 * con su secreto (`whsec_…`, cifrado en reposo).
 *
 * @property string $id
 * @property string $workspace_id
 * @property string|null $name
 * @property string $url
 * @property list<string> $events eventos exactos (`order.paid`), por prefijo (`order.*`) o `*`
 * @property bool $include_pii
 * @property string|null $preset crm | base | proposals… (integración del ecosistema que la creó)
 * @property string $secret
 * @property string|null $previous_secret el de antes de cambiarlo; sigue firmando hasta `previous_secret_expires_at` (0.81.0)
 * @property Carbon|null $previous_secret_expires_at
 * @property string $status active | failing | paused
 * @property int $consecutive_failures
 * @property Carbon|null $last_success_at
 * @property Carbon|null $failing_since desde el primer fallo sin una respuesta buena después (0.80.0)
 * @property Carbon|null $holding_since desde cuándo se guarda en vez de enviar, porque no responde (0.80.0, `TrackWebhookHealth`)
 * @property Carbon|null $next_probe_at cuándo se vuelve a probar mientras se guarda
 * @property Carbon|null $backlog_since desde cuándo hay entregas guardadas (`WebhookBacklog`); null: ninguna
 * @property Carbon|null $warned_at cuándo se avisó de este corte
 * @property string|null $paused_reason failing (se pausó sola) o null (la pausó una persona)
 * @property string|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class WebhookSubscription extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'whk';

    public const ACTIVE = 'active';

    public const FAILING = 'failing';

    public const PAUSED = 'paused';

    public const PAUSED_BY_FAILURES = 'failing';

    protected $fillable = ['workspace_id', 'name', 'url', 'events', 'include_pii', 'preset', 'secret', 'status', 'consecutive_failures', 'last_success_at', 'created_by'];

    /** Horas que el secreto anterior sigue firmando después de cambiarlo (0.81.0, docs/api-publica.md §9.3). */
    public const PREVIOUS_SECRET_HOURS = 24;

    protected $hidden = ['secret', 'previous_secret'];

    protected function casts(): array
    {
        return [
            'events' => 'array',
            'include_pii' => 'boolean',
            'secret' => 'encrypted',
            'previous_secret' => 'encrypted',
            'previous_secret_expires_at' => 'datetime',
            'consecutive_failures' => 'integer',
            'last_success_at' => 'datetime',
            'failing_since' => 'datetime',
            'holding_since' => 'datetime',
            'next_probe_at' => 'datetime',
            'backlog_since' => 'datetime',
            'warned_at' => 'datetime',
        ];
    }

    /** El secreto anterior mientras siga sirviendo; null fuera de esas horas. */
    public function previousSecret(): ?string
    {
        return $this->previous_secret_expires_at?->isFuture() === true ? $this->previous_secret : null;
    }

    /** ¿Lo que toca enviar se guarda? El sistema que lo recibe no responde, o está en pausa. */
    public function waits(): bool
    {
        return $this->holding_since !== null || $this->status === self::PAUSED;
    }

    public function wants(string $event): bool
    {
        foreach ((array) $this->events as $pattern) {
            if (self::matches((string) $pattern, $event)) {
                return true;
            }
        }

        return false;
    }

    public static function matches(string $pattern, string $event): bool
    {
        if ($pattern === '*' || $pattern === $event) {
            return true;
        }

        return str_ends_with($pattern, '.*') && str_starts_with($event, substr($pattern, 0, -1));
    }
}
