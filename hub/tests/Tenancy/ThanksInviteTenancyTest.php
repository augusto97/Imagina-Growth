<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Identity\SiteToken;
use App\Domain\Referrals\Models\ReferralProgram;
use App\Domain\Referrals\Support\ProgramSettings;
use App\Support\Tenancy\CurrentWorkspace;

/*
 * Invitar a referir en la página de gracias (0.34.0, W7; hub/CLAUDE.md §4): el pedido 1234 de un sitio solo da el
 * enlace de su comprador, aunque otro espacio de trabajo tenga un pedido con el mismo número, y el programa de uno no
 * enciende ni apaga la invitación del otro.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Tienda {$k}");
        [$site, $secret] = $this->connectedSite($ws, "tienda-{$k}.co");
        $this->{$k} = (object) compact('owner', 'ws', 'site', 'secret');
        $snapshot = $this->orderSnapshot(['order_id' => '1234', 'number' => '1234']);
        $snapshot['billing']['email'] = "cliente-{$k}@ejemplo.com";
        $this->postSigned($site, $secret, [$this->envelope($site, 'order.paid', ['order' => $snapshot])])->assertSuccessful();
        app(CurrentWorkspace::class)->run($ws, fn () => ReferralProgram::query()->create([
            'workspace_id' => $ws->id, 'status' => 'active',
            'friend_reward' => ['kind' => 'percent', 'amount' => $k === 'a' ? '10.00' : '15.00', 'expires_days' => 30],
            'referrer_reward' => ['type' => 'points', 'points' => 500],
            'rules' => ProgramSettings::defaultRules(), 'share_text' => null,
        ]));
    }
    $this->runWorker();
});

it('el pedido 1234 de A da el enlace del comprador de A y el de B el de B', function () {
    $link = function (object $x) {
        $token = SiteToken::sign($x->secret, ['site' => $x->site->publicId(), 'order' => '1234', 'exp' => time() + 3600]);

        return $this->call('GET', '/p/'.$x->site->public_key.'/referral/order', ['t' => $token])->assertOk()->json();
    };
    $a = $link($this->a);
    $b = $link($this->b);
    expect($a['code'])->not->toBe($b['code'])
        ->and($a['friend_reward'])->toBe('10% en su primera compra')
        ->and($b['friend_reward'])->toBe('15% en su primera compra')
        ->and($a['link'])->toContain('tienda-a.co')
        ->and(app(CurrentWorkspace::class)->run($this->a->ws, fn () => Contact::query()->where('referral_code', $a['code'])->exists()))->toBeTrue()
        ->and(app(CurrentWorkspace::class)->run($this->b->ws, fn () => Contact::query()->where('referral_code', $a['code'])->exists()))->toBeFalse();

    // El token de A no sirve con la clave de B.
    $tokenA = SiteToken::sign($this->a->secret, ['site' => $this->a->site->publicId(), 'order' => '1234', 'exp' => time() + 3600]);
    $this->call('GET', '/p/'.$this->b->site->public_key.'/referral/order', ['t' => $tokenA])->assertStatus(401);

    // Apagar la invitación en B no la apaga en A.
    $this->actingAs($this->b->owner)->putJson('/api/w/'.$this->b->ws->publicId().'/referrals/program', [
        'status' => 'active',
        'friend_reward' => ['kind' => 'percent', 'amount' => 15, 'expires_days' => 30, 'minimum_amount' => null],
        'referrer_reward' => ['type' => 'wallet', 'amount' => 20000],
        'rules' => ['min_order' => null, 'monthly_limit' => 10, 'return_days' => 15, 'qualify_on' => 'completed', 'review_suspicious' => true, 'signal_window_days' => 30, 'invite_on_thanks' => false],
        'share_text' => null,
    ])->assertOk();
    expect($this->getJson("/p/{$this->a->site->public_key}/widgets.json?page_type=thankyou&path=/")->json('referral.friend_reward'))->toBe('10% en su primera compra')
        ->and($this->getJson("/p/{$this->b->site->public_key}/widgets.json?page_type=thankyou&path=/")->json())->not->toHaveKey('referral');
    $this->actingAs($this->b->owner)->getJson('/api/w/'.$this->a->ws->publicId().'/referrals/program')->assertNotFound();
});
