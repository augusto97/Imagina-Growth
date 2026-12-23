<?php

/** Los cupones que ve una persona en la tienda (0.84.0: «Tus cupones» y el que está en camino) no salen de su negocio. */

use App\Domain\Commerce\Models\CouponIssued;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactIdentity;
use App\Domain\Identity\SiteToken;
use App\Support\Tenancy\CurrentWorkspace;

beforeEach(function () {
    $this->useIngestInfrastructure();
    $this->a = $this->workspaceFor($this->userWith2fa(), 'Negocio A');
    $this->b = $this->workspaceFor($this->userWith2fa(), 'Negocio B');
    // La misma clienta (wc:77) con un cupón en cada tienda.
    foreach (['a', 'b'] as $key) {
        [$site, $secret] = $this->connectedSite($this->{$key}, "tienda-{$key}.co");
        $coupon = app(CurrentWorkspace::class)->run($this->{$key}, function () use ($site, $key) {
            $contact = Contact::query()->create(['workspace_id' => $this->{$key}->id]);
            ContactIdentity::query()->create(['workspace_id' => $this->{$key}->id, 'contact_id' => $contact->id, 'type' => 'customer_ref', 'value' => $site->id.':wc:77']);

            return CouponIssued::query()->create(['workspace_id' => $this->{$key}->id, 'site_id' => $site->id, 'code' => 'CUPON-'.strtoupper($key), 'contact_id' => $contact->id,
                'source_type' => 'widget', 'kind' => 'percent', 'amount' => '10.00', 'status' => 'active', 'expires_at' => now()->addDays(3)]);
        });
        $this->{'site'.$key} = $site;
        $this->{'coupon'.$key} = $coupon->publicId();
        $this->{'token'.$key} = SiteToken::sign($secret, ['ref' => 'wc:77', 'site' => $site->publicId(), 'exp' => time() + 3600]);
    }
});

it('con la clave de una tienda no se pregunta por el cupón de otra', function () {
    app(CurrentWorkspace::class)->run($this->b, fn () => CouponIssued::query()->sole()->forceFill(['status' => 'pending'])->save());
    $this->getJson("/p/{$this->sitea->public_key}/coupons/{$this->couponb}")->assertNotFound()->assertExactJson(['error' => 'unknown_coupon']);
    $this->getJson("/p/{$this->siteb->public_key}/coupons/{$this->couponb}")->assertOk()->assertExactJson(['status' => 'pending']);
});

it('«Tus cupones» trae solo los de esa tienda, y el pase de una no sirve en la otra', function () {
    $this->getJson("/p/{$this->sitea->public_key}/me?token={$this->tokenb}")->assertUnauthorized();
    $mine = $this->getJson("/p/{$this->sitea->public_key}/me?token={$this->tokena}")->assertOk()->json('coupons');
    expect(array_column($mine, 'code'))->toBe(['CUPON-A']);
});
