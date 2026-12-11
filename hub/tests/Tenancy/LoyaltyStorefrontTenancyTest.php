<?php

require_once __DIR__.'/../Feature/Loyalty/LoyaltyFixtures.php';

/*
 * El botón de recompensas en la tienda (0.30.0, W6; hub/CLAUDE.md §4): el de un espacio de trabajo no se cambia desde
 * otro ni aparece en el widgets.json de otro sitio.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Tienda {$k}");
        [$site] = $this->connectedSite($ws, "tienda-{$k}.co");
        $this->{$k} = (object) compact('owner', 'ws', 'site');
    }
    loyaltyProgram($this->a->ws, ['storefront' => ['launcher' => true, 'position' => 'right']]);
    loyaltyProgram($this->b->ws, ['status' => 'paused']);
});

it('el botón de A no se cambia desde B ni sale en la tienda de B', function () {
    $this->actingAs($this->b->owner)->putJson('/api/w/'.$this->a->ws->publicId().'/loyalty/storefront', ['launcher' => false, 'position' => 'left'])->assertNotFound();
    $this->actingAs($this->b->owner)->getJson('/api/w/'.$this->a->ws->publicId().'/loyalty')->assertNotFound();

    expect($this->getJson("/p/{$this->a->site->public_key}/widgets.json?page_type=home&path=/")->json('rewards.position'))->toBe('right')
        ->and($this->getJson("/p/{$this->b->site->public_key}/widgets.json?page_type=home&path=/")->json())->not->toHaveKey('rewards');

    $res = $this->actingAs($this->b->owner)->getJson('/api/w/'.$this->b->ws->publicId().'/loyalty')->assertOk();
    expect($res->json('storefront'))->toBe(['launcher' => false, 'position' => 'left'])
        ->and(collect($res->json('plugin.old_sites'))->pluck('name')->all())->not->toContain('tienda-a.co');
});
