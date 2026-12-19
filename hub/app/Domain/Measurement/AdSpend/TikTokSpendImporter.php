<?php

declare(strict_types=1);

namespace App\Domain\Measurement\AdSpend;

use App\Domain\Measurement\Enums\Platform;
use App\Domain\Measurement\Models\AdDestination;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * TikTok Business API: `report/integrated/get` (informe sincrónico básico) por anuncio y día, con `spend`,
 * `impressions`, `clicks` y los atributos `campaign_id`, `campaign_name`, `adgroup_id` y `currency`.
 *
 * Según la documentación vigente (0.69.7): con `stat_time_day` el rango va hasta 30 días por consulta, así que un
 * rango más largo se pide por tramos; y por defecto TikTok deja fuera los anuncios borrados (`ad_status` =
 * `STATUS_NOT_DELETE`), por eso se pide `STATUS_ALL`: el gasto de un anuncio borrado también se pagó.
 * El token es el de la API de marketing (conexión de TikTok o el pegado a mano en `ads_access_token`); el del
 * Administrador de eventos solo sirve para los eventos del píxel.
 */
final class TikTokSpendImporter implements SpendImporter
{
    /** Días por consulta cuando el informe va por día. */
    public const MAX_DAYS = 30;

    /** Tope de páginas por tramo (1.000 filas cada una). */
    public const MAX_PAGES = 200;

    public function supports(AdDestination $destination): bool
    {
        return $destination->platform === Platform::TikTok
            && $destination->credential('advertiser_id') !== null
            && $destination->credential('ads_access_token') !== null;
    }

    public function fetch(AdDestination $destination, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $rows = [];
        $start = $from->startOfDay();
        $end = $to->startOfDay();
        while ($start->lessThanOrEqualTo($end)) {
            $stop = $start->addDays(self::MAX_DAYS - 1);
            $stop = $stop->greaterThan($end) ? $end : $stop;
            array_push($rows, ...$this->range($destination, $start, $stop));
            $start = $stop->addDay();
        }

        return $rows;
    }

    /** @return list<SpendRow> */
    private function range(AdDestination $destination, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $rows = [];
        $page = 1;
        do {
            try {
                $response = Http::timeout(30)
                    ->withHeaders(['Access-Token' => (string) $destination->credential('ads_access_token')])
                    ->get((string) config('igr-measurement.tiktok.report_url'), [
                        'advertiser_id' => $destination->credential('advertiser_id'),
                        'report_type' => 'BASIC',
                        'data_level' => 'AUCTION_AD',
                        'dimensions' => json_encode(['ad_id', 'stat_time_day']),
                        'metrics' => json_encode(['spend', 'impressions', 'clicks', 'campaign_id', 'campaign_name', 'adgroup_id', 'currency']),
                        'filtering' => json_encode([['field_name' => 'ad_status', 'filter_type' => 'IN', 'filter_value' => json_encode(['STATUS_ALL'])]]),
                        'start_date' => $from->toDateString(),
                        'end_date' => $to->toDateString(),
                        'page' => $page,
                        'page_size' => 1000,
                    ]);
            } catch (ConnectionException) {
                throw new RuntimeException(__('No pudimos comunicarnos con TikTok para traer el gasto. Se reintentará.'));
            }
            if (! $response->successful() || (int) $response->json('code', -1) !== 0) {
                $code = (int) $response->json('code', 0);
                $message = mb_substr((string) $response->json('message', 'HTTP '.$response->status()), 0, 200);
                throw new RuntimeException(__('TikTok no entregó el gasto: :msg', ['msg' => $code > 0 ? $message.' ('.$code.')' : $message]));
            }
            foreach ((array) $response->json('data.list', []) as $r) {
                $m = (array) ($r['metrics'] ?? []);
                $d = (array) ($r['dimensions'] ?? []);
                $rows[] = new SpendRow(
                    substr((string) ($d['stat_time_day'] ?? ''), 0, 10),
                    (string) ($m['campaign_id'] ?? ''),
                    isset($m['campaign_name']) ? (string) $m['campaign_name'] : null,
                    isset($m['adgroup_id']) ? (string) $m['adgroup_id'] : null,
                    isset($d['ad_id']) ? (string) $d['ad_id'] : null,
                    number_format((float) ($m['spend'] ?? 0), 2, '.', ''),
                    strtoupper((string) ($m['currency'] ?? 'USD')),
                    (int) ($m['impressions'] ?? 0),
                    (int) ($m['clicks'] ?? 0),
                );
            }
            $totalPages = (int) $response->json('data.page_info.total_page', 1);
            $page++;
        } while ($page <= $totalPages && $page <= self::MAX_PAGES);

        return $rows;
    }
}
