<?php

declare(strict_types=1);

namespace App\Domain\Measurement\AdSpend;

use App\Domain\Measurement\Enums\Platform;
use App\Domain\Measurement\Models\AdDestination;
use App\Domain\Measurement\Support\GoogleAccessToken;
use App\Domain\Measurement\Support\GoogleAdsHeaders;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Google Ads API: googleAds:searchStream con GAQL por grupo de anuncios y día, y Performance Max por campaña.
 * Necesita OAuth con el alcance `adwords` (la conexión de Google o el refresh
 * token pegado); el developer token ya es opcional (GoogleAdsHeaders).
 */
final class GoogleSpendImporter implements SpendImporter
{
    public function __construct(private readonly GoogleAccessToken $tokens) {}

    public function supports(AdDestination $destination): bool
    {
        return $destination->platform === Platform::Google
            && $destination->credential('ads_customer_id') !== null
            && $destination->hasGoogleAuth('https://www.googleapis.com/auth/adwords');
    }

    public function fetch(AdDestination $destination, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $between = sprintf("segments.date BETWEEN '%s' AND '%s'", $from->toDateString(), $to->toDateString());
        $rows = [];
        foreach ($this->search($destination, 'SELECT campaign.id, campaign.name, ad_group.id, segments.date, metrics.cost_micros, metrics.impressions, metrics.clicks, customer.currency_code FROM ad_group WHERE '.$between) as $r) {
            $rows[] = self::row($r, isset($r['adGroup']['id']) ? (string) $r['adGroup']['id'] : null);
        }
        // Performance Max no tiene grupos de anuncios: su gasto no sale en `ad_group` y se lee por campaña (0.69.8).
        $pmax = "SELECT campaign.id, campaign.name, segments.date, metrics.cost_micros, metrics.impressions, metrics.clicks, customer.currency_code FROM campaign WHERE campaign.advertising_channel_type = 'PERFORMANCE_MAX' AND ".$between;
        foreach ($this->search($destination, $pmax) as $r) {
            $rows[] = self::row($r, null);
        }

        return $rows;
    }

    /**
     * Las filas de una consulta GAQL; searchStream devuelve una lista de lotes, cada uno con `results`.
     *
     * @return list<array<string, mixed>>
     */
    private function search(AdDestination $destination, string $gaql): array
    {
        $customer = (string) preg_replace('/\D/', '', (string) $destination->credential('ads_customer_id'));
        $url = GoogleAdsHeaders::url("customers/{$customer}/googleAds:searchStream");
        $response = Http::timeout(60)->withToken($this->tokens->for($destination))->withHeaders(GoogleAdsHeaders::for($destination))->asJson()->post($url, ['query' => $gaql]);
        if (! $response->successful()) {
            throw new RuntimeException(__('Google Ads no entregó el gasto (HTTP :status): :msg', ['status' => $response->status(), 'msg' => (string) $response->json('0.error.message', $response->json('error.message', ''))]));
        }
        $results = [];
        foreach ((array) $response->json() as $batch) {
            foreach ((array) (is_array($batch) ? ($batch['results'] ?? []) : []) as $r) {
                if (is_array($r)) {
                    $results[] = $r;
                }
            }
        }

        return $results;
    }

    /** @param array<string, mixed> $r */
    private static function row(array $r, ?string $adGroup): SpendRow
    {
        return new SpendRow(
            (string) $r['segments']['date'],
            (string) $r['campaign']['id'],
            $r['campaign']['name'] ?? null,
            $adGroup,
            null,
            number_format(((int) ($r['metrics']['costMicros'] ?? 0)) / 1_000_000, 2, '.', ''),
            strtoupper((string) ($r['customer']['currencyCode'] ?? 'USD')),
            (int) ($r['metrics']['impressions'] ?? 0),
            (int) ($r['metrics']['clicks'] ?? 0),
        );
    }
}
