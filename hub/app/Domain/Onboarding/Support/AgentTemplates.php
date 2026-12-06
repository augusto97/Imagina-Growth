<?php

declare(strict_types=1);

namespace App\Domain\Onboarding\Support;

/**
 * Plantillas del agente por oficio (0.15.0, docs/diseno/enfoque-v3.md §5 y la investigación de competencia #10): un
 * punto de partida que se elige al empezar («Vendedor», «Recepcionista»…) y que cambia el tono, las habilidades
 * prendidas y las instrucciones propias. Todo se puede cambiar después en el estudio del agente.
 */
final class AgentTemplates
{
    /**
     * Cómo habla, qué habilidades apaga (las demás siguen prendidas) y para qué negocios se ofrece.
     *
     * @var array<string, array{personality: array<string, string>, skills_off: list<string>, audience: list<string>}>
     */
    public const TEMPLATES = [
        'seller' => ['personality' => ['style' => 'warm', 'emojis' => 'few', 'length' => 'short'], 'skills_off' => ['booking', 'qualification'], 'audience' => ['store', 'both']],
        'receptionist' => ['personality' => ['style' => 'professional', 'emojis' => 'few', 'length' => 'short'], 'skills_off' => ['cart', 'loyalty'], 'audience' => ['services', 'both']],
        'advisor' => ['personality' => ['style' => 'professional', 'emojis' => 'none', 'length' => 'normal'], 'skills_off' => ['cart', 'loyalty'], 'audience' => ['services', 'both']],
        'support' => ['personality' => ['style' => 'warm', 'emojis' => 'few', 'length' => 'short'], 'skills_off' => [], 'audience' => ['store', 'services', 'both']],
    ];

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::TEMPLATES);
    }

    /** La que conviene por la vertical y el tipo de negocio. */
    public static function recommended(?string $vertical, ?string $businessType): string
    {
        return match (true) {
            in_array($vertical, ['health', 'hospitality', 'automotive'], true) => 'receptionist',
            $businessType === 'services' || in_array($vertical, ['professional', 'education', 'real_estate', 'b2b'], true) => 'advisor',
            default => 'seller',
        };
    }

    /**
     * Las que se ofrecen a ese negocio, la recomendada primero, con sus textos.
     *
     * @return list<array{key: string, name: string, description: string, instructions: string, recommended: bool}>
     */
    public static function options(?string $vertical, ?string $businessType): array
    {
        $type = $businessType ?? 'store';
        $best = self::recommended($vertical, $type);
        $out = [];
        foreach (self::TEMPLATES as $key => $template) {
            if (! in_array($type, $template['audience'], true) && $key !== $best) {
                continue;
            }
            $out[] = ['key' => $key, 'name' => (string) __("onboarding.agent_templates.{$key}.name"), 'description' => (string) __("onboarding.agent_templates.{$key}.description"),
                'instructions' => (string) __("onboarding.agent_templates.{$key}.instructions"), 'recommended' => $key === $best];
        }
        usort($out, fn (array $a, array $b) => (int) $b['recommended'] <=> (int) $a['recommended']);

        return $out;
    }

    /**
     * Lo que la plantilla cambia en los ajustes del agente.
     *
     * @return array{personality: array<string, string>, skills: array<string, bool>, instructions: string}
     */
    public static function settings(string $key): array
    {
        $template = self::TEMPLATES[$key] ?? self::TEMPLATES['seller'];

        return [
            'personality' => $template['personality'],
            'skills' => array_fill_keys($template['skills_off'], false),
            'instructions' => (string) __("onboarding.agent_templates.{$key}.instructions"),
        ];
    }
}
