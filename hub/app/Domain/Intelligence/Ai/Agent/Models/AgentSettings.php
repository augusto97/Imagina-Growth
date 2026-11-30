<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Models;

use App\Domain\Knowledge\Support\KnowledgeText;
use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;

/**
 * Configuración del agente de ventas (una fila por espacio de trabajo,
 * modelo-de-datos.md §14). Sin fila, el agente está apagado.
 *
 * La **ficha del negocio** (`profile`, 0.5.0) va siempre en las instrucciones del agente, en caché: qué hace el
 * negocio, lo que ofrece con sus precios «desde», cobertura, horarios, contacto, pagos, cambios y preguntas
 * frecuentes cortas. Reemplaza a las políticas de antes (`policies`, que se copiaron a la ficha y quedan solo para
 * volver atrás); sin ficha guardada se leen las políticas. Tope: `igr-ai.knowledge.profile_words` palabras.
 *
 * @property string $workspace_id
 * @property bool $enabled
 * @property string $default_mode off | assist | auto
 * @property string|null $scope
 * @property string|null $tone
 * @property string|null $persona_name nombre con el que se presenta (0.6.0); vacío: «del equipo de …»
 * @property array<string, string>|null $policies shipping, returns, payment_methods, hours, other (antes de la ficha)
 * @property array<string, string>|null $profile la ficha: PROFILE_KEYS
 * @property array<string, mixed>|null $handoff_rules keywords, intents, out_of_hours
 * @property array<string, mixed>|null $discount_rules enabled, coupon_code, min_subtotal, description
 * @property int $max_steps
 * @property string|null $updated_by
 */
class AgentSettings extends Model
{
    use BelongsToWorkspace;

    public const MODES = ['off', 'assist', 'auto'];

    public const POLICY_KEYS = ['shipping', 'returns', 'payment_methods', 'hours', 'other'];

    /** Partes de la ficha, en el orden en que las lee el agente. */
    public const PROFILE_KEYS = ['about', 'offer', 'shipping', 'hours', 'contact', 'payment_methods', 'returns', 'faq', 'other'];

    protected $table = 'ai_agent_settings';

    protected $primaryKey = 'workspace_id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['workspace_id', 'enabled', 'default_mode', 'scope', 'tone', 'persona_name', 'policies', 'profile', 'handoff_rules', 'discount_rules', 'max_steps', 'updated_by'];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'policies' => 'array',
            'profile' => 'array',
            'handoff_rules' => 'array',
            'discount_rules' => 'array',
            'max_steps' => 'integer',
        ];
    }

    /** La configuración del espacio de trabajo activo, o una sin guardar con los valores por defecto. */
    public static function current(string $workspaceId): self
    {
        return self::query()->where('workspace_id', $workspaceId)->first() ?? new self([
            'workspace_id' => $workspaceId, 'enabled' => false, 'default_mode' => 'off', 'max_steps' => 6,
            'policies' => [], 'profile' => null, 'handoff_rules' => self::defaultHandoff(), 'discount_rules' => ['enabled' => false],
        ]);
    }

    /** @return array<string, mixed> */
    public static function defaultHandoff(): array
    {
        return ['keywords' => ['asesor', 'humano', 'persona', 'hablar con alguien'], 'intents' => ['complaint'], 'out_of_hours' => false];
    }

    /** @return array<string, string> la ficha con texto, en orden (sin las partes vacías); sin ficha, las políticas de antes */
    public function profileTexts(): array
    {
        $profile = $this->profile ?? $this->policies ?? [];
        $out = [];
        foreach (self::PROFILE_KEYS as $key) {
            $text = trim((string) ($profile[$key] ?? ''));
            if ($text !== '') {
                $out[$key] = $text;
            }
        }

        return $out;
    }

    /** Palabras de la ficha (el medidor «ocupa ~N de 3.000 palabras»). */
    public function profileWords(): int
    {
        return KnowledgeText::wordCount(implode("\n", $this->profileTexts()));
    }

    /** @return array<string, string> las partes de la ficha que antes eran políticas (envíos, cambios, pagos, horarios y otras) */
    public function policyTexts(): array
    {
        return array_intersect_key($this->profileTexts(), array_flip(self::POLICY_KEYS));
    }
}
