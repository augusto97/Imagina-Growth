<?php

declare(strict_types=1);

namespace App\Domain\Contacts\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Una persona (modelo-de-datos.md §2). Correo, teléfono y nombres cifrados,
 * con índice ciego para buscarlos.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string|null $email
 * @property string|null $email_bidx
 * @property string|null $phone
 * @property string|null $phone_bidx
 * @property string|null $phone_tail_bidx índice ciego de los cuatro últimos dígitos (0.78.0)
 * @property string|null $first_name
 * @property string|null $last_name
 * @property list<string>|null $name_prefix_bidx
 * @property CarbonInterface|null $first_seen_at
 * @property CarbonInterface|null $last_seen_at
 * @property CarbonInterface|null $early_capture_at existe solo por la captura temprana del checkout (cumplimiento.md §3.2)
 * @property int $case_open si tiene un caso abierto (0.91.0); solo lo escribe `Cases\Support\CaseMark`, y para leerlo, `CaseMark::of`
 */
class Contact extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid, SoftDeletes;

    public const ID_PREFIX = 'ct';

    protected $guarded = [];

    protected $hidden = ['email', 'phone', 'first_name', 'last_name', 'email_bidx', 'phone_bidx', 'phone_tail_bidx', 'name_prefix_bidx'];

    protected static function booted(): void
    {
        // El teléfono se guarda desde muchos sitios (mensajes, importación, formularios, la ficha): su cola se calcula aquí.
        $tail = function (self $contact): void {
            if ($contact->isDirty('phone')) {
                $contact->setAttribute('phone_tail_bidx', BlindIndex::phoneTail($contact->workspace_id, $contact->phone));
            }
        };
        static::creating($tail);
        static::updating($tail);
    }

    protected function casts(): array
    {
        return [
            'email' => 'encrypted',
            'phone' => 'encrypted',
            'first_name' => 'encrypted',
            'last_name' => 'encrypted',
            'name_prefix_bidx' => 'array',
            'first_source' => 'array',
            'first_order_source' => 'array',
            'custom_attributes' => 'array',
            // Lo que guardó el agente con IA en cada campo propio (0.24.0, `ContactFieldValues`): {clave: {v, at, c}}.
            'ai_attributes' => 'array',
            'tags' => 'array',
            'birthday' => 'date',
            'renewal_at' => 'date',
            'first_seen_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'first_order_at' => 'datetime',
            'last_order_at' => 'datetime',
            'rfm_computed_at' => 'datetime',
            'expected_next_order_at' => 'datetime',
            'early_capture_at' => 'datetime',
            'category_affinity' => 'array',
            'case_open' => 'integer',
        ];
    }

    /** @return HasMany<ContactIdentity, $this> */
    public function identities(): HasMany
    {
        return $this->hasMany(ContactIdentity::class);
    }

    public function displayName(): string
    {
        return trim(($this->first_name ?? '').' '.($this->last_name ?? ''));
    }
}
