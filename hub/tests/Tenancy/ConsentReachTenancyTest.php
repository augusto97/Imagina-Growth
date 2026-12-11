<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * «Cuántos te dejan escribirles» (0.34.0, revisión de módulos M11): las cifras de un negocio no cuentan personas,
 * permisos ni cambios de otro, y nadie las ve desde un negocio ajeno.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 10:00:00', 'America/Bogota'));
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $this->{$k} = (object) ['owner' => $owner, 'ws' => $this->workspaceFor($owner, "Tienda {$k}")];
    }
});

it('cada negocio cuenta solo sus personas y sus permisos', function () {
    $contact = function (object $w, bool $granted) {
        $id = strtoupper((string) Str::ulid());
        DB::table('contacts')->insert(['id' => $id, 'workspace_id' => $w->ws->id, 'phone_bidx' => 'p'.$id, 'created_at' => now(), 'updated_at' => now()]);
        if ($granted) {
            DB::table('contact_consents')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $w->ws->id, 'contact_id' => $id,
                'channel' => 'whatsapp', 'purpose' => 'marketing', 'status' => 'granted', 'source' => 'checkout', 'created_at' => now(), 'updated_at' => now()]);
            DB::table('consent_events')->insert(['workspace_id' => $w->ws->id, 'contact_id' => $id, 'channel' => 'whatsapp', 'purpose' => 'marketing',
                'action' => 'granted', 'source' => 'checkout', 'occurred_at' => now()->subDay(), 'created_at' => now()]);
        }
    };
    $contact($this->a, true);
    $contact($this->a, true);
    $contact($this->a, false);
    $contact($this->b, false);

    $api = fn (object $w) => "/api/w/{$w->ws->publicId()}/consent/reach";
    $a = collect($this->actingAs($this->a->owner)->getJson($api($this->a))->assertOk()->json('channels'))->firstWhere('channel', 'whatsapp');
    $b = $this->actingAs($this->b->owner)->getJson($api($this->b))->assertOk()->json();
    $bWa = collect($b['channels'])->firstWhere('channel', 'whatsapp');

    expect($a)->toMatchArray(['granted' => 2, 'reachable' => 3, 'missing' => 1, 'granted_30d' => 2])
        ->and($b['total'])->toBe(1)
        ->and($bWa)->toMatchArray(['granted' => 0, 'reachable' => 1, 'missing' => 1, 'granted_30d' => 0, 'sources' => []]);

    $this->actingAs($this->b->owner)->getJson($api($this->a))->assertNotFound();
});
