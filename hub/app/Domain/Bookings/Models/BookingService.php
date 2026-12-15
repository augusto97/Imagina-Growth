<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;

/**
 * Servicio que se puede reservar (M18). `buffer_min` es el tiempo libre después de la cita y `buffer_before_min` el de
 * antes (0.59.0); `location_detail` dice dónde: la dirección (presencial), el enlace de la videollamada (en línea, solo
 * se muestra a quien ya agendó), el número (teléfono) o una nota (WhatsApp). `questions` son las preguntas propias que
 * se hacen al reservar en la página (`questionList`). `meeting_provider` (0.60.0) crea en cada cita en línea su propio
 * enlace de Google Meet o de Microsoft Teams en el calendario de quien atiende (`MeetingLinks`); el enlace fijo de
 * `location_detail` queda de respaldo.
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
 */
class BookingService extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'bs';

    public const LOCATIONS = ['onsite', 'online', 'phone', 'whatsapp'];

    public const QUESTION_TYPES = ['text', 'textarea', 'select'];

    /** Reuniones que se crean solas en cada cita en línea (0.60.0). */
    public const MEETING_PROVIDERS = ['google_meet', 'teams'];

    /** Intervalos de los horarios que se ofrecen en el panel (minutos). */
    public const INTERVALS = [5, 10, 15, 20, 30, 45, 60, 90, 120];

    protected $fillable = ['workspace_id', 'name', 'slug', 'description', 'duration_min', 'buffer_min', 'buffer_before_min', 'price', 'location', 'color',
        'location_detail', 'meeting_provider', 'staff_ids', 'min_notice_hours', 'max_days_ahead', 'slot_interval_min', 'max_per_day', 'questions', 'active'];

    protected function casts(): array
    {
        return ['staff_ids' => 'array', 'questions' => 'array', 'active' => 'boolean', 'duration_min' => 'integer', 'buffer_min' => 'integer',
            'buffer_before_min' => 'integer', 'min_notice_hours' => 'integer', 'max_days_ahead' => 'integer', 'slot_interval_min' => 'integer',
            'max_per_day' => 'integer', 'price' => 'decimal:2'];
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
