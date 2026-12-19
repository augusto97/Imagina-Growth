<?php

use App\Domain\Measurement\AdSpend\TikTokSpendImporter;
use App\Domain\Measurement\Enums\Platform;
use App\Domain\Measurement\Models\AdSpendDaily;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\MeasurementFixtures;

uses(MeasurementFixtures::class);

beforeEach(function () {
    $this->ws = $this->workspaceFor($this->userWith2fa());
});

function measurementSpendRows($test): array
{
    return app(CurrentWorkspace::class)->run($test->ws, fn () => AdSpendDaily::query()->orderBy('platform')->orderBy('date')->get(['platform', 'date', 'campaign_id', 'spend', 'currency', 'clicks'])->map(fn ($r) => [$r->platform, $r->getRawOriginal('date'), $r->campaign_id, $r->spend, $r->currency, (int) $r->clicks])->all());
}

it('importa el gasto de Meta con paginación y es idempotente', function () {
    $this->destination($this->ws, Platform::Meta);
    Http::fake([
        'graph.facebook.com/v27.0/act_998877/insights?after=X' => Http::response([
            'data' => [['date_start' => '2026-11-17', 'campaign_id' => 'c1', 'campaign_name' => 'Noviembre', 'adset_id' => 'as1', 'ad_id' => 'ad1', 'spend' => '80000', 'impressions' => '700', 'clicks' => '21', 'account_currency' => 'COP']],
        ]),
        'graph.facebook.com/v27.0/act_998877/insights*' => Http::response([
            'data' => [['date_start' => '2026-11-16', 'campaign_id' => 'c1', 'campaign_name' => 'Noviembre', 'adset_id' => 'as1', 'ad_id' => 'ad1', 'spend' => '120000.50', 'impressions' => '1000', 'clicks' => '40', 'account_currency' => 'COP']],
            'paging' => ['next' => 'https://graph.facebook.com/v27.0/act_998877/insights?after=X'],
        ]),
    ]);
    $this->artisan('igr:ad-spend:import', ['--days' => 2])->assertSuccessful();
    $this->artisan('igr:ad-spend:import', ['--days' => 2])->assertSuccessful();

    expect(measurementSpendRows($this))->toBe([
        ['meta', '2026-11-16', 'c1', '120000.50', 'COP', 40],
        ['meta', '2026-11-17', 'c1', '80000.00', 'COP', 21],
    ]);
});

it('Meta (0.69.9): el token va en el encabezado, nunca en la URL de la página siguiente ni en el error', function () {
    $meta = $this->destination($this->ws, Platform::Meta);
    // Un stub que lanza no queda en Http::recorded(): las URL se guardan aquí.
    $urls = new ArrayObject;
    Http::fake(function (Request $r) use ($urls) {
        $urls->append(['url' => $r->url(), 'auth' => $r->header('Authorization')]);
        if (str_contains($r->url(), 'after=Y')) {
            throw new ConnectionException('cURL error 28: Operation timed out for '.$r->url().'&access_token=EAAB-secreto-meta');
        }

        return Http::response([
            'data' => [['date_start' => '2026-11-16', 'campaign_id' => 'c1', 'campaign_name' => 'Noviembre', 'adset_id' => 'as1', 'ad_id' => 'ad1', 'spend' => '1000', 'impressions' => '10', 'clicks' => '1', 'account_currency' => 'COP']],
            // Meta devuelve la página siguiente con el token en la URL.
            'paging' => ['next' => 'https://graph.facebook.com/v27.0/act_998877/insights?access_token=EAAB-secreto-meta&appsecret_proof=abc&level=ad&limit=500&after=Y'],
        ]);
    });

    $this->artisan('igr:ad-spend:import', ['--days' => 1])->assertFailed();

    expect($urls)->toHaveCount(2)
        ->and(collect($urls)->pluck('url')->filter(fn ($u) => str_contains($u, 'access_token') || str_contains($u, 'appsecret_proof'))->all())->toBe([])
        ->and(collect($urls)->pluck('auth')->unique()->values()->all())->toBe([['Bearer EAAB-secreto-meta']])
        ->and($urls[1]['url'])->toContain('/act_998877/insights?')->toContain('after=Y')->toContain('level=ad');
    $error = app(CurrentWorkspace::class)->run($this->ws, fn () => $meta->fresh())->last_error;
    expect($error)->toContain('No se pudo conectar con Meta')->not->toContain('EAAB-secreto-meta');
});

it('importa el gasto de Google Ads (searchStream) y de TikTok', function () {
    $this->destination($this->ws, Platform::Google);
    $this->destination($this->ws, Platform::TikTok);
    Http::fake([
        'oauth2.googleapis.com/*' => Http::response(['access_token' => 'ya29.x', 'expires_in' => 3600]),
        // Performance Max (0.69.8) no tiene grupos de anuncios: se pide aparte, por campaña.
        'googleads.googleapis.com/*' => fn ($r) => str_contains((string) $r['query'], 'FROM campaign')
            ? Http::response([['results' => [
                ['campaign' => ['id' => '33', 'name' => 'Performance Max'], 'segments' => ['date' => '2026-11-17'], 'metrics' => ['costMicros' => '12000000', 'impressions' => '400', 'clicks' => '5'], 'customer' => ['currencyCode' => 'COP']],
            ]]])
            : Http::response([['results' => [
                ['campaign' => ['id' => '11', 'name' => 'Búsqueda'], 'adGroup' => ['id' => '22'], 'segments' => ['date' => '2026-11-17'], 'metrics' => ['costMicros' => '35500000', 'impressions' => '900', 'clicks' => '30'], 'customer' => ['currencyCode' => 'COP']],
            ]]]),
        'business-api.tiktok.com/*' => Http::response(['code' => 0, 'data' => ['list' => [
            ['dimensions' => ['ad_id' => 'a9', 'stat_time_day' => '2026-11-17 00:00:00'], 'metrics' => ['spend' => '15.30', 'impressions' => '500', 'clicks' => '9', 'campaign_id' => 't1', 'campaign_name' => 'TikTok nov', 'adgroup_id' => 'g1', 'currency' => 'USD']],
        ], 'page_info' => ['total_page' => 1]]]),
    ]);
    $this->artisan('igr:ad-spend:import', ['--days' => 1])->assertSuccessful();

    Http::assertSent(fn ($r) => str_contains($r->url(), 'googleads.googleapis.com') && $r->hasHeader('developer-token', 'devtoken') && str_contains($r['query'], 'metrics.cost_micros'));
    Http::assertSent(fn ($r) => str_contains($r->url(), 'googleads.googleapis.com') && str_contains($r['query'], "campaign.advertising_channel_type = 'PERFORMANCE_MAX'"));
    expect(measurementSpendRows($this))->toEqualCanonicalizing([
        ['google', '2026-11-17', '11', '35.50', 'COP', 30],
        ['google', '2026-11-17', '33', '12.00', 'COP', 5],
        ['tiktok', '2026-11-17', 't1', '15.30', 'USD', 9],
    ]);
});

it('deja el error en el destino si la plataforma falla', function () {
    $meta = $this->destination($this->ws, Platform::Meta);
    Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => 'Unsupported get request']], 400)]);
    $this->artisan('igr:ad-spend:import')->assertFailed();
    expect(app(CurrentWorkspace::class)->run($this->ws, fn () => $meta->fresh())->last_error)->toContain('Meta no entregó el gasto');
});

it('TikTok (0.69.7): pide el gasto de a 30 días, con los anuncios borrados y con el token de la API de marketing', function () {
    $destination = $this->destination($this->ws, Platform::TikTok);
    Http::fake(['business-api.tiktok.com/*' => Http::response(['code' => 0, 'data' => ['list' => [], 'page_info' => ['total_page' => 1]]])]);
    $rows = app(CurrentWorkspace::class)->run($this->ws, fn () => app(TikTokSpendImporter::class)->fetch($destination, CarbonImmutable::parse('2026-10-01'), CarbonImmutable::parse('2026-11-14')));

    expect($rows)->toBe([]);
    $requests = Http::recorded()->map(fn ($pair) => $pair[0])->values();
    expect($requests)->toHaveCount(2)
        ->and([$requests[0]->data()['start_date'], $requests[0]->data()['end_date']])->toBe(['2026-10-01', '2026-10-30'])
        ->and([$requests[1]->data()['start_date'], $requests[1]->data()['end_date']])->toBe(['2026-10-31', '2026-11-14'])
        ->and(json_decode((string) $requests[0]->data()['filtering'], true))->toBe([['field_name' => 'ad_status', 'filter_type' => 'IN', 'filter_value' => '["STATUS_ALL"]']])
        ->and($requests[0]->header('Access-Token'))->toBe(['tt-marketing']);

    // Solo con el token del Administrador de eventos no se intenta: ese token no sirve para informes.
    $pixelOnly = $this->destination($this->ws, Platform::TikTok, ['config' => ['pixel_code' => 'C9ABCDEF12345', 'access_token' => 'tt-secreto', 'advertiser_id' => '7001']]);
    expect(app(TikTokSpendImporter::class)->supports($pixelOnly))->toBeFalse();
});
