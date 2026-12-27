<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Models;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Services\Leads\Brief\LeadBrief;
use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Un lead (M18): una persona que pidió algo y su paso por el pipeline.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string|null $pipeline_id
 * @property string $contact_id
 * @property string|null $site_id
 * @property string $stage
 * @property Carbon|null $stage_changed_at
 * @property string|null $service
 * @property string|null $value_ws
 * @property string|null $owner_id
 * @property array<string, mixed>|null $source
 * @property int $score
 * @property string $temperature cold | warm | hot
 * @property list<array<string, mixed>>|null $score_reasons
 * @property array<string, array<string, mixed>>|null $brief ficha de la conversación (LeadBrief), cifrada
 * @property Carbon|null $brief_updated_at
 * @property string|null $brief_temperature cold | warm | hot: el interés de la ficha, fuera del cifrado para poder buscarlo (lo llena el modelo)
 * @property array<string, mixed>|null $qualification respuestas a las preguntas de calificación (Qualification), cifradas
 * @property Carbon|null $qualified_at cuándo se aplicó la derivación
 * @property string $origin uno de `ORIGINS`
 * @property string|null $origin_ref
 * @property Carbon|null $first_response_at
 * @property Carbon|null $last_activity_at
 * @property Carbon|null $won_at
 * @property string|null $won_order_id el pedido pagado que lo ganó solo (0.41.0): esa venta cuenta como pedido, no como lead
 * @property bool $won_by_payment lo ganó un pago (0.85.0): en las ventas cuenta cada pago en su fecha, no su valor (`LeadMoney`)
 * @property array{at: string, left: string, value?: string, order?: string, by_payment?: bool}|null $last_win la venta con la que se había ganado antes de salir de ganado (0.84.0, `PastSale`)
 * @property Carbon|null $offline_conversion_at
 * @property Carbon|null $lost_at
 * @property string|null $lost_reason lo que se escribió: el detalle del motivo (0.92.0) o, sin lista de motivos, el motivo
 * @property string|null $lost_reason_key el motivo de la lista del negocio (0.92.0, `Close\LostReasons`)
 * @property string|null $lost_reason_batch la vez en que se agruparon los textos viejos que le puso ese motivo
 * @property string|null $next_step
 * @property Carbon|null $next_step_at
 * @property array<string, mixed>|null $status_line en qué quedó la conversación, como dato y con su fecha (0.92.0, `Close\StatusLine`), cifrada
 * @property array<string, mixed>|null $proposals lo que la IA leyó y nadie ha confirmado (0.92.0, `Close\LeadProposals`), cifrado
 * @property string|null $external_crm_id
 * @property Carbon|null $imported_at cuándo llegó en un archivo de otro programa (0.92.0): lo que pasó antes no suma en ninguna cifra (`BroughtLeads`)
 * @property string|null $import_id la importación que lo trajo (`LeadImport`)
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Lead extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'ld';

    public const OPEN_STAGES_EXCLUDED = ['won', 'lost'];

    /**
     * De dónde entró el lead (`lead.created.origin`, eventos.md §4.6; Messenger e Instagram desde la v7; la página de
     * captura del hub y los formularios de anuncios de Meta y de Google desde la v8; el chat de la web desde la v18; el correo desde la v29).
     * `import` (0.92.0) es el que vino en un archivo de otro programa: entra en silencio, así que nunca sale en un evento.
     */
    public const ORIGINS = [...self::ENTRY_ORIGINS, 'import'];

    /** Por dónde puede entrar un lead nuevo: los que se eligen en una automatización o en la regla de un embudo. */
    public const ENTRY_ORIGINS = ['form', 'whatsapp', 'messenger', 'instagram', 'web_chat', 'email', 'quote', 'booking', 'manual', 'api', 'landing', 'meta_lead_ads', 'google_lead_form', 'linkedin_lead_form'];

    protected $hidden = ['brief', 'qualification', 'status_line', 'proposals'];

    protected $fillable = [
        'workspace_id', 'pipeline_id', 'contact_id', 'site_id', 'stage', 'stage_changed_at', 'service', 'value_ws', 'owner_id', 'source', 'score',
        'temperature', 'score_reasons', 'brief', 'brief_updated_at', 'qualification', 'qualified_at', 'origin', 'origin_ref', 'first_response_at', 'last_activity_at', 'won_at', 'won_order_id', 'won_by_payment', 'last_win', 'offline_conversion_at',
        'lost_at', 'lost_reason', 'lost_reason_key', 'lost_reason_batch', 'next_step', 'next_step_at', 'status_line', 'proposals', 'external_crm_id',
    ];

    protected static function booted(): void
    {
        // La ficha la escriben la IA y las personas; su interés se copia aquí para que «Hoy» lo busque sin descifrar (0.84.0).
        $interest = function (self $lead): void {
            if ($lead->isDirty('brief')) {
                $lead->brief_temperature = LeadBrief::value($lead->brief, 'temperature');
            }
        };
        static::creating($interest);
        static::updating($interest);
    }

    protected function casts(): array
    {
        return [
            'source' => 'array',
            'score_reasons' => 'array',
            'brief' => 'encrypted:array',
            'brief_updated_at' => 'datetime',
            'qualification' => 'encrypted:array',
            'qualified_at' => 'datetime',
            'stage_changed_at' => 'datetime',
            'score' => 'integer',
            'value_ws' => 'decimal:2',
            'first_response_at' => 'datetime',
            'last_activity_at' => 'datetime',
            'won_at' => 'datetime',
            'won_by_payment' => 'boolean',
            'last_win' => 'array',
            'offline_conversion_at' => 'datetime',
            'lost_at' => 'datetime',
            'next_step_at' => 'datetime',
            'status_line' => 'encrypted:array',
            'proposals' => 'encrypted:array',
            'imported_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Contact, $this> */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function isOpen(): bool
    {
        return $this->won_at === null && $this->lost_at === null;
    }
}
