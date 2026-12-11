<?php

declare(strict_types=1);

namespace App\Domain\Recommendations\Http\Api;

use App\Domain\Recommendations\Queries\OnsiteCommerceStats;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Resultados de las recomendaciones y los banners de la tienda (0.30.0, W5): vistas, clics, agregados al carrito y ventas
 * por tipo, por banner y por día (OnsiteCommerceStats). Ver: viewDashboards.
 */
final class OnsiteCommerceStatsController
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly OnsiteCommerceStats $stats) {}

    /** GET /api/w/{ws}/onsite-commerce/recommendations/stats?days=30 */
    public function recommendations(Request $request): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');

        return response()->json($this->stats->recommendations($this->current->get(), $this->days($request)));
    }

    /** GET /api/w/{ws}/onsite-commerce/banners/stats?days=30 */
    public function banners(Request $request): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');

        return response()->json($this->stats->banners($this->current->get(), $this->days($request)));
    }

    private function days(Request $request): int
    {
        $data = $request->validate(['days' => ['nullable', 'integer', Rule::in(OnsiteCommerceStats::RANGES)]]);

        return (int) ($data['days'] ?? 30);
    }
}
