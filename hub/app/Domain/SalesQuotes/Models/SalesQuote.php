<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Models;

use App\Domain\SalesQuotes\Totals\QuoteTerms;
use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Una cotización que hizo el negocio (0.92.0, docs/diseno/venta-en-el-chat.md §2). No es lo que pide alguien en el cotizador de la web,
 * que es `App\Domain\Quotes\Models\Quote`.
 *
 * El estado, los totales y la aceptación los escribe solo `QuoteDesk`, con la fila bloqueada y junto a su historia. Lo demás lee.
 *
 * @property string $id
 * @property string $workspace_id
 * @property int|null $number seguido por negocio; null mientras no se manda y en las plantillas
 * @property bool $is_template
 * @property string|null $title
 * @property string|null $contact_id null en una plantilla o si la persona se borró (`DeleteContactData`)
 * @property string|null $lead_id
 * @property string|null $conversation_id
 * @property string|null $owner_id quien la mandó: le llegan los avisos
 * @property string|null $created_by
 * @property string $created_via inbox | lead | contact | ai | api
 * @property string $status draft | sent | viewed | accepted | declined | expired | cancelled
 * @property int $version la que ve el cliente
 * @property int $revision sube cada vez que se guarda
 * @property string $currency
 * @property string $taxes none | included | added
 * @property string|null $tax_rate
 * @property string $deposit_type none | percent | amount
 * @property string|null $deposit_value
 * @property string|null $terms
 * @property int|null $valid_days cuántos días vale desde que se manda
 * @property CarbonInterface|null $valid_until el último día que vale, en la fecha del negocio
 * @property CarbonInterface|null $expires_at el final de ese día
 * @property string $subtotal
 * @property string $saved
 * @property string $tax
 * @property string $total
 * @property string $deposit lo que se paga al aceptar; 0 sin anticipo
 * @property bool $verify se le pide un código antes de aceptar
 * @property CarbonInterface|null $sent_at
 * @property CarbonInterface|null $waiting_since desde cuándo espera respuesta (0.93.0): lo último que el negocio hizo con ella; null si el cliente preguntó algo
 * @property CarbonInterface|null $first_viewed_at
 * @property CarbonInterface|null $last_viewed_at
 * @property int $views
 * @property CarbonInterface|null $warned_at cuándo se avisó que estaba por vencer
 * @property CarbonInterface|null $reminded_at el último «Recordársela»
 * @property CarbonInterface|null $accepted_at
 * @property string|null $accepted_by contact | staff | payment
 * @property int|null $accepted_version
 * @property string|null $accepted_name cifrado
 * @property string|null $signature_kind drawn | typed
 * @property string|null $signature cifrada: la imagen, si la hizo con el dedo
 * @property string|null $accepted_hash la huella de lo que se aceptó (`QuoteContent::hash`)
 * @property CarbonInterface|null $declined_at
 * @property string|null $decline_reason la clave del motivo
 * @property string|null $decline_note cifrada
 * @property string|null $client_id el que mandó el panel: repetirlo es la misma cotización
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read Collection<int, SalesQuoteItem> $items
 */
class SalesQuote extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'sqt';

    public const STATUSES = ['draft', 'sent', 'viewed', 'accepted', 'declined', 'expired', 'cancelled'];

    /** La tiene el cliente y falta que conteste. */
    public const WAITING = ['sent', 'viewed'];

    public const VIAS = ['inbox', 'lead', 'contact', 'ai', 'api'];

    protected $attributes = ['is_template' => false, 'status' => 'draft', 'version' => 1, 'revision' => 1, 'taxes' => 'none', 'deposit_type' => 'none', 'subtotal' => '0.00',
        'saved' => '0.00', 'tax' => '0.00', 'total' => '0.00', 'deposit' => '0.00', 'verify' => false, 'views' => 0];

    protected $fillable = ['workspace_id', 'is_template', 'title', 'contact_id', 'lead_id', 'conversation_id', 'owner_id', 'created_by', 'created_via', 'currency', 'taxes',
        'tax_rate', 'deposit_type', 'deposit_value', 'terms', 'valid_days', 'valid_until', 'verify', 'client_id'];

    protected $hidden = ['accepted_name', 'signature', 'decline_note'];

    protected function casts(): array
    {
        return ['number' => 'integer', 'is_template' => 'boolean', 'version' => 'integer', 'revision' => 'integer', 'tax_rate' => 'decimal:2', 'deposit_value' => 'decimal:2',
            'valid_days' => 'integer', 'valid_until' => 'date', 'expires_at' => 'datetime', 'subtotal' => 'decimal:2', 'saved' => 'decimal:2', 'tax' => 'decimal:2',
            'total' => 'decimal:2', 'deposit' => 'decimal:2', 'verify' => 'boolean', 'sent_at' => 'datetime', 'waiting_since' => 'datetime', 'first_viewed_at' => 'datetime', 'last_viewed_at' => 'datetime',
            'views' => 'integer', 'warned_at' => 'datetime', 'reminded_at' => 'datetime', 'accepted_at' => 'datetime', 'accepted_version' => 'integer', 'accepted_name' => 'encrypted',
            'signature' => 'encrypted', 'declined_at' => 'datetime', 'decline_note' => 'encrypted'];
    }

    /** @return HasMany<SalesQuoteItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(SalesQuoteItem::class, 'quote_id')->orderBy('position')->orderBy('id');
    }

    /** Lo que vale para toda la cotización, como lo pide `QuoteTotals`. */
    public function quoteTerms(): QuoteTerms
    {
        return new QuoteTerms($this->currency, $this->taxes, $this->tax_rate, $this->deposit_type, $this->deposit_value);
    }

    /** Ya pasó el día hasta el que valía, aunque la tarea que la marca todavía no haya pasado. */
    public function lapsed(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    /**
     * El estado que se muestra y con el que se decide. La que venció hace un minuto está vencida, aunque su fila todavía diga «enviada».
     *
     * @return 'draft'|'sent'|'viewed'|'accepted'|'declined'|'expired'|'cancelled'
     */
    public function state(): string
    {
        return match ($this->status) {
            'sent', 'viewed' => $this->lapsed() ? 'expired' : $this->status,
            'accepted', 'declined', 'expired', 'cancelled' => $this->status,
            default => 'draft',
        };
    }

    /** La tiene el cliente, sigue valiendo y falta que conteste. */
    public function waiting(): bool
    {
        return in_array($this->state(), self::WAITING, true);
    }

    /** Por dónde comprobó el código quien la aceptó en su página: `whatsapp` o `email`. Null: no se le pidió. */
    public function verifiedBy(): ?string
    {
        if (! $this->verify || $this->status !== 'accepted' || $this->accepted_by !== 'contact') {
            return null;
        }
        $data = SalesQuoteEvent::query()->where('quote_id', $this->id)->where('kind', 'accepted')->orderByDesc('id')->first()?->data;

        return is_string($data['verified'] ?? null) ? $data['verified'] : null;
    }

    /** Ya no se cambia: se hace otra. */
    public function locked(): bool
    {
        return in_array($this->status, ['accepted', 'cancelled'], true);
    }
}
