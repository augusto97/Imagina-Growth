<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Models;

use App\Domain\Services\Leads\Support\LeadDefaults;
use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;

/**
 * Ajustes de leads del espacio de trabajo: reglas del puntaje (inteligencia.md §4.9),
 * umbrales, avisos al vendedor, asignación y WhatsApp como origen.
 *
 * @property string $workspace_id
 * @property array<string, mixed>|null $scoring
 * @property array<string, mixed>|null $alerts
 * @property array<string, mixed>|null $assignment
 * @property bool $whatsapp_leads se mantiene en sincronía con `chat_leads` (distinto de off)
 * @property string $chat_leads auto | suggest | off: «Crear leads de los chats» (lote 0.4.2)
 * @property bool $win_on_order «Pasa a ganado cuando paga un pedido» (0.41.0)
 * @property bool $ai_qualify
 * @property bool $ai_brief la IA llena la ficha del lead desde la conversación
 * @property array<string, mixed>|null $assistant «Hoy» y el resumen matutino (LeadDefaults::ASSISTANT)
 * @property array<string, mixed>|null $lost_reasons la lista de motivos por los que se pierde una venta (0.92.0, `Close\LostReasons`)
 * @property bool $ask_outcome «¿Cómo te fue?» al terminar una llamada o una tarea (0.92.0)
 */
class LeadSettings extends Model
{
    use BelongsToWorkspace;

    protected $primaryKey = 'workspace_id';

    public $incrementing = false;

    protected $keyType = 'string';

    public const CHAT_LEADS = ['auto', 'suggest', 'off'];

    protected $fillable = ['workspace_id', 'scoring', 'alerts', 'assignment', 'whatsapp_leads', 'chat_leads', 'win_on_order', 'ai_qualify', 'ai_brief', 'assistant', 'lost_reasons', 'ask_outcome'];

    protected function casts(): array
    {
        return ['scoring' => 'array', 'alerts' => 'array', 'assignment' => 'array', 'assistant' => 'array', 'whatsapp_leads' => 'boolean', 'win_on_order' => 'boolean', 'ai_qualify' => 'boolean', 'ai_brief' => 'boolean', 'lost_reasons' => 'array', 'ask_outcome' => 'boolean'];
    }

    public static function for(string $workspaceId): self
    {
        $row = self::query()->where('workspace_id', $workspaceId)->first();

        return $row ?? new self(['workspace_id' => $workspaceId, 'whatsapp_leads' => true, 'chat_leads' => 'auto', 'win_on_order' => true, 'ai_qualify' => true, 'ai_brief' => true, 'ask_outcome' => true]);
    }

    /**
     * «Crear leads de los chats»: `auto` (se crean solos con una intención de compra clara), `suggest` (quedan por
     * confirmar en Leads) u `off`. Una fila de antes del lote 0.4.2 sin `chat_leads` sale de `whatsapp_leads`.
     *
     * @return 'auto'|'suggest'|'off'
     */
    public function chatLeads(): string
    {
        // `whatsapp_leads` apagado manda (el controlador los mantiene en sincronía; una fila de antes solo tiene ese).
        if (! $this->whatsapp_leads) {
            return 'off';
        }
        $mode = $this->getAttribute('chat_leads');
        if (! in_array($mode, self::CHAT_LEADS, true)) {
            return 'auto';
        }

        /** @var 'auto'|'suggest'|'off' $mode */
        return $mode;
    }

    /** @return array<string, mixed> reglas del puntaje con los valores por defecto */
    public function scoringRules(): array
    {
        return array_replace_recursive(LeadDefaults::SCORING, (array) ($this->scoring ?? []));
    }

    /** @return array<string, mixed> */
    public function alertRules(): array
    {
        return array_replace(LeadDefaults::ALERTS, (array) ($this->alerts ?? []));
    }

    /** @return array{stale_days: int, whatsapp_template_id: string|null, digest: bool} */
    public function assistantRules(): array
    {
        $rules = array_replace(LeadDefaults::ASSISTANT, (array) ($this->assistant ?? []));

        return [
            'stale_days' => max(1, min(90, (int) $rules['stale_days'])),
            'whatsapp_template_id' => is_string($rules['whatsapp_template_id']) && $rules['whatsapp_template_id'] !== '' ? $rules['whatsapp_template_id'] : null,
            'digest' => (bool) $rules['digest'],
        ];
    }

    /** @return array<string, mixed> */
    public function assignmentRules(): array
    {
        return array_replace(LeadDefaults::ASSIGNMENT, (array) ($this->assignment ?? []));
    }
}
