<?php

declare(strict_types=1);

namespace App\Domain\Agency\Portable;

use App\Domain\Flows\Models\Flow;
use App\Domain\Onsite\Models\OnsiteWidget;
use App\Domain\Strategies\Blocks\FlowBlock;
use App\Domain\Strategies\Blocks\WebChatBlock;
use App\Domain\Strategies\Blocks\WidgetBlock;
use App\Domain\Strategies\Queries\StrategyCatalog;
use App\Domain\Strategies\StrategyRegistry;
use App\Domain\Strategies\Support\StrategyCache;
use App\Domain\Strategies\Support\StrategyContext;
use App\Domain\Strategies\Support\StrategyDefinition;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * «Copiar esta estrategia a…» y las estrategias de un kit (0.31.0, revisión de módulos A3, M22): una estrategia prendida
 * de un cliente en forma portable. Viaja lo que la estrategia instala y se puede copiar —sus flujos de la biblioteca y sus
 * widgets— por {@see PortableExporter}/{@see PortableImporter}, sin IDs ni datos personales; en el destino todo llega en
 * borrador y la estrategia queda lista para prenderla desde Estrategias (`FlowBlock` y `WidgetBlock` toman el borrador
 * copiado en lugar de crear otro). Lo demás (programas de puntos o referidos, reseñas, el agente…) no se copia: se
 * configura al prenderla, con una advertencia.
 *
 * Paquete: {format, key, name, audience, pieces: [paquete portable], warnings}.
 */
final class PortableStrategy
{
    public const FORMAT = 'igr.strategy/1';

    public function __construct(
        private readonly CurrentWorkspace $current,
        private readonly StrategyCatalog $catalog,
        private readonly PortableExporter $exporter,
        private readonly PortableImporter $importer,
        private readonly RecordAuditLog $audit,
    ) {}

    /**
     * Las estrategias prendidas del cliente que tienen algo que copiar.
     *
     * @return list<array{key: string, name: string, goal: string, audience: string, pieces: list<array{kind: string, id: string, name: string}>, partial: bool}>
     */
    public function copyable(Workspace $source): array
    {
        return $this->current->run($source, function () use ($source): array {
            $ctx = StrategyContext::for($source);
            $out = [];
            foreach (StrategyRegistry::all() as $definition) {
                $pieces = $this->pieces($definition, $ctx);
                if ($pieces === [] || ! in_array($this->catalog->evaluate($definition, $ctx)['status'], StrategyCatalog::ON, true)) {
                    continue;
                }
                $out[] = ['key' => $definition->key, 'name' => $this->catalog->texts($definition->key, $ctx)['name'], 'goal' => $definition->goal,
                    'audience' => $definition->audience, 'pieces' => $pieces, 'partial' => self::hasOtherBlocks($definition)];
            }

            return $out;
        });
    }

    /**
     * La estrategia prendida del cliente en forma portable.
     *
     * @return array{format: string, key: string, name: string, audience: string, pieces: list<array<string, mixed>>, warnings: list<string>}
     */
    public function export(Workspace $source, string $key): array
    {
        $definition = StrategyRegistry::find($key) ?? throw ValidationException::withMessages(['strategy' => __('Esa estrategia no existe.')]);
        $found = collect($this->copyable($source))->firstWhere('key', $key);
        if ($found === null) {
            throw ValidationException::withMessages(['strategy' => __('Esa estrategia no está prendida en este cliente o no tiene nada que copiar.')]);
        }
        $pieces = [];
        $warnings = [];
        foreach ($found['pieces'] as $piece) {
            $bundle = $this->exporter->export($source, $piece['kind'], $piece['id']);
            $pieces[] = $bundle;
            $warnings = [...$warnings, ...$bundle['warnings']];
        }
        if ($found['partial']) {
            $warnings[] = __('Lo demás de «:name» (programas, reseñas o el agente) no se copia: se configura al prenderla en el cliente.', ['name' => $found['name']]);
        }

        return ['format' => self::FORMAT, 'key' => $definition->key, 'name' => $found['name'], 'audience' => $definition->audience, 'pieces' => $pieces,
            'warnings' => array_values(array_unique($warnings))];
    }

    /**
     * La estrategia en el destino, toda en borrador y en una transacción: si una pieza no entra, no queda nada a medias.
     * Un destino que ya la tiene prendida no se toca.
     *
     * @param  array<string, mixed>  $package
     * @return array{key: string, name: string, items: list<array{kind: string, id: string, name: string}>, warnings: list<string>}
     */
    public function import(Workspace $target, array $package, User $user): array
    {
        $key = (string) ($package['key'] ?? '');
        $definition = StrategyRegistry::find($key);
        if (($package['format'] ?? null) !== self::FORMAT || $definition === null || ! is_array($package['pieces'] ?? null)) {
            throw ValidationException::withMessages(['strategy' => __('La estrategia no tiene un formato válido.')]);
        }
        $name = (string) ($package['name'] ?? $key);
        $warnings = array_values(array_filter((array) ($package['warnings'] ?? []), 'is_string'));
        $pieces = $this->current->run($target, function () use ($target, $definition, $name, $package, &$warnings): array {
            $ctx = StrategyContext::for($target);
            if (in_array($this->catalog->evaluate($definition, $ctx)['status'], StrategyCatalog::ON, true)) {
                throw ValidationException::withMessages(['workspaces' => __('Este cliente ya tiene «:name» prendida.', ['name' => $name])]);
            }
            if (! $ctx->serves($definition)) {
                $warnings[] = __('«:name» no es para el tipo de negocio de este cliente: revísala antes de prenderla.', ['name' => $name]);
            }

            [$missing, $skipped] = $this->missingPieces($ctx, (array) $package['pieces']);
            foreach ($skipped as $piece) {
                $warnings[] = __('«:name» no se copió: este cliente ya tiene uno igual sin prender y se usa ese.', ['name' => $piece]);
            }

            return $missing;
        });
        if ($pieces === []) {
            throw ValidationException::withMessages(['workspaces' => __('Este cliente ya tiene lo de «:name» sin prender: revísalo en sus Estrategias.', ['name' => $name])]);
        }

        $items = DB::transaction(function () use ($target, $pieces, $user, &$warnings): array {
            $items = [];
            foreach ($pieces as $bundle) {
                $result = $this->importer->import($target, (array) $bundle, $user);
                $items[] = ['kind' => $result['kind'], 'id' => $result['id'], 'name' => $result['name']];
                $warnings = [...$warnings, ...$result['warnings']];
            }

            return $items;
        });
        StrategyCache::bump($target->id);
        $warnings[] = __('Quedó en borrador: prende «:name» desde Estrategias del cliente cuando la revises.', ['name' => $name]);
        // Sin decir de quién: un cliente nunca sabe de otro (0.94.0).
        $this->audit->handle('agency.strategy_received', null, ['strategy' => $definition->key, 'pieces' => count($items)],
            $target->id, (string) $target->account_id, $user->id);

        return ['key' => $definition->key, 'name' => $name, 'items' => $items, 'warnings' => array_values(array_unique($warnings))];
    }

    /**
     * Lo que se copia de cada bloque: el flujo de la biblioteca que la hace andar (activo, esperando a Meta, en pausa o
     * el primero) y el widget activo o en pausa de sus tipos.
     *
     * @return list<array{kind: string, id: string, name: string}>
     */
    private function pieces(StrategyDefinition $definition, StrategyContext $ctx): array
    {
        $pieces = [];
        foreach ($definition->blocks as $block) {
            if ($block instanceof FlowBlock) {
                $flows = $ctx->flows($block->libraryKey);
                $row = $flows->firstWhere('status', Flow::ACTIVE)
                    ?? $flows->first(fn ($f) => $f->status === Flow::DRAFT && ($f->waiting_since ?? null) !== null)
                    ?? $flows->firstWhere('status', Flow::PAUSED)
                    ?? $flows->first();
                $flow = $row !== null ? Flow::query()->find((string) $row->id) : null;
                if ($flow !== null) {
                    $pieces[] = ['kind' => 'flow', 'id' => $flow->publicId(), 'name' => $flow->name];
                }
            } elseif ($block instanceof WidgetBlock || $block instanceof WebChatBlock) {
                $kinds = $block instanceof WidgetBlock ? $block->kinds : WebChatBlock::KINDS;
                $widgets = $ctx->widgets()->whereIn('kind', $kinds);
                $row = $widgets->firstWhere('status', 'active') ?? $widgets->firstWhere('status', 'paused');
                $widget = $row !== null ? OnsiteWidget::query()->find((string) $row->id) : null;
                if ($widget !== null) {
                    $pieces[] = ['kind' => 'widget', 'id' => $widget->publicId(), 'name' => $widget->name];
                }
            }
        }

        return $pieces;
    }

    /**
     * Las piezas que el destino no tiene ya: al prenderla, `FlowBlock` toma el primer flujo de su clave de la biblioteca
     * y `WidgetBlock` el widget de su tipo en pausa o en borrador, así una segunda copia solo dejaría duplicados.
     *
     * @param  array<int|string, mixed>  $bundles
     * @return array{0: list<array<string, mixed>>, 1: list<string>} Las piezas que faltan y los nombres de las que se saltaron.
     */
    private function missingPieces(StrategyContext $ctx, array $bundles): array
    {
        $out = [];
        $skipped = [];
        foreach ($bundles as $bundle) {
            $bundle = (array) $bundle;
            $item = (array) ($bundle['item'] ?? []);
            $name = (string) ($bundle['name'] ?? '');
            $has = match ($bundle['kind'] ?? null) {
                'flow' => is_string($item['template_key'] ?? null) && $ctx->flows($item['template_key'])->isNotEmpty(),
                'widget' => $ctx->widgets()->where('kind', $item['kind'] ?? null)->whereIn('status', ['paused', 'draft'])->isNotEmpty(),
                default => false,
            };
            if ($has) {
                $skipped[] = $name;

                continue;
            }
            $out[] = $bundle;
        }

        return [$out, $skipped];
    }

    private static function hasOtherBlocks(StrategyDefinition $definition): bool
    {
        foreach ($definition->blocks as $block) {
            if (! $block instanceof FlowBlock && ! $block instanceof WidgetBlock && ! $block instanceof WebChatBlock) {
                return true;
            }
        }

        return false;
    }
}
