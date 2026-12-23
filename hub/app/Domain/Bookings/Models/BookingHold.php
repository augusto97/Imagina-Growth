<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Models;

use App\Domain\Bookings\Support\ManageToken;
use App\Support\Ids\HasPrefixedUlid;
use App\Support\Money\Decimal;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;

/**
 * Una hora apartada mientras llega el pago (0.79.0, docs/diseno/acciones-chat-citas-pago.md §6.3 y §7.1). No es una cita:
 * ningún informe, límite ni recordatorio la cuenta. Al confirmarse, la cita nace con el mismo `id` y el mismo
 * `manage_token` (cifrado, se busca por su huella con `ManageToken`, igual que en `Appointment`).
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $contact_id
 * @property string $service_id
 * @property string|null $staff_id
 * @property string|null $conversation_id el chat donde se apartó
 * @property string|null $site_id
 * @property string|null $lead_id
 * @property string|null $payment_link_id
 * @property string|null $created_by quién del equipo la apartó; null: la persona o el agente
 * @property CarbonInterface $starts_at
 * @property CarbonInterface $ends_at
 * @property string $status held | booked | expired | released | unplaced | refunded
 * @property string|null $end_reason por qué se soltó: link_failed | replaced… (§7.1)
 * @property string $channel page | inbox | agent | manual (como en `Appointment`)
 * @property string $price lo que cobra el enlace
 * @property string|null $total el precio completo si `price` es un anticipo (0.82.0); null: el enlace cobra todo
 * @property string $currency
 * @property CarbonInterface $pay_until lo que ve la persona y cuando vence el enlace
 * @property CarbonInterface $held_until hasta cuándo ocupa el horario (`pay_until` más un margen)
 * @property CarbonInterface|null $extended_at se extendió una vez por un pago en proceso
 * @property CarbonInterface|null $reminded_at
 * @property CarbonInterface|null $finished_at terminó todo lo que sigue a la confirmación (calendario, avisos)
 * @property string|null $notes
 * @property list<array{id: string, label: string, value: string}>|null $answers
 * @property array<string, mixed>|null $source
 * @property string|null $manage_token
 * @property string|null $manage_token_hash
 */
class BookingHold extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'hd';

    public const STATUSES = ['held', 'booked', 'expired', 'released', 'unplaced', 'refunded'];

    protected $fillable = ['workspace_id', 'contact_id', 'service_id', 'staff_id', 'conversation_id', 'site_id', 'lead_id', 'payment_link_id', 'created_by',
        'starts_at', 'ends_at', 'status', 'end_reason', 'channel', 'price', 'total', 'currency', 'pay_until', 'held_until', 'extended_at', 'reminded_at', 'finished_at',
        'notes', 'answers', 'source', 'manage_token'];

    protected $hidden = ['manage_token', 'manage_token_hash', 'notes', 'answers'];

    protected function casts(): array
    {
        return ['starts_at' => 'datetime', 'ends_at' => 'datetime', 'price' => 'decimal:2', 'total' => 'decimal:2', 'pay_until' => 'datetime', 'held_until' => 'datetime',
            'extended_at' => 'datetime', 'reminded_at' => 'datetime', 'finished_at' => 'datetime', 'notes' => 'encrypted', 'answers' => 'encrypted:array',
            'source' => 'array'];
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

    /** Lo que queda por pagar después de reservar (0.82.0): «0.00» si el enlace cobra todo. */
    public function balance(): string
    {
        return $this->total === null || (float) $this->total <= (float) $this->price ? '0.00' : Decimal::sub($this->total, $this->price);
    }

    /** ¿Ocupa el horario? Una apartada con la hora pasada cuenta como vencida aunque nadie la haya marcado. */
    public function isLive(): bool
    {
        return $this->status === 'held' && $this->held_until->isFuture();
    }

    /**
     * Las que ocupan el horario ahora (la misma regla que `isLive`).
     *
     * @param  Builder<self>  $query
     */
    public function scopeLive(Builder $query): void
    {
        $query->where($this->qualifyColumn('status'), 'held')->where($this->qualifyColumn('held_until'), '>', now());
    }
}
