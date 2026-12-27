<?php

declare(strict_types=1);

namespace App\Domain\Agency\Portable;

/**
 * Qué viaja de un agente a otro cliente de la agencia y qué no, campo por campo (0.94.0, docs/diseno/para-la-agencia.md §2). Una sección nueva
 * del agente tiene que decirlo aquí: `tests/Feature/Agency/AgencyAgentTravelTest.php` falla si falta.
 *
 * - `GO` viaja: cómo habla y cómo atiende.
 * - `KEPT` se queda como lo tiene cada cliente: cuesta dinero, le escribe a alguien o decide quién responde. Lo apagado sigue apagado.
 * - `OWN` es de ese negocio: su ficha, sus cobros, su equipo y sus sistemas. Nunca sale.
 */
final class AgentTravel
{
    public const GO = 'go';

    public const KEPT = 'kept';

    public const OWN = 'own';

    /** Los campos de `AgentSettings`; los que tienen partes, parte por parte. */
    public const SETTINGS = [
        'persona_name' => self::GO, 'avatar' => self::GO, 'tone' => self::GO, 'scope' => self::GO, 'max_steps' => self::GO,
        'instructions' => self::GO, 'instruction_sections' => self::GO, 'routing' => self::GO,
        'personality' => ['style' => self::GO, 'address' => self::GO, 'emojis' => self::GO, 'length' => self::GO, 'greeting' => self::GO],
        'skills' => ['products' => self::GO, 'cart' => self::GO, 'orders' => self::GO, 'loyalty' => self::GO, 'booking' => self::GO, 'qualification' => self::GO,
            'quotes' => self::GO, 'knowledge' => self::GO, 'files' => self::GO, 'reviews' => self::GO, 'actions' => self::GO],
        'handoff_rules' => ['keywords' => self::GO, 'intents' => self::GO, 'on_sale' => self::GO, 'on_booking' => self::GO, 'notify_sale' => self::GO,
            'unreadable_media' => self::GO, 'unknown_answer' => self::GO, 'team_wait_minutes' => self::GO, 'hours' => self::OWN, 'out_of_hours' => self::OWN],
        'review' => ['topics' => self::GO, 'custom' => self::GO, 'hold_message' => self::GO, 'hold_text' => self::GO,
            'enabled' => self::KEPT, 'timeout_minutes' => self::KEPT, 'on_timeout' => self::KEPT],
        'organize' => ['labels' => self::GO, 'fields' => self::GO, 'notes' => self::GO, 'close' => self::GO, 'stage' => self::GO],
        'mail' => ['tone' => self::GO, 'length' => self::GO, 'emojis' => self::GO, 'greeting' => self::GO, 'closing' => self::GO, 'examples' => self::GO,
            'mode' => self::KEPT, 'addresses' => self::OWN],
        'attention' => self::KEPT, 'follow_up' => self::KEPT, 'discount_rules' => self::KEPT, 'permissions' => self::KEPT,
        'enabled' => self::KEPT, 'default_mode' => self::KEPT, 'learning' => self::KEPT, 'quality' => self::KEPT,
        'profile' => self::OWN, 'policies' => self::OWN, 'charges' => self::OWN,
    ];

    /** Los de un agente por función (`AgentProfile::SNAPSHOT_FIELDS`). */
    public const PROFILE = [
        'key' => self::GO, 'name' => self::GO, 'role' => self::GO, 'avatar' => self::GO, 'description' => self::GO, 'persona_name' => self::GO, 'personality' => self::GO,
        'scope' => self::GO, 'instruction_sections' => self::GO, 'skills' => self::GO, 'max_steps' => self::GO, 'transfer' => self::GO,
        'discount_rules' => self::KEPT, 'follow_up' => self::KEPT, 'actions' => self::OWN, 'handoff_assignees' => self::OWN,
    ];

    /** Los de un procedimiento. El ejemplo es de un chat de verdad. */
    public const PROCEDURE = [
        'key' => self::GO, 'name' => self::GO, 'trigger' => self::GO, 'steps' => self::GO, 'cautions' => self::GO, 'handoff' => self::GO, 'tools' => self::GO,
        'conditions' => self::GO, 'agents' => self::GO, 'status' => self::GO, 'origin' => self::GO, 'template_key' => self::GO, 'example' => self::OWN,
    ];

    /** «Lo que sabe»: las preguntas y los textos que escribió el equipo. Lo que salió de un chat es lo que aprendió ahí. */
    public const KNOWLEDGE = ['faq' => self::GO, 'text' => self::GO, 'file' => self::OWN, 'web' => self::OWN, 'from_chat' => self::OWN];

    /**
     * De unos ajustes, solo lo que viaja.
     *
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    public static function settings(array $settings): array
    {
        $out = [];
        foreach ($settings as $field => $value) {
            $says = self::SETTINGS[$field] ?? self::OWN;
            if ($says === self::GO) {
                $out[$field] = $value;
            } elseif (is_array($says) && is_array($value) && ($parts = array_intersect_key($value, array_filter($says, fn (string $s): bool => $s === self::GO))) !== []) {
                $out[$field] = $parts;
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, string>  $says
     * @return array<string, mixed>
     */
    public static function row(array $row, array $says): array
    {
        return array_filter($row, fn (string $field): bool => ($says[$field] ?? self::OWN) === self::GO, ARRAY_FILTER_USE_KEY);
    }

    /**
     * Un agente guardado antes de esta versión, sin lo que ya no viaja.
     *
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    public static function only(array $item): array
    {
        $rows = fn (mixed $list, array $says): array => array_values(array_map(fn (array $row): array => self::row($row, $says), array_filter((array) $list, 'is_array')));
        $item['settings'] = self::settings((array) ($item['settings'] ?? []));
        $item['procedures'] = $rows($item['procedures'] ?? [], self::PROCEDURE);
        $item['agents'] = $rows($item['agents'] ?? [], self::PROFILE);

        return $item;
    }

    /**
     * Lo que llega, puesto sobre lo que ese cliente tiene: lo que no viaja se queda como está.
     *
     * @param  array<string, mixed>  $here  la foto del agente de ese cliente (`AgentConfig::draftSnapshot`)
     * @param  array<string, mixed>  $item
     * @return array{schema: int, settings: array<string, mixed>, procedures: list<array<string, mixed>>, agents: list<array<string, mixed>>, routing: list<array<string, mixed>>}
     */
    public static function onto(array $here, array $item): array
    {
        $settings = (array) ($here['settings'] ?? []);
        foreach (self::settings((array) ($item['settings'] ?? [])) as $field => $value) {
            $settings[$field] = is_array(self::SETTINGS[$field]) ? array_replace((array) ($settings[$field] ?? []), (array) $value) : $value;
        }
        $mine = array_column(array_filter((array) ($here['agents'] ?? []), 'is_array'), null, 'key');
        $agents = array_map(fn (array $a): array => self::row($a, self::PROFILE) + ($mine[$a['key'] ?? ''] ?? ['actions' => [], 'handoff_assignees' => []]),
            array_values(array_filter((array) ($item['agents'] ?? []), 'is_array')));

        return ['schema' => (int) ($item['schema'] ?? $here['schema'] ?? 1), 'settings' => $settings,
            'procedures' => array_values(array_filter((array) ($item['procedures'] ?? []), 'is_array')), 'agents' => $agents, 'routing' => array_values((array) ($item['routing'] ?? []))];
    }
}
