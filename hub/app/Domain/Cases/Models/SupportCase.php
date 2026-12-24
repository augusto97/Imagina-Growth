<?php

declare(strict_types=1);

namespace App\Domain\Cases\Models;

use App\Domain\Cases\Support\CaseMark;
use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Un caso (0.91.0, docs/diseno/casos-pqr-ayuda.md §2): lo que una persona pidió o reclamó y hay que averiguar. Se dice «caso 1042». **Solo lo
 * cambia `CaseDesk`.**
 *
 * @property string $id
 * @property string $workspace_id
 * @property int $number
 * @property string $kind uno de KINDS
 * @property string $status uno de STATUSES
 * @property string|null $waiting_on customer | other
 * @property CarbonInterface|null $check_on el día en que hay que volver a mirarlo, en la fecha del negocio
 * @property string|null $subject cifrado: en pocas palabras, de qué es
 * @property string|null $what cifrado: qué pasó
 * @property string|null $contact_id null: pidió que borraran sus datos
 * @property bool $known sabemos que es esa persona (escribió ella, o la atendió el equipo)
 * @property array{name: string|null, email: string|null, phone: string|null}|null $sender cifrado: lo que escribió en el formulario, sin comprobar
 * @property string|null $conversation_id el chat donde empezó, o el que se unió después
 * @property string|null $order_id
 * @property string|null $appointment_id
 * @property string|null $reference el número de pedido o de factura que escribió, si no se encontró
 * @property string|null $parent_id el caso anterior del que viene
 * @property string $created_via uno de VIAS
 * @property string|null $created_by
 * @property string|null $owner_id
 * @property string|null $team_id
 * @property CarbonInterface $received_at cuándo lo dijo: de ahí se cuenta el plazo
 * @property int $days los días hábiles que tenía al abrirse
 * @property CarbonInterface $due_at el final del último día, en la hora del negocio
 * @property CarbonInterface|null $first_due_at el plazo que tenía antes de darle más tiempo
 * @property string|null $warned el último aviso del plazo que salió (`CaseDeadline::STAGES`)
 * @property list<array{key: string, label: string, done_at: string|null, by: string|null}>|null $steps
 * @property string|null $answer cifrada: qué se decidió y por qué
 * @property CarbonInterface|null $resolved_at
 * @property string|null $resolved_by
 * @property int|null $took los días hábiles que tardó la respuesta
 * @property CarbonInterface|null $reopened_at
 * @property int $reopened cuántas veces
 * @property CarbonInterface|null $cancelled_at
 * @property string|null $cancel_reason cifrado
 * @property int|null $rating de 1 a 5
 * @property CarbonInterface|null $rated_at
 * @property CarbonInterface|null $news_at llegó solo, o el cliente agregó algo, y nadie del equipo lo ha visto
 * @property string|null $client_id
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read Collection<int, SupportCaseEvent> $events
 * @property-read Collection<int, SupportCaseFile> $files
 */
class SupportCase extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'case';

    /** Solicitud, queja, reclamo, devolución, garantía y sugerencia. */
    public const KINDS = ['request', 'complaint', 'claim', 'return', 'warranty', 'suggestion'];

    /** Con uno de estos abierto no le llegan promociones (§2.6). */
    public const UPSET = ['complaint', 'claim', 'return', 'warranty'];

    public const STATUSES = ['received', 'reviewing', 'waiting', 'resolved', 'cancelled'];

    /** Falta contestarle. */
    public const OPEN = ['received', 'reviewing', 'waiting'];

    public const VIAS = ['chat', 'form', 'agent', 'team', 'api'];

    public const WAITING_ON = ['customer', 'other'];

    protected $attributes = ['status' => 'received', 'known' => false, 'reopened' => 0];

    protected $fillable = ['workspace_id', 'number', 'kind', 'subject', 'what', 'contact_id', 'known', 'sender', 'conversation_id', 'order_id', 'appointment_id', 'reference',
        'parent_id', 'created_via', 'created_by', 'owner_id', 'team_id', 'received_at', 'days', 'due_at', 'steps', 'client_id'];

    protected $hidden = ['subject', 'what', 'answer', 'cancel_reason', 'sender'];

    /**
     * La ficha de la persona sabe si tiene uno abierto (`CaseMark`): se vuelve a contar cuando uno se abre, cambia de estado o de tipo, o pasa a otra
     * persona. Después de guardar, para no quedarse con la ficha tomada mientras tanto.
     */
    protected static function booted(): void
    {
        $count = function (self $case, ?string ...$contactIds): void {
            DB::afterCommit(fn () => rescue(fn () => CaseMark::refresh($case->workspace_id, $contactIds)));
        };
        static::created(fn (self $case) => $count($case, $case->contact_id));
        static::updated(function (self $case) use ($count): void {
            if ($case->wasChanged(['status', 'kind', 'contact_id'])) {
                $count($case, $case->contact_id, $case->getOriginal('contact_id'));
            }
        });
    }

    protected function casts(): array
    {
        return ['number' => 'integer', 'check_on' => 'date', 'subject' => 'encrypted', 'what' => 'encrypted', 'known' => 'boolean', 'sender' => 'encrypted:array', 'received_at' => 'datetime', 'days' => 'integer',
            'due_at' => 'datetime', 'first_due_at' => 'datetime', 'steps' => 'array', 'answer' => 'encrypted', 'resolved_at' => 'datetime', 'took' => 'integer', 'reopened_at' => 'datetime',
            'reopened' => 'integer', 'cancelled_at' => 'datetime', 'cancel_reason' => 'encrypted', 'rating' => 'integer', 'rated_at' => 'datetime', 'news_at' => 'datetime'];
    }

    /** @return HasMany<SupportCaseEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(SupportCaseEvent::class, 'case_id')->orderBy('id');
    }

    /** @return HasMany<SupportCaseFile, $this> */
    public function files(): HasMany
    {
        return $this->hasMany(SupportCaseFile::class, 'case_id')->orderBy('id');
    }

    /**
     * Los que siguen abiertos.
     *
     * @param  Builder<self>  $query
     */
    public function scopeOpen(Builder $query): void
    {
        $query->whereIn($this->qualifyColumn('status'), self::OPEN);
    }

    /**
     * Los chats que **terminaron en un caso** (0.94.0): ahí la persona contó, en ese tiempo, algo que el agente o alguien del equipo dejó en un caso.
     * El que se abrió en la página y después se unió a un chat no nació ahí, y uno anulado se abrió por error.
     *
     * @param  Builder<self>  $query
     */
    public function scopeEndedChat(Builder $query, CarbonImmutable $from, ?CarbonImmutable $to = null): void
    {
        $query->whereNotNull('conversation_id')->whereIn('created_via', ['chat', 'agent'])->where('status', '<>', 'cancelled')->where('received_at', '>=', $from->utc());
        if ($to !== null) {
            $query->where('received_at', '<', $to->utc());
        }
        $query->select('conversation_id')->distinct();
    }

    /** El saludo con el que casi todos empiezan a escribir: en una lista no dice de qué es. */
    private const GREETING = '/^(?:[\s¡!¿?]*(?:hola+|buen(?:os)? d[ií]as?|buenas (?:tardes|noches)|buenas(?=\s*[,.;:!])|(?:reciban? )?(?:un )?cordial saludo|saludos|qu[eé] tal|c[oó]mo est[aá]n?)(?![\pL\pN])[\s,.;:!?-]*)+/iu';

    /** En pocas palabras, de qué es: lo que se escribió o cómo empieza qué pasó, sin el saludo. Vacío si se borraron sus datos. */
    public function title(): string
    {
        $text = trim((string) $this->subject);
        if ($text === '') {
            $what = trim((string) preg_replace('/\s+/u', ' ', (string) $this->what));
            $said = trim((string) preg_replace(self::GREETING, '', $what));
            $text = $said !== '' && $said !== $what ? Str::ucfirst($said) : $what;
        }

        return Str::limit($text, 90, '…', true);
    }

    /** ¿Es solo un saludo? */
    public static function greets(string $text): bool
    {
        return trim((string) preg_replace(self::GREETING, '', $text)) === '';
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true);
    }

    /** Sigue abierto y ya pasó su último día. */
    public function late(): bool
    {
        return $this->isOpen() && $this->due_at->isPast();
    }

    /** Se contestó dentro del plazo que se le dijo a la persona; null si sigue abierto o se anuló. */
    public function onTime(): ?bool
    {
        return $this->status === 'resolved' && $this->resolved_at !== null ? $this->resolved_at->lte($this->due_at) : null;
    }
}
