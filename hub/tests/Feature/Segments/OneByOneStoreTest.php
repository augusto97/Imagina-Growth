<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Segments\OneByOne\OneByOneSource;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Flows\Support\FlowFixtures;

/*
 * «Hoy» para tiendas (0.27.0, K4): las listas `next_purchase` (la próxima compra que se esperaba ya pasó) y `vip_risk`
 * (de los que más compran y se están yendo), con la misma lista y el mismo envío de «Escribirles uno por uno».
 */
uses(FlowFixtures::class);

beforeEach(function () {
    $this->flowWorld();
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00', 'America/Bogota'));
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->api = "/api/w/{$this->ws->publicId()}/one-by-one";
});

/** @param array<string, mixed> $values */
function storeFacts(Contact $contact, array $values): void
{
    DB::table('contacts')->where('id', $contact->id)->update($values);
}

/** @return list<string> */
function storeList($test, string $source): array
{
    return collect($test->actingAs($test->owner)->getJson($test->api.'?source='.$source)->assertOk()->json('items'))->pluck('contact.id')->all();
}

it('lista a quien le tocaba volver a comprar y no ha vuelto, lo más reciente primero', function () {
    $now = CarbonImmutable::now();
    // Ana: se esperaba hace 5 días y su última compra fue hace 50.
    storeFacts($this->contact, ['orders_count' => 3, 'last_order_at' => $now->subDays(50), 'expected_next_order_at' => $now->subDays(5)]);
    $recent = $this->flowContact('reciente@tienda.co', '+573005550011');
    storeFacts($recent, ['orders_count' => 2, 'last_order_at' => $now->subDays(40), 'expected_next_order_at' => $now->subDay()]);
    // Ya volvió a comprar después de la fecha esperada: no sale.
    $back = $this->flowContact('volvio@tienda.co', '+573005550012');
    storeFacts($back, ['orders_count' => 4, 'last_order_at' => $now->subDays(2), 'expected_next_order_at' => $now->subDays(6)]);
    // Vencida hace más de 60 días, todavía no le toca o nunca compró: no salen.
    $old = $this->flowContact('viejo@tienda.co', '+573005550013');
    storeFacts($old, ['orders_count' => 1, 'last_order_at' => $now->subDays(200), 'expected_next_order_at' => $now->subDays(90)]);
    $future = $this->flowContact('futuro@tienda.co', '+573005550014');
    storeFacts($future, ['orders_count' => 2, 'last_order_at' => $now->subDays(10), 'expected_next_order_at' => $now->addDays(10)]);
    $never = $this->flowContact('nunca@tienda.co', '+573005550015');
    storeFacts($never, ['orders_count' => 0, 'expected_next_order_at' => $now->subDays(3)]);
    // Familia no recibe marketing: tampoco sale.
    $family = $this->flowContact('familia@tienda.co', '+573005550016');
    storeFacts($family, ['orders_count' => 2, 'last_order_at' => $now->subDays(40), 'expected_next_order_at' => $now->subDays(2), 'relationship' => 'personal']);

    $res = $this->actingAs($this->owner)->getJson($this->api.'?source='.OneByOneSource::NEXT_PURCHASE)->assertOk();
    expect($res->json('items.*.contact.id'))->toBe([$recent->publicId(), $this->contact->publicId()])
        ->and($res->json('source'))->toBe(['key' => 'next_purchase', 'label' => 'Próxima compra vencida'])
        ->and($res->json('items.1.facts.orders_count'))->toBe(3)
        ->and($res->json('items.1.facts.expected_next_order_at'))->not->toBeNull();
});

it('lista a los clientes VIP en riesgo, los que más compraron primero', function () {
    storeFacts($this->contact, ['orders_count' => 9, 'revenue_total_ws' => 900000, 'rfm_segment' => 'cant_lose', 'rfm_m' => 5]);
    $atRisk = $this->flowContact('riesgo@tienda.co', '+573005550021');
    storeFacts($atRisk, ['orders_count' => 5, 'revenue_total_ws' => 400000, 'rfm_segment' => 'at_risk', 'rfm_m' => 4]);
    $churn = $this->flowContact('seva@tienda.co', '+573005550022');
    storeFacts($churn, ['orders_count' => 7, 'revenue_total_ws' => 1200000, 'rfm_segment' => 'loyal', 'rfm_m' => 5, 'churn_band' => 'high']);
    // Riesgo alto pero gasta poco, o campeón: no salen.
    $small = $this->flowContact('poco@tienda.co', '+573005550023');
    storeFacts($small, ['orders_count' => 1, 'revenue_total_ws' => 30000, 'rfm_segment' => 'hibernating', 'rfm_m' => 1, 'churn_band' => 'high']);
    $champion = $this->flowContact('campeon@tienda.co', '+573005550024');
    storeFacts($champion, ['orders_count' => 12, 'revenue_total_ws' => 2000000, 'rfm_segment' => 'champions', 'rfm_m' => 5, 'churn_band' => 'low']);

    expect(storeList($this, OneByOneSource::VIP_RISK))->toBe([$churn->publicId(), $this->contact->publicId(), $atRisk->publicId()]);
});

it('sugiere y envía desde una lista de la tienda como desde un grupo, y solo a quien está en ella', function () {
    $fake = FakeMessageDispatcher::install();
    storeFacts($this->contact, ['orders_count' => 9, 'revenue_total_ws' => 900000, 'rfm_segment' => 'cant_lose', 'rfm_m' => 5]);
    $outside = $this->flowContact('fuera@tienda.co', '+573005550031');

    $this->actingAs($this->owner)->postJson($this->api.'/suggest', ['source' => 'vip_risk', 'contact' => $this->contact->publicId()])
        ->assertOk()->assertJsonPath('reach.mode', 'template');
    // Quien no está en la lista no se puede escribir con su clave.
    $this->actingAs($this->owner)->postJson($this->api.'/send', ['source' => 'vip_risk', 'contact' => $outside->publicId(), 'text' => 'Hola', 'client_id' => (string) Str::uuid()])
        ->assertNotFound();
    $this->actingAs($this->owner)->getJson($this->api.'?source=otra_lista')->assertNotFound();

    $this->actingAs($this->owner)->postJson($this->api.'/send', ['source' => 'vip_risk', 'contact' => $this->contact->publicId(),
        'text' => 'Hola Ana, te extrañamos. ¿Te muestro lo nuevo?', 'client_id' => (string) Str::uuid()])->assertCreated();
    expect($fake->dispatched)->toHaveCount(1)->and(end($fake->dispatched)->kind->value)->toBe('marketing');
    $audit = DB::table('audit_logs')->where('workspace_id', $this->ws->id)->where('action', 'segment.one_by_one_sent')->first();
    expect(json_decode((string) $audit->changes, true)['source'] ?? null)->toBe('vip_risk');
    expect(collect(storeList($this, OneByOneSource::VIP_RISK)))->toContain($this->contact->publicId());
    $listed = $this->actingAs($this->owner)->getJson($this->api.'?source=vip_risk')->json('items.0.sent.channel');
    expect($listed)->toBe('whatsapp');

    // El rol agente no ve toda la base: no abre las listas de la tienda.
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->actingAs($agent)->getJson($this->api.'?source=vip_risk')->assertForbidden();
});
