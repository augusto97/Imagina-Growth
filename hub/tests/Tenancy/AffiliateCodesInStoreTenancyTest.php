<?php

use App\Domain\Commerce\Models\CouponIssued;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Loyalty\Ledger\DatabaseLoyaltyLedger;
use App\Domain\Loyalty\Models\LedgerEntry;
use App\Domain\Loyalty\Models\LoyaltyProgram;
use App\Domain\Loyalty\Support\ProgramRules;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Referrals\Models\Affiliate;
use App\Domain\Referrals\Models\AffiliateConversion;
use App\Domain\Referrals\Support\ReferralSwitch;
use App\Domain\Referrals\Support\UniqueCodes;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/*
 * 0.56.0 (hub/CLAUDE.md §4): el código único de un afiliado sale solo del espacio de trabajo del sitio, sus conteos y
 * su atribución no cruzan a otro, y una compra en el local no se suma ni se anula con el chat o el contacto de otro.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    Http::fake(['*/wp-json/imagina-growth/v1/commands' => Http::response(['ok' => true, 'data' => ['coupon_id' => '991', 'ok' => true]])]);
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Tienda {$k}");
        $ws->forceFill(['country' => 'CO', 'timezone' => 'America/Bogota', 'currency' => 'COP'])->save();
        [$site, $secret] = $this->connectedSite($ws, "tienda-{$k}.co");
        [$affiliate, $chat, $contact] = app(CurrentWorkspace::class)->run($ws, function () use ($ws) {
            // El mismo código de enlace en los dos espacios de trabajo.
            $affiliate = Affiliate::query()->create(['name' => 'Laura Influencer', 'kind' => 'influencer', 'link_code' => 'LAURA', 'status' => 'active',
                'commission' => ['type' => 'percent', 'value' => '10.00', 'basis' => 'net'],
                'unique_codes' => ['enabled' => true, 'kind' => 'percent', 'amount' => '10.00', 'expires_in_days' => 7]]);
            ReferralSwitch::forget($ws->id);
            $d = ProgramRules::defaults();
            LoyaltyProgram::query()->create(['status' => 'active', 'currency_name' => 'Puntos', 'earn_rules' => $d['earn_rules'] + ['in_store' => ['enabled' => true, 'max_amount' => '500000.00']],
                'redeem_rules' => $d['redeem_rules'], 'expiry_policy' => $d['expiry_policy'], 'pending_days' => 15, 'wallet_rules' => $d['wallet_rules']]);
            app(DatabaseLoyaltyLedger::class)->forgetProgram();
            $account = ChannelAccount::query()->create(['workspace_id' => $ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
                'display_name' => 'WA', 'status' => 'active', 'is_default' => true, 'external_id' => '300'.$ws->id]);
            $contact = Contact::query()->create(['workspace_id' => $ws->id, 'first_name' => 'Ana']);
            $chat = Conversation::query()->create(['workspace_id' => $ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $account->id, 'status' => 'open']);

            return [$affiliate, $chat, $contact];
        });
        $this->{$k} = (object) compact('owner', 'ws', 'site', 'secret', 'affiliate', 'chat', 'contact');
    }
});

it('el código único sale del afiliado del espacio de trabajo del sitio y solo se atribuye en ese espacio de trabajo', function () {
    $code = $this->postJson("/p/{$this->a->site->public_key}/affiliate/code", ['ref' => 'LAURA', 'aid' => 'aid-visita-000001'])->assertOk()->json('code');
    $coupon = CouponIssued::withoutGlobalScopes()->where('code', $code)->sole();
    expect($coupon->workspace_id)->toBe($this->a->ws->id)->and($coupon->source_id)->toBe($this->a->affiliate->id)
        ->and($coupon->site_id)->toBe($this->a->site->id);
    // El mismo navegador en el sitio de B recibe un código de B, no el de A.
    $other = $this->postJson("/p/{$this->b->site->public_key}/affiliate/code", ['ref' => 'LAURA', 'aid' => 'aid-visita-000001'])->assertOk()->json('code');
    expect($other)->not->toBe($code)->and(CouponIssued::withoutGlobalScopes()->where('code', $other)->sole()->workspace_id)->toBe($this->b->ws->id);

    // Conteos por espacio de trabajo.
    $this->actingAs($this->b->owner)->getJson("/api/w/{$this->b->ws->publicId()}/affiliates/{$this->b->affiliate->publicId()}")->assertOk()
        ->assertJsonPath('unique_stats', ['issued' => 1, 'used' => 0]);
    expect(UniqueCodes::counts($this->b->ws->id, null))->toBe([$this->b->affiliate->id => ['issued' => 1, 'used' => 0]]);
    $this->actingAs($this->b->owner)->getJson("/api/w/{$this->b->ws->publicId()}/affiliates/{$this->a->affiliate->publicId()}")->assertNotFound();

    // Un pedido de B con el código de A no se atribuye a nadie; en A sí, a su afiliado.
    $order = fn (string $id) => ['order_id' => $id, 'number' => $id, 'customer_ref' => 'wc:'.$id, 'coupons' => [strtolower($code)]];
    $this->postSigned($this->b->site, $this->b->secret, [$this->envelope($this->b->site, 'order.paid', ['order' => $this->orderSnapshot($order('7001'))])])->assertSuccessful();
    $this->runWorker();
    expect(AffiliateConversion::withoutGlobalScopes()->count())->toBe(0)
        ->and(CouponIssued::withoutGlobalScopes()->where('code', $code)->value('status'))->toBe('active');
    $this->postSigned($this->a->site, $this->a->secret, [$this->envelope($this->a->site, 'order.paid', ['order' => $this->orderSnapshot($order('7002'))])])->assertSuccessful();
    $this->runWorker();
    $conversion = AffiliateConversion::withoutGlobalScopes()->sole();
    expect($conversion->workspace_id)->toBe($this->a->ws->id)->and($conversion->affiliate_id)->toBe($this->a->affiliate->id)->and($conversion->via)->toBe('coupon');
});

it('una compra en el local no se suma con el chat de otro espacio de trabajo ni se anula con su contacto', function () {
    $b = "/api/w/{$this->b->ws->publicId()}";
    $body = ['amount' => '85000', 'idempotency_key' => 'clave-compra-0001'];
    $this->actingAs($this->b->owner)->postJson("{$b}/inbox/conversations/{$this->a->chat->publicId()}/in-store-purchases", $body)->assertNotFound();
    $this->actingAs($this->a->owner)->postJson("{$b}/inbox/conversations/{$this->b->chat->publicId()}/in-store-purchases", $body)->assertNotFound();
    expect(LedgerEntry::withoutGlobalScopes()->count())->toBe(0);

    // La misma clave en los dos espacios de trabajo son dos sumas distintas.
    $a = "/api/w/{$this->a->ws->publicId()}";
    $entryA = $this->actingAs($this->a->owner)->postJson("{$a}/inbox/conversations/{$this->a->chat->publicId()}/in-store-purchases", $body)->assertCreated()->json('entry.id');
    $this->actingAs($this->b->owner)->postJson("{$b}/inbox/conversations/{$this->b->chat->publicId()}/in-store-purchases", $body)->assertCreated();
    expect(LedgerEntry::withoutGlobalScopes()->count())->toBe(2);

    // B no anula la suma de A, ni con el contacto de A ni con el suyo.
    $this->actingAs($this->b->owner)->postJson("{$b}/loyalty/contacts/{$this->a->contact->publicId()}/in-store-purchases/{$entryA}/void")->assertNotFound();
    $this->actingAs($this->b->owner)->postJson("{$b}/loyalty/contacts/{$this->b->contact->publicId()}/in-store-purchases/{$entryA}/void")->assertNotFound();
    expect(LedgerEntry::withoutGlobalScopes()->where('reason', 'in_store_void')->count())->toBe(0);

    // El detalle del libro (valor y nota de la auditoría) es de cada espacio de trabajo.
    $ledger = $this->actingAs($this->b->owner)->getJson("{$b}/loyalty/contacts/{$this->b->contact->publicId()}")->assertOk()->json('ledger');
    expect($ledger)->toHaveCount(1)->and($ledger[0]['in_store']['amount'])->toBe('85000.00')
        ->and(DB::table('audit_logs')->where('action', 'loyalty.in_store_credited')->pluck('workspace_id')->sort()->values()->all())
        ->toBe(collect([$this->a->ws->id, $this->b->ws->id])->sort()->values()->all());
});
