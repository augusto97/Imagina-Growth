<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Un destinatario de una campaña (modelo-de-datos.md §12): variante, grupo de
 * control y estado. Estados:
 *
 * - `pending`: espera su hora (`scheduled_for`).
 * - `held`: A/B, espera a que se elija la variante ganadora.
 * - `deferred`: SendPolicy lo aplazó; vuelve a intentarse en `scheduled_for`.
 * - `sent`: el despachador lo encoló (`message_id`).
 * - `denied`: SendPolicy no lo permite (`reason`).
 * - `skipped`: grupo de control, campaña cancelada o pasó su hora límite (`reason`).
 * - `failed`: error al despachar (`reason`), o la tienda no creó su cupón (`coupon_failed`).
 *
 * Con cupón por persona (0.34.0): `coupon_id` es el cupón emitido (se reutiliza si el envío se repite) y
 * `coupon_attempts` cuántas veces falló la tienda al crearlo.
 *
 * @property int $id
 * @property string $workspace_id
 * @property string $campaign_id
 * @property string $contact_id
 * @property string|null $variant
 * @property string|null $coupon_group `coupon` o `plain` si la campaña da el cupón solo a quien lo necesita (0.94.0)
 * @property bool $is_holdout
 * @property string $status
 * @property string|null $reason
 * @property CarbonInterface|null $scheduled_for
 * @property string|null $message_id
 * @property string|null $coupon_id
 * @property int $coupon_attempts
 * @property int $attempts cuántas veces falló algo inesperado al preparar su mensaje (0.78.0)
 */
class CampaignRecipient extends Model
{
    use BelongsToWorkspace;

    public const PENDING = 'pending';

    public const HELD = 'held';

    public const DEFERRED = 'deferred';

    public const SENT = 'sent';

    public const DENIED = 'denied';

    public const SKIPPED = 'skipped';

    public const FAILED = 'failed';

    protected $fillable = ['workspace_id', 'campaign_id', 'contact_id', 'variant', 'coupon_group', 'is_holdout', 'status', 'reason', 'scheduled_for', 'message_id', 'coupon_id', 'coupon_attempts', 'attempts'];

    protected function casts(): array
    {
        return [
            'is_holdout' => 'boolean',
            'scheduled_for' => 'datetime',
            'coupon_attempts' => 'integer',
            'attempts' => 'integer',
        ];
    }
}
