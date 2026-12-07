<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;

/**
 * Las plantillas de agentes (0.23.0, docs/diseno/varios-agentes.md §3.5): Ventas, Soporte, Cobranza, Citas y En blanco.
 * Los textos están en `lang/es/agents.php` (lo regional en `lang/es_MX` y `lang/es_VE`). Cada una dice qué habilidades
 * prende (las demás quedan apagadas), sus instrucciones, cuándo pasa el chat y la regla que propone para «A quién va
 * cada chat». En blanco usa todo lo del principal.
 *
 * Un negocio sin tienda no ve Cobranza de pedidos, y Ventas no arma carritos; Citas es para negocios de servicios
 * (`available` y `reason`, con el tipo de negocio de `StrategyContext::businessType`).
 */
final class AgentRoleTemplates
{
    public const KEYS = ['sales', 'support', 'collections', 'booking', 'blank'];

    /** @var array<string, string> */
    public const AVATARS = ['sales' => '🛍️', 'support' => '🧰', 'collections' => '💳', 'booking' => '📅', 'blank' => '🤖'];

    /** @var array<string, list<string>> las habilidades que prende cada plantilla (las demás, apagadas) */
    private const SKILLS = [
        'sales' => ['products', 'cart', 'knowledge', 'qualification'],
        'support' => ['orders', 'knowledge', 'actions'],
        'collections' => ['orders', 'knowledge'],
        'booking' => ['booking', 'knowledge', 'qualification'],
    ];

    /** @var array<string, list<array{topic?: string, source?: string}>> la regla que propone cada plantilla */
    private const RULES = [
        'sales' => [['topic' => 'purchase'], ['source' => 'ad']],
        'support' => [['topic' => 'order'], ['topic' => 'complaint']],
        'collections' => [['topic' => 'payment']],
        'booking' => [['topic' => 'booking']],
    ];

    /**
     * Las plantillas para el estudio, con si aplican al negocio.
     *
     * @param  string  $businessType  store | services | both
     * @return list<array{role: string, name: string, avatar: string, description: string, available: bool, reason: string|null}>
     */
    public static function all(string $businessType): array
    {
        $out = [];
        foreach (self::KEYS as $key) {
            $reason = self::unavailable($key, $businessType);
            $out[] = ['role' => $key, 'name' => (string) __("agents.templates.{$key}.name"), 'avatar' => self::AVATARS[$key],
                'description' => (string) __("agents.templates.{$key}.description"), 'available' => $reason === null,
                'reason' => $reason !== null ? (string) __('agents.unavailable.'.$reason) : null];
        }

        return $out;
    }

    /** Por qué una plantilla no aplica al negocio (null si aplica). */
    public static function unavailable(string $key, string $businessType): ?string
    {
        return match (true) {
            $key === 'collections' && $businessType === 'services' => 'no_store',
            $key === 'booking' && $businessType === 'store' => 'no_services',
            default => null,
        };
    }

    /**
     * Los campos con que nace un agente de esta plantilla (lo que no dice, null: usa lo del principal).
     *
     * @return array{role: string, name: string, avatar: string, description: string, instruction_sections: list<array<string, mixed>>|null, skills: array<string, bool>|null, actions: list<string>|null, transfer: array{enabled: bool, to: null, when: string|null}}
     */
    public static function fields(string $key, string $businessType, string $workspaceId): array
    {
        $key = in_array($key, self::KEYS, true) ? $key : 'blank';
        $sections = array_values(array_filter((array) __("agents.templates.{$key}.sections"), 'is_array'));
        $skills = null;
        if (isset(self::SKILLS[$key])) {
            $on = self::SKILLS[$key];
            // Sin tienda, Ventas no arma carritos ni busca en el catálogo: califica y responde con lo que sabe.
            if ($businessType === 'services') {
                $on = array_values(array_diff($on, ['products', 'cart', 'orders']));
            }
            $skills = [];
            foreach (array_keys(AgentSettings::SKILLS) as $skill) {
                $skills[$skill] = in_array($skill, $on, true);
            }
        }
        // Soporte usa solo las acciones de consulta (0.22.0): las que cambian algo se las da el dueño si quiere.
        $actions = $key === 'support'
            ? array_values(array_map('strval', AgentAction::query()->where('workspace_id', $workspaceId)->where('kind', 'read')->orderBy('created_at')->pluck('key')->all()))
            : null;
        $when = trim((string) __("agents.templates.{$key}.transfer_when"));

        return [
            'role' => $key === 'blank' ? 'custom' : $key,
            'name' => (string) __("agents.templates.{$key}.name"),
            'avatar' => self::AVATARS[$key],
            'description' => (string) __("agents.templates.{$key}.description"),
            'instruction_sections' => $sections !== [] ? AgentSettings::normalizeSections($sections) : null,
            'skills' => $skills,
            'actions' => $actions,
            'transfer' => ['enabled' => true, 'to' => null, 'when' => $when !== '' ? $when : null],
        ];
    }

    /**
     * Las reglas que propone la plantilla para el agente `$agentKey` (vacío para En blanco).
     *
     * @return list<array{agent: string, conditions: array<string, mixed>}>
     */
    public static function rules(string $key, string $agentKey, string $businessType): array
    {
        $out = [];
        foreach (self::RULES[$key] ?? [] as $conditions) {
            $out[] = ['agent' => $agentKey, 'conditions' => AgentRouting::conditions($conditions)];
        }

        return $businessType === 'services' && $key === 'support'
            ? array_values(array_filter($out, fn (array $r) => $r['conditions']['topic'] !== 'order'))
            : $out;
    }
}
