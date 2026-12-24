<?php

declare(strict_types=1);

namespace App\Domain\Agency\Portable;

/**
 * Los paquetes guardados antes de que lo propio saliera como una marca (0.94.0, {@see OwnData}) se limpian al leerlos: con lo del negocio de
 * donde salieron si todavía se sabe (`TemplateVersions`) y, si no, con lo que se reconoce por su forma.
 */
final class PortableCleaner
{
    /**
     * @param  array<string, mixed>  $bundle
     * @return array<string, mixed>
     */
    public static function clean(array $bundle, ?OwnData $source = null): array
    {
        if ((int) ($bundle['own'] ?? 0) >= OwnData::RULES) {
            return $bundle;
        }
        $own = ($source ?? OwnData::unknown())->withDiscounts(...OwnAmounts::discounts($bundle));
        $item = (array) ($bundle['item'] ?? []);
        if (($bundle['kind'] ?? null) === 'widget') {
            $item = OwnAmounts::widget($item);
        }
        if (is_array($item['graph'] ?? null)) {
            $none = [];
            $item['graph'] = PortableGraph::clean($item['graph'], $none);
        }
        if (($bundle['kind'] ?? null) === 'agent') {
            $item = AgentTravel::only($item);
        }

        return ['own' => OwnData::RULES, 'item' => $own->neutral($item), 'templates' => (array) $own->neutral((array) ($bundle['templates'] ?? [])),
            'segments' => (array) $own->neutral((array) ($bundle['segments'] ?? []))] + $bundle;
    }
}
