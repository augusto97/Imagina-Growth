<?php

declare(strict_types=1);

namespace App\Domain\Billing\Http;

use App\Domain\Billing\Platform\PlatformAiUsage;
use App\Domain\Intelligence\Ai\Keys\Actions\SyncAiModelPrices;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Plataforma → IA (0.71.0): lo que se le paga al proveedor de IA en el mes, lo de cada cliente y lo de las claves
 * propias. routes/platform.php, solo quien administra la plataforma (EnsurePlatformAdmin).
 */
final class PlatformAiUsageController
{
    /** GET /api/platform/ai-usage?month=Y-m */
    public function show(Request $request, PlatformAiUsage $report): JsonResponse
    {
        $data = $request->validate(['month' => ['nullable', 'date_format:Y-m']]);

        return response()->json($report->handle(isset($data['month']) ? (string) $data['month'] : null));
    }

    /** POST /api/platform/ai-prices/sync — trae ya la lista pública de precios de los modelos. */
    public function syncPrices(SyncAiModelPrices $sync): JsonResponse
    {
        $status = $sync->handle();

        return response()->json($status, $status['ok'] ? 200 : 502);
    }
}
