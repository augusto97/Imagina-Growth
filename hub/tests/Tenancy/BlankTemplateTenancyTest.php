<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/* La plantilla en blanco del editor (0.84.0) dice los números de WhatsApp del propio negocio, y solo a quien es de él. */

it('la plantilla en blanco es de cada negocio', function () {
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $this->{$k} = (object) ['owner' => $owner, 'ws' => $this->workspaceFor($owner, "Negocio {$k}")];
    }
    DB::table('channel_accounts')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->a->ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
        'display_name' => 'A', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);

    $url = fn (object $w) => "/api/w/{$w->ws->publicId()}/templates/blank?channel=whatsapp";
    $this->actingAs($this->a->owner)->getJson($url($this->a))->assertOk()->assertJsonPath('wa_numbers.official', true);
    $this->actingAs($this->b->owner)->getJson($url($this->b))->assertOk()->assertJsonPath('wa_numbers.official', false);
    $this->actingAs($this->b->owner)->getJson($url($this->a))->assertNotFound();
});
