<?php

declare(strict_types=1);

namespace App\Domain\Sites\Web;

use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Support\SiteCapabilities;
use App\Domain\Strategies\Support\StrategyContext;
use App\Domain\Workspaces\Models\Workspace;

/**
 * Qué va a funcionar con la línea de código y qué pide el plugin (0.95.0, docs/diseno/en-cualquier-web.md §3). Las dos listas salen de
 * `SiteCapabilities`: aquí solo se quita lo que a ese negocio no le dice nada (los comandos, y los productos a quien vende servicios).
 */
final class WebAbilities
{
    /** @return array{shop: bool, works: list<string>, missing: list<string>, reads_consent: bool} */
    public static function for(string $platform, bool $shop): array
    {
        $shop = $shop || SiteCapabilities::isShop($platform);
        $line = SiteCapabilities::from(SiteCapabilities::SCRIPT, $platform);
        $plugin = SiteCapabilities::from(SiteCapabilities::PLUGIN, $shop ? 'woocommerce' : 'wordpress');
        $silent = [SiteCapabilities::COMMANDS, ...($shop ? [] : [SiteCapabilities::PRODUCT_FEED])];

        return [
            'shop' => $shop,
            'works' => array_values(array_diff($line, $silent)),
            'missing' => array_values(array_diff($plugin, $line, $silent)),
            // Se dice antes de empezar: en esa plataforma no se sabe qué respondió la persona al aviso de cookies.
            'reads_consent' => WebGuide::for($platform)['reads_consent'],
        ];
    }

    /** @return array{shop: bool, works: list<string>, missing: list<string>, reads_consent: bool} */
    public static function of(Site $site): array
    {
        return self::for($site->platform, self::shop(Workspace::query()->findOrFail($site->workspace_id)));
    }

    /** @return array<string, array{shop: bool, works: list<string>, missing: list<string>, reads_consent: bool}> para cada una que se puede elegir */
    public static function all(Workspace $workspace): array
    {
        $shop = self::shop($workspace);

        return array_combine(WebGuide::PLATFORMS, array_map(fn (string $platform): array => self::for($platform, $shop), WebGuide::PLATFORMS));
    }

    /** ¿Se le habla de productos? */
    private static function shop(Workspace $workspace): bool
    {
        return ! StrategyContext::for($workspace)->speaksServices();
    }
}
