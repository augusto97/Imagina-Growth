<?php

declare(strict_types=1);

namespace App\Domain\Measurement\Queries;

use App\Domain\Measurement\Models\AdSpendDaily;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;

/** Gasto importado por plataforma, campaña y día (lo usa también el tablero de Canales). */
final class SpendSummaryQuery
{
    /** Solo un tope de seguridad: ninguna cuenta real llega a tantas campañas en 90 días. */
    private const MAX_CAMPAIGNS = 1000;

    public function __construct(private readonly AdSpendInCurrency $spend) {}

    /** @return array<string, mixed> */
    public function handle(Workspace $workspace, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $base = fn () => AdSpendDaily::query()->whereBetween('date', [$from->toDateString(), $to->toDateString()]);

        return [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            // Las redes a las que les faltan días (0.75.0): «Gasto desde el 12 de diciembre».
            'notes' => AdSpendInCurrency::notes($this->spend->coverage($workspace, $from->toDateString(), $to->toDateString())),
            'by_platform' => $base()->groupBy('platform', 'currency')
                ->selectRaw('platform, currency, SUM(spend) AS spend, SUM(impressions) AS impressions, SUM(clicks) AS clicks')
                ->orderByDesc('spend')->get()
                ->map(fn ($r) => ['platform' => $r->platform, 'currency' => $r->currency, 'spend' => number_format((float) $r->getAttribute('spend'), 2, '.', ''), 'impressions' => (int) $r->getAttribute('impressions'), 'clicks' => (int) $r->getAttribute('clicks')])->values(),
            // Una fila por campaña aunque la renombren, con su nombre más reciente, y todas: la pantalla muestra 25 y «Ver más» (0.81.0).
            'by_campaign' => $base()->groupBy('platform', 'campaign_id', 'currency')
                ->selectRaw('platform, campaign_id, SUBSTRING(MAX(CONCAT(date, campaign_name)), 11) AS campaign_name, currency, SUM(spend) AS spend, SUM(impressions) AS impressions, SUM(clicks) AS clicks')
                ->orderByDesc('spend')->orderBy('campaign_id')->limit(self::MAX_CAMPAIGNS)->get()
                ->map(fn ($r) => ['platform' => $r->platform, 'campaign_id' => $r->campaign_id, 'campaign_name' => $r->campaign_name, 'currency' => $r->currency, 'spend' => number_format((float) $r->getAttribute('spend'), 2, '.', ''), 'impressions' => (int) $r->getAttribute('impressions'), 'clicks' => (int) $r->getAttribute('clicks')])->values(),
            'daily' => $base()->groupBy('date', 'platform', 'currency')
                ->selectRaw('date, platform, currency, SUM(spend) AS spend')
                ->orderBy('date')->get()
                ->map(fn ($r) => ['date' => CarbonImmutable::parse((string) $r->getRawOriginal('date'))->toDateString(), 'platform' => $r->platform, 'currency' => $r->currency, 'spend' => number_format((float) $r->getAttribute('spend'), 2, '.', '')])->values(),
        ];
    }
}
