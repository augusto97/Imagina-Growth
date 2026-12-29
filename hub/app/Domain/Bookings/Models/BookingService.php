<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Money\PlusTax;
use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Servicio que se puede reservar (M18). `buffer_min` es el tiempo libre después de la cita y `buffer_before_min` el de
 * antes (0.59.0); `location_detail` dice dónde: la dirección (presencial), el enlace de la videollamada (en línea, solo
 * se muestra a quien ya agendó), el número (teléfono) o una nota (WhatsApp). `questions` son las preguntas propias que
 * se hacen al reservar en la página (`questionList`). `meeting_provider` (0.60.0) crea en cada cita en línea su propio
 * enlace de Google Meet o de Microsoft Teams en el calendario de quien atiende (`MeetingLinks`); el enlace fijo de
 * `location_detail` queda de respaldo.
 *
 * Reglas (0.79.0, docs/diseno/acciones-chat-citas-pago.md §3.1 y §10): quién puede reservarlo, dónde se muestra, cuántas
 * veces y si se paga antes. Solo las interpreta `Rules\BookingRules`; nadie más las lee para decidir. Desde la 0.82.0, un
 * servicio que se paga antes puede reservarse con una parte (`deposit_type`, `Rules\DepositAmount`).
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $name
 * @property string $slug
 * @property string|null $description
 * @property int $duration_min
 * @property int $buffer_min
 * @property int $buffer_before_min
 * @property string|null $price
 * @property bool $plus_tax su precio se muestra con «+ IVA» (0.98.0); se cobra el precio tal cual
 * @property string $location onsite | online | phone | whatsapp
 * @property string|null $color
 * @property string|null $location_detail
 * @property string|null $meeting_provider google_meet | teams
 * @property list<string>|null $staff_ids
 * @property int $min_notice_hours
 * @property int $max_days_ahead
 * @property int|null $slot_interval_min
 * @property int|null $max_per_day
 * @property list<array<string, mixed>>|null $questions
 * @property bool $active
 * @property string $access public | restricted
 * @property array{tags?: list<string>, segments?: list<string>}|null $access_rule quién puede si es `restricted` (basta con cumplir una)
 * @property bool $on_page se muestra en la página de reservas
 * @property bool $on_chat lo ofrecen el agente y las acciones del chat
 * @property string|null $offer_when cuándo ofrecerlo (para el agente)
 * @property int|null $max_per_contact
 * @property int|null $max_per_contact_days null: el máximo es en total
 * @property string $payment_mode none | before
 * @property int $hold_minutes cuánto se guarda la hora mientras paga
 * @property array{tags?: list<string>, segments?: list<string>}|null $free_rule quién no lo paga
 * @property string|null $payment_account_id null: la cuenta de cobros preferida
 * @property int|null $refund_hours se devuelve si cancela con esas horas o más; null: no se devuelve
 * @property string $deposit_type full (todo) | percent | fixed: cuánto se paga para reservar (0.82.0)
 * @property string|null $deposit_value el porcentaje (10 a 90) o el valor fijo; null con `full`
 */
class BookingService extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'bs';

    public const LOCATIONS = ['onsite', 'online', 'phone', 'whatsapp'];

    public const QUESTION_TYPES = ['text', 'textarea', 'select'];

    /** Reuniones que se crean solas en cada cita en línea (0.60.0). */
    public const MEETING_PROVIDERS = ['google_meet', 'teams'];

    /** Quién puede reservarlo (0.79.0): cualquiera o solo quien cumple `access_rule`. */
    public const ACCESS = ['public', 'restricted'];

    /** Cuándo se paga (0.79.0): no se cobra al agendar o se paga antes. */
    public const PAYMENT_MODES = ['none', 'before'];

    /** Cuánto se paga para reservar (0.82.0): todo, un porcentaje del precio o un valor fijo. */
    public const DEPOSIT_TYPES = ['full', 'percent', 'fixed'];

    /** El porcentaje que se puede pedir de anticipo. */
    public const DEPOSIT_PERCENT = [10, 90];

    /** Minutos para pagar de fábrica (0.79.0). */
    public const HOLD_MINUTES = 30;

    /** Lo que se puede dar para pagar: de 15 minutos a un día (0.79.0). */
    public const HOLD_OPTIONS = [15, 30, 60, 180, 1440];

    /** Direcciones de la página que no son de un servicio (0.79.0): el enlace personal, pedirlo y las imágenes. */
    public const RESERVED_SLUGS = ['mi', 'mi-enlace', 'i'];

    /** Intervalos de los horarios que se ofrecen en el panel (minutos). */
    public const INTERVALS = [5, 10, 15, 20, 30, 45, 60, 90, 120];

    /** Lo mismo que la base: un servicio recién creado ya trae sus reglas de fábrica sin volver a leerlo. */
    protected $attributes = ['access' => 'public', 'on_page' => true, 'on_chat' => true, 'payment_mode' => 'none', 'hold_minutes' => self::HOLD_MINUTES, 'refund_hours' => 24, 'deposit_type' => 'full', 'plus_tax' => false];

    protected $fillable = ['workspace_id', 'name', 'slug', 'description', 'duration_min', 'buffer_min', 'buffer_before_min', 'price', 'location', 'color',
        'location_detail', 'meeting_provider', 'staff_ids', 'min_notice_hours', 'max_days_ahead', 'slot_interval_min', 'max_per_day', 'questions', 'active',
        'access', 'access_rule', 'on_page', 'on_chat', 'offer_when', 'max_per_contact', 'max_per_contact_days', 'payment_mode', 'hold_minutes',
        'free_rule', 'payment_account_id', 'refund_hours', 'deposit_type', 'deposit_value', 'plus_tax'];

    protected function casts(): array
    {
        return ['staff_ids' => 'array', 'questions' => 'array', 'active' => 'boolean', 'duration_min' => 'integer', 'buffer_min' => 'integer',
            'buffer_before_min' => 'integer', 'min_notice_hours' => 'integer', 'max_days_ahead' => 'integer', 'slot_interval_min' => 'integer',
            'max_per_day' => 'integer', 'price' => 'decimal:2', 'access_rule' => 'array', 'on_page' => 'boolean', 'on_chat' => 'boolean',
            'max_per_contact' => 'integer', 'max_per_contact_days' => 'integer', 'hold_minutes' => 'integer', 'free_rule' => 'array', 'refund_hours' => 'integer',
            'deposit_value' => 'decimal:2', 'plus_tax' => 'boolean'];
    }

    /** Un precio de este servicio, ya escrito, con «+ IVA» si lo lleva (0.98.0). */
    public function withTax(string $price): string
    {
        return PlusTax::add($price, $this->plus_tax);
    }

    /** La dirección de un servicio nuevo en la página de reservas: sale del nombre, con un número si ya está tomada. */
    public static function freeSlug(string $name): string
    {
        $base = trim(mb_substr(Str::slug($name), 0, 70), '-') ?: 'servicio';
        $base = in_array($base, self::RESERVED_SLUGS, true) ? $base.'-servicio' : $base;
        $slug = $base;
        for ($i = 2; self::query()->where('slug', $slug)->exists(); $i++) {
            $slug = $base.'-'.$i;
        }

        return $slug;
    }

    /** Cada cuánto se ofrece un horario: el del servicio o el de la instalación (`IGR_BOOKING_STEP_MIN`, 15). */
    public function interval(): int
    {
        $own = (int) ($this->slot_interval_min ?? 0);

        return max(5, $own > 0 ? $own : (int) config('igr-bookings.slot_step_min', 15));
    }

    /** Minutos libres antes de la cita. */
    public function before(): int
    {
        return max(0, (int) ($this->buffer_before_min ?? 0));
    }

    /** Minutos libres después de la cita. */
    public function after(): int
    {
        return max(0, (int) $this->buffer_min);
    }

    /**
     * Las preguntas propias, limpias.
     *
     * @return list<array{id: string, label: string, type: string, required: bool, options: list<string>}>
     */
    public function questionList(): array
    {
        $out = [];
        foreach ((array) $this->questions as $q) {
            if (! is_array($q) || ! is_string($q['id'] ?? null) || ! is_string($q['label'] ?? null) || trim($q['label']) === '') {
                continue;
            }
            $type = in_array($q['type'] ?? 'text', self::QUESTION_TYPES, true) ? (string) ($q['type'] ?? 'text') : 'text';
            $options = array_values(array_filter(array_map(fn ($o) => is_string($o) ? trim($o) : '', (array) ($q['options'] ?? [])), fn ($o) => $o !== ''));
            if ($type === 'select' && $options === []) {
                $type = 'text';
            }
            $out[] = ['id' => $q['id'], 'label' => trim($q['label']), 'type' => $type, 'required' => (bool) ($q['required'] ?? false), 'options' => $options];
        }

        return $out;
    }

    /** Lo que se puede decir del lugar antes de agendar: la dirección o el número; el enlace de la videollamada no. */
    public function publicLocationDetail(): ?string
    {
        $detail = trim((string) $this->location_detail);

        return $detail !== '' && $this->location !== 'online' ? $detail : null;
    }

    /** La reunión que se crea en cada cita (`google_meet` o `teams`), solo si el servicio es en línea. */
    public function meetingProvider(): ?string
    {
        return $this->location === 'online' && in_array($this->meeting_provider, self::MEETING_PROVIDERS, true) ? $this->meeting_provider : null;
    }

    /** El detalle completo del lugar, para quien ya agendó (confirmación, avisos y calendario). */
    public function locationDetail(): ?string
    {
        $detail = trim((string) $this->location_detail);

        return $detail !== '' ? $detail : null;
    }
}
