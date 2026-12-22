<?php

use App\Domain\Commerce\Models\Order;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Referrals\Http\Public\CreatorPortalController;
use App\Domain\Referrals\Models\Affiliate;
use App\Domain\Referrals\Models\AffiliateConversion;
use App\Domain\Referrals\Models\Referral;
use App\Domain\Referrals\Queries\CreatorPortalData;
use App\Domain\Referrals\Support\CreatorToken;
use App\Domain\Referrals\Support\ReferralCodes;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Referrals\ReferralFixtures;

/*
 * Afiliados e influencers (modulos.md M14): atribución por cupón o enlace, comisión,
 * estados, pagos manuales y panel del creador con enlace mágico.
 */

uses(ReferralFixtures::class);

beforeEach(function () {
    $this->referralWorkspace();
    $this->travelTo(CarbonImmutable::parse('2026-11-23 10:00:00', 'America/Bogota'));
});

function referralConversion($test, string $externalOrderId): ?AffiliateConversion
{
    return $test->inWs(fn () => AffiliateConversion::query()->where('order_id', Order::query()->where('external_id', $externalOrderId)->value('id'))->first());
}

it('atribuye el pedido con el cupón del afiliado, calcula su comisión y la aprueba al pasar la devolución', function () {
    $laura = $this->referralAffiliate();
    $order = ['order_id' => '4001', 'number' => '4001', 'customer_ref' => 'wc:401', 'coupons' => ['laura15'], 'billing' => $this->referralBilling('Juan', 'juan@ejemplo.com', '300 555 0808')];
    $this->referralOrder('order.paid', $order);

    $conversion = referralConversion($this, '4001');
    $projected = $this->inWs(fn () => Order::query()->where('external_id', '4001')->firstOrFail());
    // Neto: 282.000 − 12.000 de envío − 0 de impuestos = 270.000; 10 % = 27.000.
    expect($conversion)->not->toBeNull()
        ->and($conversion->via)->toBe('coupon')->and($conversion->status)->toBe('pending')
        ->and($conversion->amount_ws)->toBe('270000.00')->and($conversion->commission_ws)->toBe('27000.00')
        ->and($projected->getAttribute('attributed_affiliate_id'))->toBe($laura->id)
        ->and($projected->getAttribute('attributed_referral_id'))->toBeNull();

    $this->referralOrder('order.completed', $order + ['status' => 'completed', 'modified_at' => now()->toIso8601String()]);
    expect(referralConversion($this, '4001')->qualifies_at?->toDateString())->toBe(now()->addDays(15)->toDateString());
    $this->artisan('igr:referrals:qualify', ['--at' => now()->addDays(16)->toIso8601String()])->assertSuccessful();
    $conversion = referralConversion($this, '4001');
    expect($conversion->status)->toBe('approved')->and($conversion->approved_at)->not->toBeNull();

    // Pagos: el dueño ve lo aprobado, lo exporta y lo marca pagado.
    $this->actingAs($this->owner)->getJson($this->referralApi('/affiliate-conversions/payouts'))->assertOk()
        ->assertJsonPath('data.0.name', 'Laura Influencer')->assertJsonPath('data.0.commission', '27000.00')->assertJsonPath('data.0.orders', 1);
    $csv = $this->actingAs($this->owner)->get($this->referralApi('/affiliate-conversions/payouts.csv'));
    $csv->assertOk();
    expect($csv->streamedContent())->toContain('Laura Influencer')->toContain('27000.00')->toContain($conversion->publicId());
    expect(DB::table('audit_logs')->where('action', 'affiliates.payouts_exported')->exists())->toBeTrue();
    $this->actingAs($this->owner)->postJson($this->referralApi('/affiliate-conversions/mark-paid'), ['ids' => [$conversion->publicId()]])->assertOk()->assertJsonPath('updated', 1);
    expect(referralConversion($this, '4001')->status)->toBe('paid');
    // Un reembolso después de pagada no la toca.
    $this->referralOrder('order.refunded', $order + ['status' => 'refunded', 'modified_at' => now()->addMinute()->toIso8601String(), 'totals' => ['refunded' => '282000.00']]);
    expect(referralConversion($this, '4001')->status)->toBe('paid');
});

it('aprueba la comisión aunque la tienda nunca marque el pedido como completado, una vez pasan los 30 días y la devolución', function () {
    $this->referralAffiliate();
    $this->referralOrder('order.paid', ['order_id' => '4051', 'customer_ref' => 'wc:405', 'paid_at' => now()->toIso8601String(), 'coupons' => ['laura15'], 'billing' => $this->referralBilling('Juan', 'juan@ejemplo.com', '300 555 0808')]);
    $this->artisan('igr:referrals:qualify', ['--at' => now()->addDays(44)->toIso8601String()])->assertSuccessful();
    expect(referralConversion($this, '4051')->status)->toBe('pending');
    $this->artisan('igr:referrals:qualify', ['--at' => now()->addDays(46)->toIso8601String()])->assertSuccessful();
    expect(referralConversion($this, '4051')->status)->toBe('approved');
});

it('las comisiones que ya habían cumplido el plazo al actualizar esperan al negocio, que las aprueba o las anula (0.78.0)', function () {
    $this->referralAffiliate();
    $now = CarbonImmutable::now();
    foreach (['4061' => 60, '4062' => 50, '4063' => 46, '4064' => 47, '4065' => 20] as $id => $days) {
        $this->referralOrder('order.paid', ['order_id' => (string) $id, 'customer_ref' => 'wc:'.$id, 'paid_at' => $now->subDays($days)->toIso8601String(), 'coupons' => ['laura15'], 'billing' => $this->referralBilling('Juan', 'juan'.$id.'@ejemplo.com', '300 555 '.$id)]);
    }
    $this->inWs(fn () => AffiliateConversion::query()->update(['qualifies_at' => null]));
    $this->artisan('igr:referrals:qualify')->assertSuccessful();
    $this->artisan('igr:referrals:qualify', ['--at' => $now->addDay()->toIso8601String()])->assertSuccessful();
    $list = $this->actingAs($this->owner)->getJson($this->referralApi('/affiliate-conversions?held=1'))->assertOk()->assertJsonPath('held', 4)->assertJsonCount(4, 'data')->assertJsonPath('data.0.held', true);
    expect(array_unique(array_column($list->json('data'), 'status')))->toBe(['pending']);
    $this->actingAs($this->owner)->getJson($this->referralApi('/referrals/program'))->assertJsonPath('held.conversions', 4);

    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer);
    $url = fn (string $id, string $decision) => $this->referralApi('/affiliate-conversions/'.referralConversion($this, $id)->publicId().'/'.$decision);
    $this->actingAs($viewer)->postJson($url('4061', 'approve'))->assertForbidden();
    $this->actingAs($viewer)->postJson($this->referralApi('/affiliate-conversions/approve-held'))->assertForbidden();
    $this->actingAs($this->owner)->postJson($url('4061', 'approve'))->assertOk()->assertJsonPath('status', 'approved')->assertJsonPath('held', false);
    $this->actingAs($this->owner)->postJson($url('4061', 'approve'))->assertStatus(409);
    $this->actingAs($this->owner)->postJson($url('4062', 'reject'))->assertOk()->assertJsonPath('status', 'void')->assertJsonPath('void_reason', 'manual_review');
    // Una que sigue en su plazo no se aprueba a mano.
    $this->actingAs($this->owner)->postJson($url('4065', 'approve'))->assertStatus(409);
    // La tienda completa una: vuelve al camino de siempre, con su periodo de devolución.
    $this->referralOrder('order.completed', ['order_id' => '4064', 'customer_ref' => 'wc:4064', 'paid_at' => $now->subDays(47)->toIso8601String(), 'status' => 'completed', 'modified_at' => now()->toIso8601String(), 'coupons' => ['laura15'], 'billing' => $this->referralBilling('Juan', 'juan4064@ejemplo.com', '300 555 4064')]);
    expect(referralConversion($this, '4064')->held_at)->toBeNull()->and(referralConversion($this, '4064')->qualifies_at?->toDateString())->toBe($now->addDays(15)->toDateString());
    $this->actingAs($this->owner)->postJson($this->referralApi('/affiliate-conversions/approve-held'))->assertOk()->assertJsonPath('approved', 1);
    expect(referralConversion($this, '4063')->status)->toBe('approved')->and(referralConversion($this, '4065')->status)->toBe('pending')
        ->and(DB::table('audit_logs')->whereIn('action', ['affiliates.commissions_approved', 'affiliates.commission_rejected'])->count())->toBe(3);

    // La que se cumple después de actualizar se aprueba sola.
    $this->artisan('igr:referrals:qualify', ['--at' => $now->addDays(26)->toIso8601String()])->assertSuccessful();
    expect(referralConversion($this, '4065')->status)->toBe('approved');
});

it('la comisión sigue al pedido: se recalcula al editarlo, se anula al borrarlo y vuelve al restaurarlo', function () {
    $this->referralAffiliate();
    $order = ['order_id' => '4061', 'customer_ref' => 'wc:406', 'coupons' => ['laura15'], 'billing' => $this->referralBilling('Juan', 'juan@ejemplo.com', '300 555 0808')];
    $this->referralOrder('order.paid', $order);
    expect(referralConversion($this, '4061')->commission_ws)->toBe('27000.00');

    $order['totals'] = ['total' => '112000.00'];
    $this->referralOrder('order.updated', $order + ['modified_at' => now()->addMinute()->toIso8601String()], extra: ['reason' => 'edited']);
    expect(referralConversion($this, '4061')->commission_ws)->toBe('10000.00');

    $this->referralOrder('order.status_changed', $order + ['status' => 'trash', 'modified_at' => now()->addMinutes(2)->toIso8601String()], extra: ['from' => 'processing', 'to' => 'trash']);
    expect(referralConversion($this, '4061'))->status->toBe('void')->void_reason->toBe('order_deleted');

    $this->travel(5)->minutes();
    $this->referralOrder('order.status_changed', $order + ['modified_at' => now()->toIso8601String()], extra: ['from' => 'trash', 'to' => 'processing']);
    expect(referralConversion($this, '4061'))->status->toBe('pending')->void_reason->toBeNull()->qualifies_at->not->toBeNull();
});

it('atribuye por el enlace del afiliado, usa comisión fija o sobre el total y la anula si se cancela', function () {
    $this->referralAffiliate(['name' => 'Tienda Aliada', 'kind' => 'partner', 'link_code' => 'ALIADA', 'coupon_codes' => null, 'commission' => ['type' => 'fixed', 'value' => '15000.00']]);
    $order = ['order_id' => '4101', 'customer_ref' => 'wc:411', 'coupons' => [], 'billing' => $this->referralBilling('Kata', 'kata@ejemplo.com', '300 555 0909')];
    $this->referralOrder('order.paid', $order, ['last_touch' => ['referral_code' => 'aliada', 'at' => now()->subHour()->toIso8601String()]]);
    $conversion = referralConversion($this, '4101');
    expect($conversion->via)->toBe('link')->and($conversion->commission_ws)->toBe('15000.00')
        ->and($this->inWs(fn () => Order::query()->where('external_id', '4101')->value('channel_last')))->toBe('affiliates');

    $this->referralOrder('order.cancelled', $order + ['status' => 'cancelled', 'modified_at' => now()->addMinute()->toIso8601String()]);
    $conversion = referralConversion($this, '4101');
    expect($conversion->status)->toBe('void')->and($conversion->void_reason)->toBe('order_cancelled');

    // Porcentaje sobre el total (282.000): 5 % = 14.100.
    $this->referralAffiliate(['name' => 'Mario', 'link_code' => 'MARIO', 'coupon_codes' => ['MARIO5'], 'commission' => ['type' => 'percent', 'value' => '5', 'basis' => 'total']]);
    $this->referralOrder('order.paid', ['order_id' => '4102', 'customer_ref' => 'wc:412', 'coupons' => ['mario5'], 'billing' => $this->referralBilling('Luz', 'luz@ejemplo.com', '300 555 1010')]);
    expect(referralConversion($this, '4102')->commission_ws)->toBe('14100.00');
});

it('el cupón del afiliado gana sobre el enlace de un cliente, y nunca se atribuye a los dos', function () {
    $this->referralProgram();
    $this->referralAffiliate();
    $ana = $this->referralContact('Ana');
    $code = $this->inWs(fn () => app(ReferralCodes::class)->forContact($ana));
    $this->referralOrder('order.paid', ['order_id' => '4201', 'customer_ref' => 'wc:421', 'coupons' => ['laura15'], 'billing' => $this->referralBilling('Nico', 'nico@ejemplo.com', '300 555 1111')],
        ['last_touch' => ['referral_code' => $code]]);
    $order = $this->inWs(fn () => Order::query()->where('external_id', '4201')->firstOrFail());
    expect($order->getAttribute('attributed_affiliate_id'))->not->toBeNull()->and($order->getAttribute('attributed_referral_id'))->toBeNull()
        ->and($this->inWs(fn () => Referral::query()->count()))->toBe(0);
});

it('administra afiliados con permisos: el equipo de marketing crea, quien solo ve no, y los datos de pago son del dueño', function () {
    $marketing = $this->addMember($this->ws, WorkspaceRole::Marketing);
    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer);
    $payload = ['name' => 'Sofía Creadora', 'kind' => 'influencer', 'email' => 'sofia@creadora.co', 'coupon_codes' => ['sofia10'], 'commission' => ['type' => 'percent', 'value' => 12], 'payout_info' => 'Nequi 300 000 0000', 'material' => [['label' => 'Fotos de la campaña', 'url' => 'https://drive.example.com/x']]];

    $this->actingAs($viewer)->postJson($this->referralApi('/affiliates'), $payload)->assertForbidden();
    $created = $this->actingAs($marketing)->postJson($this->referralApi('/affiliates'), $payload)->assertCreated()
        ->assertJsonPath('coupon_codes', ['SOFIA10'])->assertJsonPath('email', 'sofia@creadora.co')->assertJsonPath('payout_info', null)->json();
    expect($created['link_code'])->toMatch('/^SOFIA[A-HJ-NP-Z2-9]{2,4}$/');
    $affiliate = $this->inWs(fn () => Affiliate::findByPublicId($created['id']));
    expect($affiliate->payout_info)->toBeNull()   // marketing no puede escribir datos de pago
        ->and($affiliate->email_bidx)->not->toBeNull()
        ->and(DB::table('affiliates')->where('id', $affiliate->id)->value('email'))->not->toContain('sofia');   // cifrado

    $this->actingAs($this->owner)->patchJson($this->referralApi('/affiliates/'.$created['id']), ['payout_info' => 'Nequi 300 000 0000'])->assertOk()->assertJsonPath('payout_info', 'Nequi 300 000 0000');
    $this->actingAs($viewer)->getJson($this->referralApi('/affiliates'))->assertOk()->assertJsonPath('data.0.email', null)->assertJsonPath('data.0.payout_info', null);
    $this->actingAs($marketing)->getJson($this->referralApi('/affiliate-conversions/payouts'))->assertForbidden();

    // Cupones y códigos únicos.
    $this->actingAs($marketing)->postJson($this->referralApi('/affiliates'), ['name' => 'Otro', 'kind' => 'affiliate', 'coupon_codes' => ['SOFIA10'], 'commission' => ['type' => 'fixed', 'value' => 1000]])->assertUnprocessable()->assertJsonValidationErrors('coupon_codes');
    $this->actingAs($marketing)->postJson($this->referralApi('/affiliates'), ['name' => 'Otro', 'kind' => 'affiliate', 'link_code' => $created['link_code'], 'commission' => ['type' => 'fixed', 'value' => 1000]])->assertUnprocessable()->assertJsonValidationErrors('link_code');
    $this->actingAs($marketing)->postJson($this->referralApi('/affiliates'), ['name' => 'Otro', 'kind' => 'affiliate', 'commission' => ['type' => 'percent', 'value' => 120]])->assertUnprocessable();

    $this->actingAs($marketing)->deleteJson($this->referralApi('/affiliates/'.$created['id']))->assertOk();
    expect($this->inWs(fn () => Affiliate::query()->find($affiliate->id)->status))->toBe('archived');
    $this->actingAs($marketing)->getJson($this->referralApi('/affiliates'))->assertOk()->assertJsonCount(0, 'data');
});

it('envía el enlace mágico del panel del creador: muestra sus ventas, los enlaces viejos dejan de servir y uno vencido se puede renovar', function () {
    $fake = FakeMessageDispatcher::install();
    $laura = $this->referralAffiliate(['email' => 'laura@creadora.co', 'material' => [['label' => 'Guía de la marca', 'url' => 'https://drive.example.com/guia']]]);
    $this->referralOrder('order.paid', ['order_id' => '4301', 'number' => '4301', 'customer_ref' => 'wc:431', 'coupons' => ['laura15'], 'billing' => $this->referralBilling('Olga', 'olga@ejemplo.com', '300 555 1212')],
        ['last_touch' => ['utm' => ['source' => 'instagram', 'medium' => 'social', 'campaign' => 'navidad-laura']]]);

    $first = $this->actingAs($this->owner)->postJson($this->referralApi('/affiliates/'.$laura->publicId().'/portal-link'))->assertOk()->assertJsonPath('sent', true)->json('url');
    expect($fake->dispatched)->toHaveCount(1)
        ->and($fake->dispatched[0]->to)->toBe('laura@creadora.co')
        ->and($fake->dispatched[0]->kind->value)->toBe('transactional')
        ->and($fake->dispatched[0]->context['html'])->toContain($first);
    $token = substr($first, strlen('http://localhost/creadores/'));

    // El panel (la SPA tiene su propia ruta comodín: se prueba el controlador).
    $page = app(CreatorPortalController::class)->show($token, app(CreatorPortalData::class));
    $html = (string) $page->getContent();
    expect($page->getStatusCode())->toBe(200)
        ->and($html)->toContain('Laura Influencer')->toContain('https://tienda.co/?ref=LAURA')->toContain('LAURA15')
        ->and($html)->toContain('#4301')->toContain('Guía de la marca')->toContain('navidad-laura')
        ->and($html)->not->toContain('olga@ejemplo.com')->not->toContain('Olga');

    // Un enlace nuevo invalida el anterior.
    $second = $this->actingAs($this->owner)->postJson($this->referralApi('/affiliates/'.$laura->publicId().'/portal-link'), ['email' => false])->assertOk()->assertJsonPath('sent', false)->json('url');
    expect(app(CreatorPortalController::class)->show($token, app(CreatorPortalData::class))->getStatusCode())->toBe(404)
        ->and($second)->not->toBe($first);

    // Vencido: ofrece mandar uno nuevo, que solo va al correo registrado.
    $nonce = $this->inWs(fn () => Affiliate::query()->find($laura->id)->portal_nonce);
    $expired = CreatorToken::make($this->ws->id, $laura->id, $nonce, now()->subDay()->getTimestamp());
    expect((string) app(CreatorPortalController::class)->show($expired, app(CreatorPortalData::class))->getContent())->toContain('Enviarme un enlace nuevo');
    $this->post('/creadores/'.$expired)->assertOk()->assertSee('Te enviamos un enlace nuevo');
    expect($fake->dispatched)->toHaveCount(2)->and($fake->dispatched[1]->to)->toBe('laura@creadora.co');

    // Tokens alterados o de un afiliado archivado: no.
    expect(app(CreatorPortalController::class)->show($token.'x', app(CreatorPortalData::class))->getStatusCode())->toBe(404)
        ->and(CreatorToken::parse('basura'))->toBeNull();
});

it('ve y restaura un afiliado archivado; un cupón que ya es de otro se queda con ese (0.81.0)', function () {
    $laura = $this->referralAffiliate(['coupon_codes' => ['LAURA15', 'LAURA-NAVIDAD']]);
    $api = $this->referralApi('/affiliates');
    $this->actingAs($this->owner)->postJson("{$api}/{$laura->publicId()}/restore")->assertStatus(409);
    $this->actingAs($this->owner)->deleteJson("{$api}/{$laura->publicId()}")->assertOk();
    $this->actingAs($this->owner)->getJson($api)->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('archived', 1);
    $this->actingAs($this->owner)->getJson($api.'?archived=1')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Laura Influencer')->assertJsonPath('data.0.status', 'archived');
    $this->referralAffiliate(['name' => 'Sofía', 'link_code' => 'SOFIA', 'coupon_codes' => ['laura-navidad']]);

    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer);
    $this->actingAs($viewer)->postJson("{$api}/{$laura->publicId()}/restore")->assertForbidden();
    $this->actingAs($this->owner)->postJson("{$api}/{$laura->publicId()}/restore")->assertOk()
        ->assertJsonPath('status', 'active')->assertJsonPath('coupon_codes', ['LAURA15'])->assertJsonPath('dropped_coupons', ['LAURA-NAVIDAD']);
    expect(DB::table('audit_logs')->where('action', 'affiliates.restored')->exists())->toBeTrue();
    // Vuelve a atribuir ventas.
    $this->referralOrder('order.paid', ['order_id' => '4501', 'customer_ref' => 'wc:451', 'coupons' => ['laura15'], 'billing' => $this->referralBilling('Juan', 'juan@ejemplo.com', '300 555 0808')]);
    expect(referralConversion($this, '4501')?->affiliate_id)->toBe($laura->id);
});

it('la comisión por su propia compra viene encendida y se puede apagar por afiliado (0.81.0)', function () {
    $created = $this->actingAs($this->owner)->postJson($this->referralApi('/affiliates'), ['name' => 'Laura', 'kind' => 'influencer', 'email' => 'Laura@Creadora.co', 'coupon_codes' => ['LAURA15'], 'commission' => ['type' => 'percent', 'value' => 10]])
        ->assertCreated()->assertJsonPath('commission.own_orders', true)->json();
    $own = fn (string $id) => $this->referralOrder('order.paid', ['order_id' => $id, 'customer_ref' => 'wc:460', 'coupons' => ['laura15'], 'billing' => $this->referralBilling('Laura', 'laura@creadora.co', '300 555 4600')]);
    $own('4601');
    expect(referralConversion($this, '4601')?->commission_ws)->toBe('27000.00');

    $url = $this->referralApi('/affiliates/'.$created['id']);
    $this->actingAs($this->owner)->patchJson($url, ['commission' => ['type' => 'percent', 'value' => 10, 'basis' => 'net', 'own_orders' => false]])->assertOk()->assertJsonPath('commission.own_orders', false);
    // Cambiar solo el porcentaje no la vuelve a encender.
    $this->actingAs($this->owner)->patchJson($url, ['commission' => ['type' => 'percent', 'value' => 12]])->assertOk()->assertJsonPath('commission.own_orders', false);
    $own('4602');
    $this->referralOrder('order.paid', ['order_id' => '4603', 'customer_ref' => 'wc:463', 'coupons' => ['laura15'], 'billing' => $this->referralBilling('Juan', 'juan@ejemplo.com', '300 555 0808')]);
    expect(referralConversion($this, '4602'))->toBeNull()
        ->and($this->inWs(fn () => Order::query()->where('external_id', '4602')->value('attributed_affiliate_id')))->toBeNull()
        ->and(referralConversion($this, '4603')?->commission_ws)->toBe('32400.00')
        // Lo que ya había ganado no cambia de dueño.
        ->and(referralConversion($this, '4601')?->status)->toBe('pending');
});

it('el cupón de un creador se crea con el máximo de compras que elige el negocio (0.81.0)', function () {
    $laura = $this->referralAffiliate(['coupon_codes' => []]);
    Http::fake(fn (Request $r) => Http::response(['ok' => true, 'result' => ['coupon_id' => '55', 'code' => $r->data()['args']['code'] ?? '']]));
    $url = $this->referralApi('/affiliates/'.$laura->publicId().'/store-coupon');
    $this->actingAs($this->owner)->postJson($url, ['code' => 'laura20', 'kind' => 'percent', 'amount' => 20, 'usage_limit' => 1001])->assertUnprocessable()->assertJsonValidationErrors('usage_limit');
    $this->actingAs($this->owner)->postJson($url, ['code' => 'laura20', 'kind' => 'percent', 'amount' => 20, 'usage_limit' => 150])->assertOk()->assertJsonPath('coupon_codes', ['LAURA20']);
    Http::assertSent(fn (Request $r) => ($r->data()['command'] ?? null) === 'coupon.create' && $r->data()['args']['code'] === 'LAURA20' && $r->data()['args']['usage_limit'] === 150);
    // Sin decirlo, el de siempre.
    $this->actingAs($this->owner)->postJson($url, ['code' => 'LAURA5', 'kind' => 'percent', 'amount' => 5])->assertOk();
    Http::assertSent(fn (Request $r) => ($r->data()['args']['code'] ?? null) === 'LAURA5' && $r->data()['args']['usage_limit'] === 1000);
});

it('los totales del panel del creador suman todas sus ventas, no solo las recientes (0.81.0)', function () {
    $laura = $this->referralAffiliate();
    $now = now();
    $orders = $conversions = [];
    foreach (range(1, 1005) as $i) {
        $orderId = (string) Str::ulid();
        $orders[] = ['id' => $orderId, 'workspace_id' => $this->ws->id, 'site_id' => $this->site->id, 'external_id' => 'T'.$i, 'number' => 'T'.$i, 'status' => 'completed', 'currency' => 'COP',
            'utm_last' => $i <= 3 ? json_encode(['campaign' => 'navidad']) : ($i === 4 ? json_encode(['campaign' => null]) : null), 'created_at' => $now, 'updated_at' => $now];
        $conversions[] = ['id' => (string) Str::ulid(), 'workspace_id' => $this->ws->id, 'affiliate_id' => $laura->id, 'order_id' => $orderId, 'via' => $i <= 10 ? 'link' : 'coupon', 'amount_ws' => '1000.00', 'commission_ws' => '100.00',
            'status' => match (true) {
                $i === 1005 => 'void', $i <= 5 => 'paid', $i <= 10 => 'approved', default => 'pending'
            }, 'created_at' => $now->copy()->subMinutes($i), 'updated_at' => $now];
    }
    foreach (array_chunk($orders, 300) as $chunk) {
        DB::table('orders')->insert($chunk);
    }
    foreach (array_chunk($conversions, 300) as $chunk) {
        DB::table('affiliate_conversions')->insert($chunk);
    }
    $data = $this->inWs(fn () => app(CreatorPortalData::class)->for($this->ws, $laura));
    $digits = fn (string $v) => (int) preg_replace('/\D/', '', $v);
    expect($data['kpis']['orders'])->toBe(1004)
        ->and($digits($data['kpis']['revenue']))->toBe(1004000)
        ->and($digits($data['kpis']['paid']))->toBe(500)->and($digits($data['kpis']['approved']))->toBe(500)->and($digits($data['kpis']['pending']))->toBe(99400)
        ->and($data['conversions'])->toHaveCount(50)
        ->and(array_map(fn ($c) => [$c['label'], $c['orders']], $data['campaigns']))->toBe([['Con tu cupón', 994], ['Con tu enlace', 7], ['navidad', 3]]);
});
