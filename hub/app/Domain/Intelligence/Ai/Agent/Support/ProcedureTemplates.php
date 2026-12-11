<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Intelligence\Ai\Agent\Models\AgentProcedure;
use App\Domain\Strategies\Support\StrategyContext;
use App\Domain\Workspaces\Models\Workspace;

/**
 * Plantillas de procedimientos por tipo de negocio (0.17.0): las de tienda (devoluciones, cambio de talla, contraentrega,
 * envíos, transferencia, agotado, mayoristas) y las de servicios (agendar, reprogramar, cotizar, precios, primera vez,
 * urgencias). Cada una escrita como «Cuando… / Haz… / Cuidado con…». Los textos están en `lang/es/procedures.php` con lo
 * regional encima (`lang/es_MX`, `lang/es_VE`); aquí solo las herramientas de cada una. Lo que va entre [corchetes] se
 * completa antes de activarla.
 */
final class ProcedureTemplates
{
    /** @var array<string, array<string, list<string>>> grupo → clave → herramientas que usa */
    private const TOOLS = [
        'store' => [
            'devoluciones' => ['get_order_status'],
            'cambio_talla' => ['search_products', 'get_order_status'],
            'contraentrega' => [],
            'envios' => ['get_order_status'],
            'transferencia' => [],
            'agotado' => ['search_products', 'get_product'],
            'mayoristas' => ['search_products'],
        ],
        'services' => [
            'agendar' => ['list_booking_services', 'offer_appointment_slots'],
            'reprogramar' => ['my_appointments', 'reschedule_appointment', 'cancel_appointment'],
            'cotizar' => ['list_quote_calculators', 'calculate_quote', 'get_qualification', 'save_qualification_answer'],
            'precios' => ['list_booking_services'],
            'primera_vez' => ['list_booking_services', 'offer_appointment_slots'],
            'urgencias' => [],
        ],
    ];

    /**
     * Todas, con `recommended` para las del tipo de negocio (un negocio con tienda y servicios ve las dos recomendadas).
     *
     * @return list<array{key: string, group: string, recommended: bool, name: string, trigger: string, steps: string, cautions: string, handoff: string, example: string, tools: list<string>, placeholders: list<string>}>
     */
    public static function for(Workspace $workspace): array
    {
        $type = StrategyContext::for($workspace)->businessType();
        $out = [];
        foreach (self::TOOLS as $group => $items) {
            foreach (array_keys($items) as $key) {
                $template = self::find($key);
                if ($template !== null) {
                    $out[] = $template + ['recommended' => $type === 'both' || $type === $group];
                }
            }
        }
        usort($out, fn (array $a, array $b) => (int) $b['recommended'] <=> (int) $a['recommended']);

        return $out;
    }

    /**
     * Una plantilla en el idioma del espacio de trabajo, o null si no existe.
     *
     * @return array{key: string, group: string, name: string, trigger: string, steps: string, cautions: string, handoff: string, example: string, tools: list<string>, placeholders: list<string>}|null
     */
    public static function find(string $key): ?array
    {
        foreach (self::TOOLS as $group => $items) {
            if (! array_key_exists($key, $items)) {
                continue;
            }
            $texts = (array) __("procedures.{$group}.{$key}");
            $text = fn (string $field): string => trim((string) ($texts[$field] ?? ''));
            $template = [
                'key' => $key, 'group' => $group, 'name' => $text('name'), 'trigger' => $text('trigger'), 'steps' => $text('steps'),
                'cautions' => $text('cautions'), 'handoff' => $text('handoff'), 'example' => $text('example'), 'tools' => $items[$key],
            ];

            return $template + ['placeholders' => AgentProcedure::placeholdersIn(
                $template['name'].' '.$template['trigger'].' '.$template['steps'].' '.$template['cautions'].' '.$template['handoff'])];
        }

        return null;
    }

    /** @return list<string> */
    public static function keys(): array
    {
        return array_merge(...array_map(fn (array $items) => array_keys($items), array_values(self::TOOLS)));
    }
}
