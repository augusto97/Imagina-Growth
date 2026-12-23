<?php

use App\Analytics\Ch;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * El aviso de cookies de cada sitio (0.84.0): un negocio solo ve sus sitios, con sus visitas, y nadie lo abre desde otro negocio.
 */

it('cada negocio ve sus sitios con sus visitas', function () {
    $this->useIngestInfrastructure();
    $this->travelTo(CarbonImmutable::parse('2026-12-23 10:00:00', 'America/Bogota'));
    foreach (['a' => 100, 'b' => 25] as $k => $known) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Tienda {$k}");
        [$site] = $this->connectedSite($ws, "{$k}.co");
        $site->forceFill(['capabilities' => ['cookie_banner' => 'complianz']])->save();
        app(Ch::class)->insert('events', array_map(fn (int $i): array => [
            'workspace_id' => (int) $ws->refresh()->ch_id, 'site_id' => (int) DB::table('sites')->where('id', $site->id)->value('ch_id'), 'event_id' => (string) Str::uuid7(),
            'event' => 'page.viewed', 'occurred_at' => now()->subDay()->utc()->format('Y-m-d H:i:s'), 'received_at' => now()->subDay()->utc()->format('Y-m-d H:i:s'),
            'source_type' => 'browser', 'anonymous_id' => $i <= $known ? 'v'.$i : '',
        ], range(1, 100)));
        $this->{$k} = (object) ['owner' => $owner, 'url' => "/api/w/{$ws->publicId()}/consent/banners"];
    }

    $this->actingAs($this->a->owner)->getJson($this->a->url)->assertOk()->assertJsonCount(1, 'sites')->assertJsonPath('sites.0.host', 'a.co')->assertJsonPath('sites.0.measured', 1);
    $this->actingAs($this->b->owner)->getJson($this->b->url)->assertOk()->assertJsonCount(1, 'sites')->assertJsonPath('sites.0.host', 'b.co')->assertJsonPath('sites.0.measured', 0.25);
    $this->actingAs($this->b->owner)->getJson($this->a->url)->assertNotFound();
});
