<?php

use App\Domain\Campaigns\Http\CalendarController;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Campaigns\Queries\CampaignListDetails;
use App\Domain\Templates\Support\LiquidText;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Agency\AgencyWorld;
use Tests\Feature\Campaigns\CampaignFixtures;

uses(CampaignFixtures::class);

/*
 * La lista de campañas de la 0.61.0 (modulos.md M10): a quién va cada una, el inicio del mensaje para la miniatura, cómo
 * le fue al envío (enviados, entregados, leídos, clics) y los enviados del mes frente al mismo tramo del mes anterior.
 * El calendario comercial trae los festivos del país (ese día no sale marketing).
 */

function listMessage($test, Campaign $campaign, string $at, array $cols = []): void
{
    $contact = $test->contact('Persona');
    DB::table('messages')->insert($cols + [
        'id' => strtoupper((string) Str::ulid()), 'workspace_id' => $test->ws->id, 'contact_id' => $contact->id, 'channel' => 'whatsapp',
        'provider' => 'meta_cloud', 'direction' => 'out', 'kind' => 'marketing', 'source_type' => 'campaign', 'status' => 'delivered',
        'campaign_id' => $campaign->id, 'sent_at' => $at, 'delivered_at' => $at, 'created_at' => $at, 'updated_at' => $at,
    ]);
}

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-15 15:00:00', 'UTC'));
    $this->campaignWorkspace();
});

afterEach(fn () => CarbonImmutable::setTestNow());

it('la lista dice a quién va cada campaña, el inicio del mensaje y cómo le fue al envío', function () {
    $vip = $this->segmentOf('Clientes VIP', []);
    $news = $this->segmentOf('Suscritos', []);
    $third = $this->segmentOf('Compraron en noviembre', []);
    $tpl = $this->template('whatsapp', 'Oferta de diciembre');
    $body = 'Hola {{ contacto.nombre }}, tenemos '.str_repeat('pinturas ', 30).'{{ cupon.codigo }} hasta el domingo';
    DB::table('templates')->where('id', substr($tpl, 4))->update(['body_text' => $body]);
    $sent = $this->inWs(fn () => Campaign::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Navidad', 'channel' => 'whatsapp', 'status' => 'sent',
        'template_id' => substr($tpl, 4), 'started_at' => '2026-12-02 10:00:00', 'finished_at' => '2026-12-02 11:00:00',
        'audience' => ['segments_include' => [$vip->publicId(), $news->publicId(), $third->publicId()], 'segments_exclude' => [$news->publicId()]]]));
    $this->inWs(fn () => Campaign::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Borrador', 'channel' => 'email', 'status' => 'draft',
        'audience' => ['all_contacts' => true]]));
    listMessage($this, $sent, '2026-12-02 10:00:00', ['read_at' => '2026-12-02 10:05:00', 'clicked_at' => '2026-12-02 10:06:00']);
    listMessage($this, $sent, '2026-12-02 10:00:00', ['read_at' => '2026-12-02 10:07:00']);
    listMessage($this, $sent, '2026-12-02 10:00:00', ['status' => 'failed', 'sent_at' => null, 'delivered_at' => null]);
    DB::table('message_archive_daily')->insert(['workspace_id' => $this->ws->id, 'date' => '2026-12-02', 'channel' => 'whatsapp', 'direction' => 'out',
        'kind' => 'marketing', 'source_type' => 'campaign', 'campaign_id' => $sent->id, 'total' => 4, 'sent' => 4, 'delivered' => 3, 'read_count' => 2, 'clicked' => 1]);

    $rows = collect($this->actingAs($this->owner)->getJson($this->api())->assertOk()->json('data'))->keyBy('name');

    expect($rows['Navidad']['audience'])->toBe(['all' => false, 'segments' => ['Clientes VIP', 'Suscritos'], 'more' => 1, 'excluded' => 1])
        ->and($rows['Navidad']['delivery'])->toMatchArray(['sent' => 6, 'delivered' => 5, 'read' => 4, 'clicked' => 2])
        ->and($rows['Navidad']['message']['channel'])->toBe('whatsapp')
        ->and($rows['Navidad']['message']['name'])->toBe('Oferta de diciembre')
        // Cortado sin dejar la variable a la mitad.
        ->and($rows['Navidad']['message']['preview'])->toStartWith('Hola {{ contacto.nombre }}, tenemos pinturas')
        ->and($rows['Navidad']['message']['preview'])->toEndWith('…')
        ->and($rows['Navidad']['message']['preview'])->not->toContain('{{ cupon')
        ->and($rows['Borrador']['audience'])->toMatchArray(['all' => true, 'segments' => []])
        ->and($rows['Borrador']['message'])->toBeNull()
        ->and($rows['Borrador']['delivery'])->toBeNull();
});

it('trae los enviados del mes y el mismo tramo del mes anterior, y el dinero de ese tramo', function () {
    $dic = $this->inWs(fn () => Campaign::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Diciembre', 'channel' => 'whatsapp', 'status' => 'sent',
        'started_at' => '2026-12-02 10:00:00', 'audience' => ['all_contacts' => true]]));
    $nov = $this->inWs(fn () => Campaign::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Noviembre', 'channel' => 'whatsapp', 'status' => 'sent',
        'started_at' => '2026-11-05 10:00:00', 'audience' => ['all_contacts' => true]]));
    listMessage($this, $dic, '2026-12-02 15:00:00');
    listMessage($this, $dic, '2026-12-03 15:00:00');
    listMessage($this, $nov, '2026-11-05 15:00:00');
    // El 20 de noviembre queda fuera del tramo (hasta el 15 a las 10:00 de Bogotá).
    listMessage($this, $nov, '2026-11-20 15:00:00');

    $meta = $this->actingAs($this->owner)->getJson($this->api())->assertOk()->json('meta');

    expect($meta['sent'])->toBe(['month' => 2, 'previous' => 1])
        ->and($meta['previous'])->toMatchArray(['from' => '2026-11-01', 'revenue' => '0.00', 'orders' => 0, 'replied' => 0]);
});

it('R18: una tienda que empezó a vender el 20 de noviembre no compara contra un tramo en el que no existía', function () {
    AgencyWorld::order($this->ws, 90000, ['paid_at' => '2026-11-20 15:00:00']);
    $this->inWs(fn () => Campaign::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Diciembre', 'channel' => 'whatsapp', 'status' => 'sent',
        'started_at' => '2026-12-02 10:00:00', 'audience' => ['all_contacts' => true]]));

    expect($this->actingAs($this->owner)->getJson($this->api())->assertOk()->json('meta'))->toMatchArray(['previous' => null]);
});

it('el corte del inicio del mensaje no deja una variable a la mitad', function () {
    expect(CampaignListDetails::clip('Hola', 10))->toBe('Hola')
        ->and(CampaignListDetails::clip('Hola {{ contacto.nombre }} y más texto', 12))->toBe('Hola…')
        ->and(CampaignListDetails::clip('Hola {{ contacto.nombre }} y más texto', 30))->toBe('Hola {{ contacto.nombre }} y m…')
        ->and(CampaignListDetails::clip('{% if x %}Hola{% endif %}', 5))->toBe('…');
});

it('el calendario comercial trae los festivos del país desde este mes', function () {
    $res = $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/calendar")->assertOk();
    $holidays = collect($res->json('holidays'))->pluck('name', 'date');

    expect($holidays->has('2026-12-25'))->toBeTrue()
        ->and($holidays->has('2027-01-01'))->toBeTrue()
        ->and($holidays->keys()->first() >= '2026-12-01')->toBeTrue()
        ->and(collect(CalendarController::holidays('MX', CarbonImmutable::parse('2026-09-10')))->pluck('date'))->toContain('2026-09-16');
});

it('el corte de las miniaturas de plantillas es el mismo', function () {
    expect(LiquidText::clip('Hola {{ contacto.nombre }} y más texto', 12))->toBe('Hola…')
        ->and(LiquidText::clip(str_repeat('a', 10), 10))->toBe(str_repeat('a', 10));
});
