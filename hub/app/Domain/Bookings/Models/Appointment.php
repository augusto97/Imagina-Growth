<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Models;

use App\Domain\Bookings\Support\ManageToken;
use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;

/**
 * Cita (M18). `reminders`: `{"reminder_24": ISO, "rescheduled": ISO}` (cuándo salió cada
 * recordatorio, por la hora elegida, y el aviso del último cambio de hora). `manage_token` firma el enlace para reprogramar o
 * cancelar sin iniciar sesión: se lee en claro, se guarda cifrado y se busca por
 * `manage_token_hash` (`ManageToken`). Una cita que nació de una hora apartada (0.79.0, `BookingHold`) comparte con ella el
 * `id` y el `manage_token`; `price` y `currency` son lo que valía al agendar.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $contact_id
 * @property string $service_id
 * @property string|null $staff_id
 * @property string|null $lead_id
 * @property CarbonInterface $starts_at
 * @property CarbonInterface $ends_at
 * @property string $status booked | confirmed | rescheduled | cancelled | completed | no_show
 * @property string $channel page | inbox | agent | manual | api
 * @property string|null $manage_token
 * @property string|null $external_calendar_event_id
 * @property string|null $meeting_url enlace de la reunión de Meet o Teams de esta cita (cifrado, 0.60.0)
 * @property string|null $meeting_provider google_meet | teams
 * @property array<string, string>|null $reminders
 * @property string|null $notes
 * @property list<array{id: string, label: string, value: string}>|null $answers respuestas a las preguntas del servicio (cifradas)
 * @property string|null $payment_status null (no se cobraba antes) | waived | paid | refund_due | refunded (0.79.0)
 * @property string|null $price
 * @property string|null $currency
 * @property string|null $payment_link_id
 */
class Appointment extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'ap';

    /** Estados que ocupan el horario. */
    public const ACTIVE = ['booked', 'confirmed', 'rescheduled'];

    public const STATUSES = ['booked', 'confirmed', 'rescheduled', 'cancelled', 'completed', 'no_show'];

    /** Estados del pago de una cita (0.79.0); null: no se cobraba antes. */
    public const PAYMENT_STATUSES = ['waived', 'paid', 'refund_due', 'refunded'];

    protected $fillable = ['workspace_id', 'contact_id', 'service_id', 'staff_id', 'lead_id', 'starts_at', 'ends_at', 'status', 'channel',
        'manage_token', 'external_calendar_event_id', 'meeting_url', 'meeting_provider', 'reminders', 'notes', 'answers',
        'payment_status', 'price', 'currency', 'payment_link_id'];

    protected $hidden = ['manage_token', 'manage_token_hash', 'notes', 'answers', 'meeting_url'];

    protected function casts(): array
    {
        return ['starts_at' => 'datetime', 'ends_at' => 'datetime', 'reminders' => 'array', 'notes' => 'encrypted', 'answers' => 'encrypted:array', 'meeting_url' => 'encrypted',
            'price' => 'decimal:2'];
    }

    /** @return Attribute<string|null, string|null> */
    protected function manageToken(): Attribute
    {
        return Attribute::make(
            get: fn (?string $value) => ManageToken::reveal($value),
            set: fn (?string $value) => $value === null || $value === ''
                ? ['manage_token' => null, 'manage_token_hash' => null]
                : ['manage_token' => ManageToken::seal($value), 'manage_token_hash' => ManageToken::hash($value)],
        );
    }

    public function isActive(): bool
    {
        return in_array($this->status, self::ACTIVE, true);
    }
}
