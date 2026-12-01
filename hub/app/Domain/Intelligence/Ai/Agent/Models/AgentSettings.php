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
 * @property array<string, mixed>|null $handoff_rules keywords e intents (opcionales: siempre pasan a una persona), on_sale y on_booking
 *                                                    (0.8.0: pasar el chat al equipo cuando el cliente decide comprar o agenda), hours (de antes; ahora `attention`)
 * @property array<string, mixed>|null $attention cuándo y a quién atiende (0.8.0): when, wait_minutes, instant_out_of_hours, who,
 *                                                resume_hours (`attentionRules()` con los valores por defecto)
 * @property array<string, mixed>|null $discount_rules enabled, coupon_code, min_subtotal, description
 * @property int $max_steps
 * @property string|null $updated_by
 */
class AgentSettings extends Model
{
    use BelongsToWorkspace;

    public const MODES = ['off', 'assist', 'auto'];

    /** Cuándo responde (0.8.0): al instante, si nadie del equipo responde en `wait_minutes`, o solo fuera del horario. */
    public const WHEN = ['always', 'no_reply', 'out_of_hours'];

    /** A quién atiende: todos los chats o solo los contactos nuevos (sin compras ni conversaciones antes). */
    public const WHO = ['everyone', 'new_contacts'];

    /** Horas sin que el equipo escriba para que la IA vuelva a un chat que tomó una persona (null: al cerrarlo). */
    public const RESUME_HOURS = [1, 2, 6, 12, 24, 48];

    public const POLICY_KEYS = ['shipping', 'returns', 'payment_methods', 'hours', 'other'];

    /** Partes de la ficha, en el orden en que las lee el agente. */
    public const PROFILE_KEYS = ['about', 'offer', 'shipping', 'hours', 'contact', 'payment_methods', 'returns', 'faq', 'other'];

    protected $table = 'ai_agent_settings';

    protected $primaryKey = 'workspace_id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['workspace_id', 'enabled', 'default_mode', 'scope', 'tone', 'persona_name', 'policies', 'profile', 'handoff_rules', 'attention', 'discount_rules', 'max_steps', 'updated_by'];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'policies' => 'array',
            'profile' => 'array',
            'handoff_rules' => 'array',
            'attention' => 'array',
            'discount_rules' => 'array',
            'max_steps' => 'integer',
        ];
    }

    /** La configuración del espacio de trabajo activo, o una sin guardar con los valores por defecto. */
    public static function current(string $workspaceId): self
    {
        return self::query()->where('workspace_id', $workspaceId)->first() ?? new self([
            'workspace_id' => $workspaceId, 'enabled' => false, 'default_mode' => 'off', 'max_steps' => 6,
            'policies' => [], 'profile' => null, 'handoff_rules' => self::defaultHandoff(), 'attention' => self::defaultAttention(), 'discount_rules' => ['enabled' => false],
        ]);
    }

    /**
     * Traspaso a una persona (0.8.0): lo decide la IA leyendo la conversación (pide una persona, se molesta, necesita
     * algo que no puede resolver). Las palabras y la intención son opcionales y, si se guardan, siempre pasan el chat.
     * `on_sale` y `on_booking`: pasarlo al equipo cuando el cliente decide comprar o cuando agenda una cita.
     *
     * @return array<string, mixed>
     */
    public static function defaultHandoff(): array
    {
        return ['keywords' => [], 'intents' => [], 'on_sale' => false, 'on_booking' => false];
    }

    /** @return array{when: string, wait_minutes: int, instant_out_of_hours: bool, who: string, resume_hours: int|null} */
    public static function defaultAttention(): array
    {
        return ['when' => 'always', 'wait_minutes' => 5, 'instant_out_of_hours' => true, 'who' => 'everyone', 'resume_hours' => 12];
    }

    /**
     * Cuándo y a quién atiende, con los valores por defecto. Sin `attention` guardado (filas de antes de la 0.8.0 que no
     * pasaron por la migración), «solo fuera de horario» sale del horario viejo de `handoff_rules.hours`.
     *
     * @return array{when: string, wait_minutes: int, instant_out_of_hours: bool, who: string, resume_hours: int|null}
     */
    public function attentionRules(): array
    {
        $saved = (array) ($this->attention ?? []);
        $legacy = (($this->handoff_rules ?? [])['hours']['mode'] ?? null) === 'out_of_hours' ? ['when' => 'out_of_hours'] : [];
        $a = array_replace(self::defaultAttention(), $legacy, $saved);
        $resume = $a['resume_hours'] ?? null;

        return [
            'when' => in_array($a['when'], self::WHEN, true) ? (string) $a['when'] : 'always',
            'wait_minutes' => max(1, min(120, (int) $a['wait_minutes'])),
            'instant_out_of_hours' => (bool) $a['instant_out_of_hours'],
            'who' => in_array($a['who'], self::WHO, true) ? (string) $a['who'] : 'everyone',
            'resume_hours' => $resume === null ? null : max(1, min(168, (int) $resume)),
        ];
    }

    /** @return array<string, mixed> las reglas de traspaso con los valores por defecto */
    public function handoffRules(): array
    {
        return array_replace(self::defaultHandoff(), (array) ($this->handoff_rules ?? []));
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
