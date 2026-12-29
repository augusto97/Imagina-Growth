<?php

declare(strict_types=1);

namespace App\Domain\Templates\Http;

use App\Domain\Commerce\Contracts\RecommendationService;
use App\Domain\Commerce\Data\RecommendationContext;
use App\Domain\Templates\Queries\EmailCatalog;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * El carrusel de productos del correo en el editor (modulos.md M08, 0.34.0): qué listas tienen productos, las
 * categorías de la tienda y los productos de la lista elegida, para verlos antes de ponerlos en el correo.
 * `GET templates/catalog?list=` (`ws.viewDashboards`, como el selector de variables).
 */
final class EmailCatalogController
{
    /** Listas que el carrusel ofrece además de las del catálogo: salen del motor de recomendaciones. */
    public const RECOMMENDATION_LISTS = ['mas_vendidos', 'para_ti'];

    public function __construct(private readonly CurrentWorkspace $current) {}

    public function show(Request $request, RecommendationService $recommendations): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');
        $data = $request->validate(['list' => ['sometimes', 'string', 'max:60', 'regex:/^(novedades|en_oferta|mas_vendidos|para_ti|categoria_[0-9A-Za-z]{1,40})$/']]);
        $workspace = $this->current->get();
        $list = (string) ($data['list'] ?? 'novedades');
        $overview = EmailCatalog::overview($workspace->id);
        $site = $overview['available'] ? EmailCatalog::site($workspace->id) : null;
        $products = match (true) {
            $site === null => [],
            // «Para cada persona» se ve con los más vendidos: es lo que recibe quien todavía no tiene historial.
            in_array($list, self::RECOMMENDATION_LISTS, true) => $recommendations->recommend('best_sellers_category', new RecommendationContext(siteId: $site['id']), EmailCatalog::LIMIT),
            default => EmailCatalog::products($workspace->id, $list),
        };

        return response()->json($overview + [
            'list' => $list,
            'products' => array_map(fn (array $p) => [
                'id' => $p['id'],
                'name' => $p['name'],
                'image' => $p['image'],
                'url' => $p['url'],
                'price' => $p['sale_price'] ?? $p['price'],
                'plus_tax' => $p['plus_tax'],
                'regular_price' => $p['regular_price'],
                'on_sale' => $p['sale_price'] !== null && $p['regular_price'] !== null && (float) $p['sale_price'] < (float) $p['regular_price'],
                'currency' => $p['currency'],
            ], $products),
        ]);
    }
}
