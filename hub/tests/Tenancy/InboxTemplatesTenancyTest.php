<?php

use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Templates\Models\Template;
use App\Support\Tenancy\CurrentWorkspace;

/*
 * Las plantillas de la bandeja (0.59.0): la lista suma las de la biblioteca enlazadas con una aprobada en Meta, y cada
 * espacio de trabajo ve solo las suyas aunque la aprobada de otro esté enlazada.
 */

it('cada espacio de trabajo ve solo sus plantillas en la bandeja', function () {
    $made = [];
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Tienda {$k}");
        $template = app(CurrentWorkspace::class)->run($ws, function () use ($ws, $k) {
            $account = ChannelAccount::query()->create(['workspace_id' => $ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
                'display_name' => 'WA', 'status' => 'active', 'is_default' => true, 'external_id' => "300{$k}", 'config' => []]);
            $approved = WaTemplate::query()->create(['workspace_id' => $ws->id, 'channel_account_id' => $account->id, 'name' => "pedido_{$k}",
                'language' => 'es', 'category' => 'UTILITY', 'status' => 'APPROVED', 'components' => []]);

            return Template::query()->create(['workspace_id' => $ws->id, 'channel' => 'whatsapp', 'name' => "Pedido {$k}", 'category' => 'utility',
                'status' => 'draft', 'wa_template_id' => $approved->id]);
        });
        $made[$k] = (object) ['owner' => $owner, 'ws' => $ws, 'template' => $template];
    }

    foreach (['a' => 'b', 'b' => 'a'] as $mine => $theirs) {
        $ids = $this->actingAs($made[$mine]->owner)->getJson("/api/w/{$made[$mine]->ws->publicId()}/inbox/templates")->assertOk()->json('data.*.id');
        expect($ids)->toBe([$made[$mine]->template->publicId()])->not->toContain($made[$theirs]->template->publicId());
    }
    // Quien no es miembro no llega a la lista del otro.
    $this->actingAs($made['b']->owner)->getJson("/api/w/{$made['a']->ws->publicId()}/inbox/templates")->assertNotFound();
});
