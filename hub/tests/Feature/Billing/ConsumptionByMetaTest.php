<?php

use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\WaMetaCost;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/*
 * «Según Meta» en Consumo (0.80.0): cada noche se trae de Meta lo que cobra por los mensajes de cada número y se muestra
 * junto al estimado, sin reemplazarlo.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-10 15:00', 'UTC'));
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->ws->forceFill(['country' => 'CO', 'timezone' => 'America/Bogota', 'currency' => 'COP'])->save();
    $this->url = "/api/w/{$this->ws->publicId()}/consumption";
    DB::table('fx_rates')->insert(['date' => '2026-10-01', 'base' => 'USD', 'quote' => 'COP', 'rate' => 4000, 'source' => 'open.er-api.com', 'fetched_at' => now()]);
});

function metaCostNumber(Workspace $ws, string $phone, string $waba = '1100'): ChannelAccount
{
    return app(CurrentWorkspace::class)->run($ws, fn () => ChannelAccount::query()->create(['workspace_id' => $ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
        'display_name' => 'Ventas', 'status' => 'active', 'external_id' => 'pn'.substr($phone, -4), 'identity' => $phone, 'config' => ['phone_number_id' => 'pn'.substr($phone, -4), 'waba_id' => $waba, 'access_token' => 'EAAnumero']]));
}

/** Un día como lo da Meta, en la zona de la cuenta de WhatsApp. */
function metaCostDay(string $date, int $volume, ?float $cost, string $tz = 'America/Bogota'): array
{
    $start = CarbonImmutable::parse($date, $tz);

    return ['start' => $start->getTimestamp(), 'end' => $start->addDay()->getTimestamp(), 'volume' => $volume] + ($cost === null ? [] : ['cost' => $cost]);
}

function metaCostFake(array $points, string $currency = 'USD'): void
{
    Http::swap(new Factory(app('events')));
    Http::fake(['*' => Http::response(['currency' => $currency, 'pricing_analytics' => ['data' => [['data_points' => $points]]], 'id' => '1100'])]);
}

it('trae el mes en curso y los anteriores, y los muestra junto al estimado en la moneda del negocio', function () {
    $number = metaCostNumber($this->ws, '+573001112233');
    // Antes de la primera noche no se dice nada de Meta.
    expect($this->actingAs($this->owner)->getJson($this->url)->assertOk()->json('whatsapp.by_meta'))->toBeNull();

    metaCostFake([metaCostDay('2026-10-31', 10, 0.5), metaCostDay('2026-11-01', 100, 1.25), metaCostDay('2026-11-09', 60, 0.75), metaCostDay('2026-11-10', 5, 0)]);
    $this->artisan('igr:whatsapp:costs')->assertSuccessful();
    Http::assertSent(function (Request $r) {
        $fields = $r->data()['fields'];

        // La primera vez, los doce meses que se pueden elegir en la pantalla; solo de este número.
        return str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/1100') && str_starts_with($fields, 'currency,pricing_analytics.start('.CarbonImmutable::parse('2025-12-01', 'America/Bogota')->getTimestamp().')')
            && str_contains($fields, '.granularity(DAILY).phone_numbers(["573001112233"])');
    });
    $data = $this->actingAs($this->owner)->getJson($this->url)->assertOk()->json('whatsapp');
    expect($data['by_meta'])->toMatchArray(['cost' => 8000, 'messages' => 165, 'missing' => null])->and($data['by_meta']['synced_at'])->not->toBe('')
        ->and($data['numbers'][0])->toMatchArray(['id' => $number->publicId(), 'cost' => 0])->and($data['numbers'][0]['meta'])->toMatchArray(['cost' => 8000, 'messages' => 165]);
    expect($this->actingAs($this->owner)->getJson($this->url.'?month=2026-10')->json('whatsapp.by_meta'))->toMatchArray(['cost' => 2000, 'messages' => 10]);

    // La noche siguiente, solo el mes en curso y el anterior; se reemplaza, no se suma.
    metaCostFake([metaCostDay('2026-11-01', 100, 1.25), metaCostDay('2026-11-09', 60, 1)]);
    $this->artisan('igr:whatsapp:costs')->assertSuccessful();
    Http::assertSent(fn (Request $r) => str_contains($r->data()['fields'], '.start('.CarbonImmutable::parse('2026-10-01', 'America/Bogota')->getTimestamp().')'));
    expect($this->actingAs($this->owner)->getJson($this->url)->json('whatsapp.by_meta'))->toMatchArray(['cost' => 9000, 'messages' => 160])
        ->and(WaMetaCost::withoutWorkspaceScope()->count())->toBe(2);

    // Si Meta falla, queda lo último que se trajo.
    Http::swap(new Factory(app('events')));
    Http::fake(['*' => Http::response(['error' => ['code' => 200, 'message' => 'Permissions error']], 403)]);
    $this->artisan('igr:whatsapp:costs')->assertSuccessful();
    expect($this->actingAs($this->owner)->getJson($this->url)->json('whatsapp.by_meta.cost'))->toEqual(9000);
});

it('si Meta no muestra el costo lo dice, y no inventa un cero', function () {
    metaCostNumber($this->ws, '+573001112233');
    metaCostFake([metaCostDay('2026-11-01', 100, null)]);
    $this->artisan('igr:whatsapp:costs')->assertSuccessful();
    $data = $this->actingAs($this->owner)->getJson($this->url)->json('whatsapp');
    expect($data['by_meta'])->toMatchArray(['cost' => null, 'messages' => 100, 'missing' => 'cost'])->and($data['numbers'][0]['meta']['cost'])->toBeNull();

    // Sin mensajes en el mes sí es cero.
    metaCostFake([]);
    $this->artisan('igr:whatsapp:costs')->assertSuccessful();
    expect($this->actingAs($this->owner)->getJson($this->url)->json('whatsapp.by_meta'))->toMatchArray(['cost' => 0, 'missing' => null]);

    // Sin tasa de cambio de la moneda de la cuenta.
    metaCostFake([metaCostDay('2026-11-01', 100, 3.5)], 'XTS');
    $this->artisan('igr:whatsapp:costs')->assertSuccessful();
    expect($this->actingAs($this->owner)->getJson($this->url)->json('whatsapp.by_meta'))->toMatchArray(['cost' => null, 'missing' => 'rate']);
});

it('lo de otro negocio no se ve, y un número que se volvió a conectar no se cuenta dos veces', function () {
    $other = $this->userWith2fa();
    $ws = $this->workspaceFor($other, 'Otro negocio');
    metaCostNumber($ws, '+573009998877', '2200');
    metaCostNumber($this->ws, '+573001112233')->forceFill(['status' => 'disconnected'])->save();
    metaCostNumber($this->ws, '+573001112233');
    metaCostFake([metaCostDay('2026-11-05', 10, 1)]);
    $this->artisan('igr:whatsapp:costs')->assertSuccessful();
    expect($this->actingAs($this->owner)->getJson($this->url)->json('whatsapp.by_meta'))->toMatchArray(['cost' => 4000, 'messages' => 10]);
    $mine = collect($this->actingAs($other)->getJson("/api/w/{$ws->publicId()}/consumption")->json('whatsapp.numbers'));
    expect($mine)->toHaveCount(1)->and($mine[0]['meta']['messages'])->toBe(10);
});
