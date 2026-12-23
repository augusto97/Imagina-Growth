<?php

use App\Domain\Commerce\Jobs\FinishCoupon;
use App\Domain\Commerce\Models\CouponIssued;
use App\Domain\Commerce\Models\Order;
use App\Domain\Referrals\Models\Affiliate;
use App\Domain\Referrals\Models\AffiliateConversion;
use App\Domain\Referrals\Queries\CreatorPortalData;
use App\Domain\Referrals\Support\UniqueCodes;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Referrals\ReferralFixtures;

/*
 * Código de un solo uso por clic para afiliados (0.56.0, modulos.md M14, api-connector.md §8.3): el ajuste del
 * afiliado, el endpoint público con sus topes, la atribución por ese cupón y los conteos sin mostrar los códigos.
 */

uses(ReferralFixtures::class);

beforeEach(function () {
    $this->referralWorkspace();
    $this->travelTo(CarbonImmutable::parse('2026-11-23 10:00:00', 'America/Bogota'));
    $this->site->forceFill(['domains' => ['tienda.co']])->save();
});

/** @param array<string, mixed> $settings */
function uniqueAffiliate($test, array $settings = [], array $attrs = []): Affiliate
{
    return $test->referralAffiliate($attrs + ['unique_codes' => $settings + ['enabled' => true, 'kind' => 'percent', 'amount' => '10.00', 'expires_in_days' => 7]]);
}

function affiliateCode($test, string $ref, string $aid, string $ip = '181.50.1.20'): TestResponse
{
    return $test->withServerVariables(['REMOTE_ADDR' => $ip])->withHeader('Origin', 'https://tienda.co')
        ->postJson("/p/{$test->site->public_key}/affiliate/code", ['ref' => $ref, 'aid' => $aid]);
}

it('entrega un código de un solo uso por visita y el mismo al mismo navegador mientras sirva', function () {
    $laura = uniqueAffiliate($this);

    $first = affiliateCode($this, 'laura', 'aid-visita-000001')->assertOk();
    expect(array_keys($first->json()))->toBe(['code', 'label', 'name', 'expires_at'])
        ->and($first->json('code'))->toStartWith('LAURA-')
        ->and($first->json('label'))->toBe('10 % de descuento')
        ->and($first->json('name'))->toBe('Laura')
        ->and($first->json('expires_at'))->toBe('2026-11-30')
        ->and($first->headers->get('Cache-Control'))->toContain('no-store')->toContain('private')
        ->and($first->headers->get('Access-Control-Allow-Origin'))->toBe('https://tienda.co');
    // El cupón: de un solo uso, del afiliado, sin persona y con el prefijo de su enlace.
    $spec = $this->coupons->issued[0];
    expect($spec->sourceType)->toBe('affiliate')->and($spec->sourceId)->toBe($laura->id)->and($spec->prefix)->toBe('LAURA')
        ->and($spec->kind)->toBe('percent')->and($spec->amount)->toBe('10.00')->and($spec->expiresInDays)->toBe(7)
        ->and($spec->contactId)->toBeNull()->and($spec->siteId)->toBe($this->site->id);

    // El mismo navegador recibe el mismo código; otro, uno distinto.
    expect(affiliateCode($this, 'LAURA', 'aid-visita-000001')->json('code'))->toBe($first->json('code'));
    $other = affiliateCode($this, 'laura', 'aid-visita-000002')->assertOk()->json('code');
    expect($other)->not->toBe($first->json('code'))->and($this->coupons->issued)->toHaveCount(2);

    // El anonymous_id nunca se guarda en claro.
    $row = $this->inWs(fn () => CouponIssued::query()->where('code', $first->json('code'))->firstOrFail());
    expect($row->visitor_hash)->toBe(UniqueCodes::visitorHash('aid-visita-000001'))
        ->and(DB::table('coupons_issued')->where('visitor_hash', 'aid-visita-000001')->exists())->toBeFalse();

    // Usado o vencido, el mismo navegador recibe uno nuevo.
    $this->inWs(fn () => $row->forceFill(['status' => 'redeemed', 'redeemed_at' => now()])->save());
    $again = affiliateCode($this, 'laura', 'aid-visita-000001')->assertOk()->json('code');
    expect($again)->not->toBe($first->json('code'));
    $this->travel(8)->days();
    expect(affiliateCode($this, 'laura', 'aid-visita-000001')->json('code'))->not->toBe($again);
});

it('dice el descuento en palabras según el tipo de código', function () {
    uniqueAffiliate($this, ['kind' => 'fixed_cart', 'amount' => '15000.00', 'expires_in_days' => 3]);
    uniqueAffiliate($this, ['kind' => 'free_shipping', 'amount' => '0.00'], ['name' => 'Mario Pérez', 'link_code' => 'MARIO', 'coupon_codes' => null]);

    expect(affiliateCode($this, 'laura', 'aid-visita-000010')->json('label'))->toBe('$15.000 de descuento');
    $mario = affiliateCode($this, 'mario', 'aid-visita-000010')->assertOk();
    expect($mario->json('label'))->toBe('Envío gratis')->and($mario->json('name'))->toBe('Mario');
});

it('responde 404 not_available si el código no es de un afiliado activo con códigos únicos, y 422 sin ref o aid', function () {
    uniqueAffiliate($this);
    $this->referralAffiliate(['name' => 'Sin códigos', 'link_code' => 'SINCOD', 'coupon_codes' => null]);
    uniqueAffiliate($this, ['enabled' => false], ['name' => 'Apagado', 'link_code' => 'APAGADO', 'coupon_codes' => null]);
    uniqueAffiliate($this, [], ['name' => 'Pausado', 'link_code' => 'PAUSADO', 'coupon_codes' => null, 'status' => 'paused']);
    uniqueAffiliate($this, [], ['name' => 'Archivado', 'link_code' => 'ARCHIVO', 'coupon_codes' => null, 'status' => 'archived']);

    foreach (['NADIE', 'SINCOD', 'APAGADO', 'PAUSADO', 'ARCHIVO'] as $i => $ref) {
        affiliateCode($this, $ref, 'aid-visita-00002'.$i, '181.50.2.'.$i)->assertNotFound()
            ->assertExactJson(['ok' => false, 'error' => ['code' => 'not_available']])
            ->assertHeader('Cache-Control', 'no-store, private');
    }
    affiliateCode($this, 'laura', 'corto')->assertStatus(422)->assertJsonPath('error.code', 'invalid_request');
    affiliateCode($this, 'la ura', 'aid-visita-000030')->assertStatus(422);
    $this->postJson('/p/pk_'.str_repeat('a', 32).'/affiliate/code', ['ref' => 'laura', 'aid' => 'aid-visita-000031'])->assertNotFound()
        ->assertJsonPath('error.code', 'unknown_site');
    expect($this->coupons->issued)->toBe([]);
});

it('aplica los topes por IP, por afiliado y por sitio a los códigos nuevos, no a repetir el mismo', function () {
    $laura = uniqueAffiliate($this);

    for ($i = 0; $i < UniqueCodes::PER_IP_PER_HOUR; $i++) {
        affiliateCode($this, 'laura', sprintf('aid-tope-ip-%04d', $i))->assertOk();
    }
    affiliateCode($this, 'laura', 'aid-tope-ip-9999')->assertStatus(429)->assertExactJson(['ok' => false, 'error' => ['code' => 'rate_limited']]);
    // Repetir el código de un navegador que ya lo tiene no cuenta ni se frena.
    affiliateCode($this, 'laura', 'aid-tope-ip-0000')->assertOk();
    // Otra IP sí recibe el suyo; a la hora se libera.
    affiliateCode($this, 'laura', 'aid-tope-ip-9999', '181.50.3.1')->assertOk();
    $this->travel(61)->minutes();
    affiliateCode($this, 'laura', 'aid-tope-ip-9998')->assertOk();

    // Por afiliado (por día) y por sitio (por minuto).
    for ($i = 0; $i < UniqueCodes::PER_AFFILIATE_PER_DAY; $i++) {
        RateLimiter::hit('igr-aff-code:affiliate:'.$laura->id, 86400);
    }
    affiliateCode($this, 'laura', 'aid-tope-afiliado-1', '181.50.3.2')->assertStatus(429);
    $mario = uniqueAffiliate($this, [], ['name' => 'Mario', 'link_code' => 'MARIO', 'coupon_codes' => null]);
    affiliateCode($this, 'mario', 'aid-tope-afiliado-1', '181.50.3.2')->assertOk();
    for ($i = 0; $i < UniqueCodes::PER_SITE_PER_MINUTE; $i++) {
        RateLimiter::hit('igr-aff-code:site:'.$this->site->id, 60);
    }
    affiliateCode($this, 'mario', 'aid-tope-sitio-01', '181.50.3.3')->assertStatus(429);
    $this->travel(2)->minutes();
    affiliateCode($this, 'mario', 'aid-tope-sitio-01', '181.50.3.3')->assertOk();
    expect($mario->id)->not->toBe($laura->id);
});

it('si la tienda tarda, la visita no espera más de 3 segundos y en la página siguiente recibe ese mismo código', function () {
    uniqueAffiliate($this);
    Queue::fake([FinishCoupon::class]);
    $this->coupons->slow = true;

    affiliateCode($this, 'laura', 'aid-visita-000050')->assertStatus(502)->assertJsonPath('error.code', 'coupon_failed');
    expect($this->coupons->asked[0]->maxSeconds)->toBe(3);
    $pending = $this->inWs(fn () => CouponIssued::query()->firstOrFail());
    expect($pending->status)->toBe('pending')->and($pending->visitor_hash)->toBe(UniqueCodes::visitorHash('aid-visita-000050'));
    Queue::assertPushed(FinishCoupon::class, fn (FinishCoupon $job) => $job->couponId === $pending->id && $job->hours === 2);

    // Mientras la tienda lo crea, cada página no le pide otro.
    affiliateCode($this, 'laura', 'aid-visita-000050')->assertStatus(502);
    expect($this->coupons->asked)->toHaveCount(1);
    $this->inWs(fn () => $pending->forceFill(['status' => 'active'])->save());
    expect(affiliateCode($this, 'laura', 'aid-visita-000050')->assertOk()->json('code'))->toBe($pending->code)->and($this->coupons->asked)->toHaveCount(1);
});

it('responde 502 coupon_failed si la tienda no crea el cupón', function () {
    uniqueAffiliate($this);
    $this->coupons->fail = true;

    affiliateCode($this, 'laura', 'aid-visita-000040')->assertStatus(502)->assertExactJson(['ok' => false, 'error' => ['code' => 'coupon_failed']]);
    $this->coupons->fail = false;
    affiliateCode($this, 'laura', 'aid-visita-000040')->assertOk();
});

it('atribuye al afiliado el pedido pagado con su código único, con la misma comisión, y lo cuenta como usado', function () {
    $laura = uniqueAffiliate($this);
    $code = affiliateCode($this, 'laura', 'aid-visita-000050')->json('code');
    affiliateCode($this, 'laura', 'aid-visita-000051')->assertOk();

    $this->referralOrder('order.paid', ['order_id' => '5001', 'number' => '5001', 'customer_ref' => 'wc:501', 'coupons' => [strtolower($code)],
        'billing' => $this->referralBilling('Juan', 'juan@ejemplo.com', '300 555 0808')]);

    $conversion = $this->inWs(fn () => AffiliateConversion::query()->where('order_id', Order::query()->where('external_id', '5001')->value('id'))->first());
    // Neto: 282.000 − 12.000 de envío = 270.000; 10 % = 27.000 (igual que con su cupón fijo).
    expect($conversion)->not->toBeNull()
        ->and($conversion->affiliate_id)->toBe($laura->id)
        ->and($conversion->via)->toBe('coupon')
        ->and($conversion->commission_ws)->toBe('27000.00')
        ->and($this->inWs(fn () => CouponIssued::query()->where('code', $code)->value('status')))->toBe('redeemed');

    // Conteos en la ficha, la lista, el reporte y el panel del creador: entregados y usados, nunca los códigos.
    $show = $this->actingAs($this->owner)->getJson($this->referralApi('/affiliates/'.$laura->publicId()))->assertOk();
    expect($show->json('unique_stats'))->toBe(['issued' => 2, 'used' => 1])
        ->and($show->json('unique_codes'))->toBe(['enabled' => true, 'kind' => 'percent', 'amount' => '10.00', 'expires_in_days' => 7])
        ->and($show->json('unique_codes_label'))->toBe('10 % de descuento')
        ->and(json_encode($show->json()))->not->toContain($code);
    $this->actingAs($this->owner)->getJson($this->referralApi('/affiliates'))->assertOk()->assertJsonPath('data.0.unique_stats', ['issued' => 2, 'used' => 1]);
    $report = $this->actingAs($this->owner)->getJson($this->referralApi('/referrals/report?from=2026-11-01&to=2026-11-30'))->assertOk()->json();
    expect($report['kpis']['unique_codes'])->toBe(['issued' => 2, 'used' => 1])
        ->and($report['creators'][0]['unique_codes'])->toBe(['issued' => 2, 'used' => 1]);
    $portal = $this->inWs(fn () => app(CreatorPortalData::class)->for($this->ws, $laura->fresh()));
    expect($portal['uniqueCodes'])->toBe(['label' => '10 % de descuento', 'days' => 7, 'enabled' => true, 'issued' => 2, 'used' => 1])
        ->and(json_encode($portal))->not->toContain($code);
});

it('guarda el ajuste desde la SPA: apagado por defecto, validado y auditado; solo marketing lo cambia', function () {
    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer);
    $created = $this->actingAs($this->owner)->postJson($this->referralApi('/affiliates'), ['name' => 'Sofía Creadora', 'kind' => 'influencer', 'commission' => ['type' => 'percent', 'value' => 10]])
        ->assertCreated();
    expect($created->json('unique_codes.enabled'))->toBeFalse()->and($created->json('unique_stats'))->toBe(['issued' => 0, 'used' => 0]);
    $url = $this->referralApi('/affiliates/'.$created->json('id'));

    $this->actingAs($viewer)->patchJson($url, ['unique_codes' => ['enabled' => true, 'kind' => 'percent', 'amount' => 10, 'expires_in_days' => 7]])->assertForbidden();
    $this->actingAs($this->owner)->patchJson($url, ['unique_codes' => ['enabled' => true, 'kind' => 'percent', 'amount' => 120, 'expires_in_days' => 7]])
        ->assertUnprocessable()->assertJsonValidationErrors('unique_codes.amount');
    $this->actingAs($this->owner)->patchJson($url, ['unique_codes' => ['enabled' => true, 'kind' => 'fixed_cart', 'amount' => 0, 'expires_in_days' => 7]])
        ->assertUnprocessable()->assertJsonValidationErrors('unique_codes.amount');
    $this->actingAs($this->owner)->patchJson($url, ['unique_codes' => ['enabled' => true, 'kind' => 'percent', 'amount' => 10, 'expires_in_days' => UniqueCodes::MAX_DAYS + 1]])
        ->assertUnprocessable()->assertJsonValidationErrors('unique_codes.expires_in_days');
    $this->actingAs($this->owner)->patchJson($url, ['unique_codes' => ['enabled' => true, 'kind' => 'gift', 'amount' => 10, 'expires_in_days' => 7]])
        ->assertUnprocessable()->assertJsonValidationErrors('unique_codes.kind');

    $this->actingAs($this->owner)->patchJson($url, ['unique_codes' => ['enabled' => true, 'kind' => 'free_shipping', 'expires_in_days' => 5]])->assertOk()
        ->assertJsonPath('unique_codes', ['enabled' => true, 'kind' => 'free_shipping', 'amount' => '0.00', 'expires_in_days' => 5])
        ->assertJsonPath('unique_codes_label', 'Envío gratis');
    $audit = DB::table('audit_logs')->where('action', 'affiliates.updated')->latest('id')->value('changes');
    expect(json_decode((string) $audit, true)['unique_codes']['kind'])->toBe('free_shipping');

    // Editar otra cosa no lo toca.
    $this->actingAs($this->owner)->patchJson($url, ['name' => 'Sofía'])->assertOk()->assertJsonPath('unique_codes.enabled', true);
});

it('la configuración del sitio dice si algún afiliado activo da códigos únicos', function () {
    $config = fn () => $this->signedJson('GET', '/v1/s/config', $this->site, $this->secret)->assertOk()->json('onsite.affiliate_codes');
    expect($config())->toBeFalse();
    $laura = uniqueAffiliate($this, ['enabled' => false]);
    expect($config())->toBeFalse();
    $this->inWs(fn () => $laura->forceFill(['unique_codes' => ['enabled' => true, 'kind' => 'percent', 'amount' => '10.00', 'expires_in_days' => 7]])->save());
    expect($config())->toBeTrue();
    $this->inWs(fn () => $laura->forceFill(['status' => 'paused'])->save());
    expect($config())->toBeFalse();
});
