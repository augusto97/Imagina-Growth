<?php

declare(strict_types=1);

namespace App\Domain\Templates\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Plantilla de un canal (modelo-de-datos.md §5, modulos.md M08). Correo: MJML
 * del editor (`body_mjml`), HTML compilado en el navegador (`body_html`) y el
 * proyecto de GrapesJS (`editor_state`). SMS: `body_text`. WhatsApp: apunta a la
 * plantilla aprobada (`wa_template_id`, de wa_templates) y `variables` dice qué
 * expresión Liquid llena cada parámetro. Desde la 0.28.0 se escribe aquí mismo: el texto con
 * variables en `body_text` y el pie y los botones en `wa_compose`; al enviarla a Meta se compila
 * (`SubmitWhatsAppTemplate`) y queda enlazada.
 *
 * Desde la 0.62.0 el mensaje de una campaña es suyo (`campaign_id`): no sale en Plantillas ni en los selectores, y
 * «Guardar como plantilla» hace una copia sin campaña (`Campaigns\Support\CampaignMessages`).
 *
 * @property string $id
 * @property string $workspace_id
 * @property string|null $campaign_id La campaña dueña del mensaje; null = una plantilla de Plantillas
 * @property string $channel
 * @property string $name
 * @property string $category
 * @property string|null $subject
 * @property string|null $preheader
 * @property string|null $body_mjml
 * @property string|null $body_html
 * @property string|null $body_text
 * @property bool $sms_allow_multipart SMS de hasta 2 partes (cuestan el doble); por defecto, uno solo
 * @property string|null $editor_state
 * @property string|null $wa_template_id
 * @property string|null $wa_next_template_id El cambio que Meta está revisando (0.78.0): mientras tanto sale la enlazada
 * @property array<string, mixed>|null $variables
 * @property array<string, mixed>|null $wa_next_variables
 * @property array{footer?: string|null, buttons?: list<array<string, mixed>>}|null $wa_compose Pie y botones de una de WhatsApp escrita en el editor (M2)
 * @property string|null $library_key
 * @property string $status
 * @property string|null $created_by
 */
class Template extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'tpl';

    public const CHANNELS = ['email', 'sms', 'whatsapp'];

    public const CATEGORIES = ['marketing', 'utility', 'transactional'];

    public const STATUSES = ['draft', 'ready', 'archived'];

    protected $fillable = ['workspace_id', 'campaign_id', 'channel', 'name', 'category', 'subject', 'preheader', 'body_mjml', 'body_html', 'body_text', 'sms_allow_multipart', 'editor_state', 'wa_template_id', 'variables', 'wa_compose', 'library_key', 'status', 'created_by'];

    protected $attributes = ['category' => 'marketing', 'status' => 'draft', 'sms_allow_multipart' => false];

    protected static function booted(): void
    {
        // Si se enlaza otra de Meta, el cambio que esperaba su aprobación ya no la reemplaza (0.78.0).
        static::updating(function (self $template): void {
            if ($template->isDirty('wa_template_id')) {
                $template->wa_next_template_id = null;
                $template->wa_next_variables = null;
            }
        });
    }

    protected function casts(): array
    {
        return ['variables' => 'array', 'wa_next_variables' => 'array', 'wa_compose' => 'array', 'sms_allow_multipart' => 'boolean'];
    }

    public function isMarketing(): bool
    {
        return $this->category === 'marketing';
    }

    /** ¿Es el mensaje de una campaña (y no una plantilla de Plantillas)? */
    public function isCampaignMessage(): bool
    {
        return $this->campaign_id !== null;
    }

    /**
     * Solo las plantillas de Plantillas, sin los mensajes de las campañas (0.62.0). Úsala en toda lista o selector.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeInLibrary(Builder $query): Builder
    {
        return $query->whereNull($query->qualifyColumn('campaign_id'));
    }
}
