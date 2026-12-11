<?php

declare(strict_types=1);

namespace App\Domain\Capture\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Un toque a «Recíbelo por WhatsApp» de un popup, un teaser o una ruleta (0.30.0, revisión W3; modelo-de-datos.md
 * §13): el código que va en «(ref: …)» del mensaje prellenado, de qué widget, variante, navegador y página vino, y
 * qué pasó cuando la persona escribió (`pending`, `delivered`, `already` —ya tenía el cupón—, `failed` —no se pudo
 * generar— o `expired` —el widget ya no está—), con el contacto, el mensaje, el cupón y la pregunta de novedades.
 *
 * @property int $id
 * @property string $workspace_id
 * @property string $widget_id
 * @property string $site_id
 * @property string|null $variant
 * @property string $code
 * @property string|null $anonymous_id
 * @property string|null $page_url
 * @property string|null $referral_code
 * @property string $status
 * @property string|null $contact_id
 * @property string|null $message_id
 * @property string|null $coupon_id
 * @property CarbonInterface|null $consent_asked_at
 * @property CarbonInterface|null $consent_granted_at
 * @property CarbonInterface|null $claimed_at
 * @property CarbonInterface $created_at
 */
class WidgetWaClaim extends Model
{
    use BelongsToWorkspace;

    public const UPDATED_AT = null;

    protected $table = 'widget_wa_claims';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'consent_asked_at' => 'datetime',
            'consent_granted_at' => 'datetime',
            'claimed_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }
}
