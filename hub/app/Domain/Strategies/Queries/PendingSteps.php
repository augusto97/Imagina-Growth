<?php

declare(strict_types=1);

namespace App\Domain\Strategies\Queries;

use App\Domain\Strategies\Blocks\BlockState;
use App\Domain\Strategies\Blocks\FlowBlock;
use App\Domain\Strategies\StrategyRegistry;
use App\Domain\Strategies\Support\Requirement;
use App\Domain\Strategies\Support\StrategyContext;
use App\Domain\Strategies\Support\StrategyDefinition;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\NavTools;

/**
 * El paso que le falta a una estrategia prendida, dentro de la herramienta donde se ajusta (0.20.0, investigación de
 * competencia #15; docs/diseno/enfoque-v3.md §2.3): en Automatizaciones, Puntos, Reseñas, el estudio del agente… arriba
 * sale lo que espera cada estrategia activa que usa esa pantalla, con una línea y el botón que lo resuelve.
 *
 * No hay reglas nuevas: sale de lo que ya calcula el catálogo (`StrategyCatalog::evaluate`) y en este orden, uno por
 * estrategia (el más urgente):
 *
 * 1. `problem`: un problema del bloque prendido (canal caído, plantilla rechazada, web desconectada, IA apagada, el
 *    envío a los anuncios con error), con su arreglo en `FIXES`.
 * 2. `requirement`: un requisito que dejó de cumplirse (obligatorio) o uno opcional pendiente, como las plantillas de
 *    WhatsApp que Meta todavía no aprueba mientras los mensajes salen por correo.
 * 3. `part`: un flujo de apoyo que no se pudo prender (le falta un canal o una plantilla), con lo que le falta.
 *
 * La pantalla de cada bloque (`SCREENS`) son las herramientas de Estrategias (`NavTools::BLOCK_TOOLS`) más las de otras
 * secciones donde vive una estrategia (el agente, la bandeja, anuncios, la agenda, los leads): claves de `NavItem`.
 */
final class PendingSteps
{
    /**
     * Tipo de bloque → pantallas fuera de las herramientas de Estrategias. La bandeja es un lienzo que no monta el aviso
     * (`StrategyPendingSteps`): lo de la asignación sale también en el estudio del agente, junto a «Avisos y traspasos».
     */
    private const OTHER_SCREENS = [
        'sales_agent' => ['agent'],
        'inbox_assignment' => ['inbox', 'agent'],
        'ad_destinations' => ['measurement'],
        'audiences' => ['measurement'],
        'booking_reminders' => ['agenda'],
        'qualification' => ['leads'],
    ];

    /**
     * Lo que una pantalla ya explica con su propio aviso: arriba no se repite y sale el paso siguiente, si hay. El
     * estudio del agente avisa «El agente no puede responder todavía» cuando la IA no está disponible.
     */
    private const SELF_EXPLAINED = [
        'agent' => ['ai_unavailable', 'ai'],
    ];

    /** Dónde se arregla cada problema (ruta relativa a /w/:ws). */
    public const FIXES = [
        'channel_down' => 'canales',
        'no_channel' => 'canales',
        'template_rejected' => 'canales/plantillas-whatsapp',
        'site_down' => 'sitios',
        'web_cannot' => 'sitios',
        'ai_unavailable' => 'ia',
        'destination_error' => 'medicion',
        'no_pixel' => 'conexiones',
        'plugin_outdated' => 'sitios',
    ];

    public function __construct(private readonly StrategyCatalog $catalog) {}

    /** Dónde se arregla: la plantilla que falta se elige en la pantalla de su bloque (0.81.0); lo demás, en `FIXES`. */
    public static function fixFor(string $problem, BlockState $state): ?string
    {
        return $problem === 'wa_template' ? $state->to : (self::FIXES[$problem] ?? null);
    }

    /** @return list<string> todas las pantallas que pueden mostrar un paso pendiente */
    public static function screens(): array
    {
        $out = [];
        foreach ([...array_values(NavTools::BLOCK_TOOLS), ...array_values(self::OTHER_SCREENS)] as $keys) {
            foreach ($keys as $key) {
                $out[$key] = true;
            }
        }

        return array_keys($out);
    }

    /**
     * Las pantallas de una estrategia (las de todos sus bloques).
     *
     * @return list<string>
     */
    public static function screensOf(StrategyDefinition $definition): array
    {
        $out = [];
        foreach ($definition->blocks as $block) {
            foreach (NavTools::BLOCK_TOOLS[$block->kind()] ?? self::OTHER_SCREENS[$block->kind()] ?? [] as $key) {
                $out[$key] = true;
            }
        }

        return array_keys($out);
    }

    /**
     * Los pasos pendientes de las estrategias prendidas que usan esa pantalla.
     *
     * @return list<array{strategy: string, name: string, kind: string, code: string, title: string, action: string|null, to: string|null, tone: string}>
     */
    public function forScreen(Workspace $workspace, string $screen): array
    {
        $ctx = StrategyContext::for($workspace);
        $out = [];
        foreach (StrategyRegistry::all() as $definition) {
            if (! in_array($screen, self::screensOf($definition), true)) {
                continue;
            }
            $eval = $this->catalog->evaluate($definition, $ctx);
            if (! in_array($eval['status'], ['active', 'attention'], true)) {
                continue;
            }
            $step = $this->firstStep($definition, $ctx, $eval, self::SELF_EXPLAINED[$screen] ?? []);
            if ($step !== null) {
                $out[] = ['strategy' => $definition->key, 'name' => $this->catalog->texts($definition->key, $ctx)['name']] + $step;
            }
        }
        // Lo que frena (un problema, un requisito obligatorio) antes que lo que conviene.
        usort($out, fn (array $a, array $b) => ($a['tone'] === 'warning' ? 0 : 1) <=> ($b['tone'] === 'warning' ? 0 : 1));

        return $out;
    }

    /**
     * @param  array{status: string, state: BlockState, requirements: list<Requirement>, missing_modules: list<string>}  $eval
     * @param  list<string>  $skip  lo que la pantalla ya explica (`SELF_EXPLAINED`)
     * @return array{kind: string, code: string, title: string, action: string|null, to: string|null, tone: string}|null
     */
    private function firstStep(StrategyDefinition $definition, StrategyContext $ctx, array $eval, array $skip): ?array
    {
        $problem = array_values(array_diff($eval['state']->problems, $skip))[0] ?? null;
        if ($problem !== null) {
            return [
                'kind' => 'problem', 'code' => $problem, 'title' => __('strategies.problems.'.$problem),
                'action' => __('strategies.pending.fix.'.$problem), 'to' => self::fixFor($problem, $eval['state']), 'tone' => 'warning',
            ];
        }
        $missing = array_values(array_filter($eval['requirements'], fn (Requirement $r) => ! $r->met && $r->key !== 'module' && ! in_array($r->key, $skip, true)));
        usort($missing, fn (Requirement $a, Requirement $b) => (int) $b->required <=> (int) $a->required);
        if (($requirement = $missing[0] ?? null) !== null) {
            return self::fromRequirement('requirement', $requirement, null);
        }
        foreach ($definition->blocks as $i => $block) {
            if ($i === 0 || ! $block instanceof FlowBlock || $block->state($ctx)->status !== BlockState::OFF || ! $block->available() || ! $block->applies($ctx)) {
                continue;
            }
            foreach ((new FlowBlock($block->libraryKey))->requirements($ctx) as $requirement) {
                if ($requirement->blocks()) {
                    return self::fromRequirement('part', $requirement, __('strategies.pending.part', ['name' => $block->libraryName()]));
                }
            }
        }

        return null;
    }

    /** @return array{kind: string, code: string, title: string, action: string|null, to: string|null, tone: string} */
    private static function fromRequirement(string $kind, Requirement $requirement, ?string $prefix): array
    {
        $data = $requirement->toArray();
        $line = $data['hint'] ?? $data['label'];

        return [
            'kind' => $kind, 'code' => $requirement->key,
            'title' => $prefix !== null ? $prefix.' '.$line : $line,
            'action' => $data['action'], 'to' => $data['to'],
            'tone' => $kind === 'requirement' && $requirement->required ? 'warning' : 'info',
        ];
    }
}
