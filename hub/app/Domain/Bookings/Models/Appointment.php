<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Models;

use App\Domain\Bookings\Support\ManageToken;
use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;

/**
 * Cita (M18). `reminders`: `{"reminder_24": ISO, "rescheduled": ISO}` (cuándo salió cada
 * recordatorio, por la hora elegida, y el aviso del último cambio de hora). `manage_token` firma el enlace para reprogramar o
 * cancelar sin iniciar sesión: se lee en claro, se guarda cifrado y se busca por
 * `manage_token_hash` (`ManageToken`). Una cita que nació de una hora apartada (0.79.0, `BookingHold`) comparte con ella el
 * `id` y el `manage_token`; `price` y `currency` son lo que valía al agendar. Si se reservó con un anticipo (0.82.0), `price`
 * es lo que se pagó para reservar, `total` lo que vale y `balance_*` lo que falta: esas cuatro las escribe solo `BalanceBook`.
 * Si gastó una sesión de un paquete (0.83.0), `payment_status` es `package`, `package_purchase_id` dice de cuál y no lleva precio: la venta
 * ya contó al comprar el paquete. Si la sesión vuelve al cancelarla, sigue siendo `package` (lo dice el libro, `PackageMovement`).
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
 * @property CarbonInterface|null $calendar_start_at la hora que Growth escribió por última vez en el calendario de quien atiende (0.80.0)
 * @property array{kind: string, start: string|null, end: string|null, at: string}|null $calendar_change la persona movió (`moved`) o
 *                                                                                                       borró (`deleted`) la cita en su calendario y falta decidir (`CalendarChanges`)
 * @property CarbonInterface|null $calendar_invited_at cuándo se invitó al cliente y a quien atiende al evento (0.80.0, `InviteAppointmentGuests`)
 * @property array<string, string>|null $reminders
 * @property string|null $notes
 * @property list<array{id: string, label: string, value: string}>|null $answers respuestas a las preguntas del servicio (cifradas)
 * @property string|null $payment_status null (no se cobraba antes) | waived | paid | refund_due | refunded (0.79.0) | package (0.83.0)
 * @property string|null $price
 * @property string|null $currency
 * @property string|null $payment_link_id
 * @property string|null $package_purchase_id la compra del paquete del que salió su sesión (0.83.0)
 * @property string|null $total el precio completo; null: no hubo anticipo (0.82.0)
 * @property string $balance_due lo que falta por cobrar
 * @property string $balance_paid lo que ya se pagó del saldo
 * @property string $balance_waived lo que el negocio decidió no cobrar
 * @property string|null $refunded_amount lo que se devolvió a medias de sus pagos que siguen recibidos (0.84.0, lo escribe `BalanceBook`)
 * @property string|null $refund_agreed cuánto acordó el equipo devolverle en total al cancelarla (0.85.0); null: todo (`RefundPolicy::owed`)
 */
class Appointment extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'ap';

    /** Estados que ocupan el horario. */
    public const ACTIVE = ['booked', 'confirmed', 'rescheduled'];

    public const STATUSES = ['booked', 'confirmed', 'rescheduled', 'cancelled', 'completed', 'no_show'];

    /** Estados del pago de una cita (0.79.0); null: no se cobraba antes. `package` (0.83.0): usó una sesión de su paquete. */
    public const PAYMENT_STATUSES = ['waived', 'paid', 'refund_due', 'refunded', 'package'];

    /** Lo mismo que la base: una cita recién creada ya trae su saldo sin volver a leerla. */
    protected $attributes = ['balance_due' => 0, 'balance_paid' => 0, 'balance_waived' => 0];

    protected $fillable = ['workspace_id', 'contact_id', 'service_id', 'staff_id', 'lead_id', 'starts_at', 'ends_at', 'status', 'channel',
        'manage_token', 'external_calendar_event_id', 'meeting_url', 'meeting_provider', 'reminders', 'notes', 'answers',
        'payment_status', 'price', 'currency', 'payment_link_id', 'package_purchase_id', 'total', 'calendar_start_at', 'calendar_change', 'calendar_invited_at'];

    protected $hidden = ['manage_token', 'manage_token_hash', 'notes', 'answers', 'meeting_url'];

    protected function casts(): array
    {
        return ['starts_at' => 'datetime', 'ends_at' => 'datetime', 'reminders' => 'array', 'notes' => 'encrypted', 'answers' => 'encrypted:array', 'meeting_url' => 'encrypted',
            'price' => 'decimal:2', 'total' => 'decimal:2', 'balance_due' => 'decimal:2', 'balance_paid' => 'decimal:2', 'balance_waived' => 'decimal:2', 'refunded_amount' => 'decimal:2', 'refund_agreed' => 'decimal:2',
            'calendar_start_at' => 'datetime', 'calendar_change' => 'array', 'calendar_invited_at' => 'datetime'];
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

    /** ¿Se reservó con una parte del precio (0.82.0)? */
    public function hasDeposit(): bool
    {
        return $this->total !== null;
    }

    /** Al borrar el evento en Outlook se fue su reunión de Teams: si la cita sigue, el cliente necesita otro enlace (0.80.0). */
    public function needsNewMeeting(): bool
    {
        return ($this->calendar_change['kind'] ?? null) === 'deleted' && $this->meeting_provider === 'teams' && $this->meeting_url !== null;
    }

    /** ¿Ese rato ocupado del calendario es el evento de esta misma cita, a su hora o a donde lo movió la persona (0.80.0)? */
    public function isOwnEvent(CarbonInterface $start, CarbonInterface $end): bool
    {
        $moved = $this->calendar_change;

        return ($start->equalTo($this->starts_at) && $end->equalTo($this->ends_at))
            || (isset($moved['start'], $moved['end']) && $start->equalTo(CarbonImmutable::parse($moved['start'])) && $end->equalTo(CarbonImmutable::parse($moved['end'])));
    }
}
