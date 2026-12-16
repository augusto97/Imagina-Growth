<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Campaigns\CampaignFixtures;

/*
 * Mensajes propios de cada campaña (0.62.0, hub/CLAUDE.md §4): otro espacio de trabajo no empieza, no ve, no guarda
 * como plantilla ni borra el mensaje de una campaña ajena, y una plantilla ajena nunca se copia en una campaña.
 */

uses(CampaignFixtures::class);

beforeEach(function () {
    $this->campaignWorkspace();
    $this->otherOwner = $this->userWith2fa();
    $this->other = $this->workspaceFor($this->otherOwner, 'Otra tienda');
    $this->tpl = fn ($ws) => "/api/w/{$ws->publicId()}/templates";
    $this->cmp = fn ($ws) => "/api/w/{$ws->publicId()}/campaigns";
});

it('otro espacio de trabajo no empieza, ve, guarda ni borra el mensaje de una campaña ajena', function () {
    $id = $this->actingAs($this->owner)->postJson($this->api(), ['name' => 'Black Friday VIP', 'channel' => 'email'])->assertCreated()->json('id');
    $message = $this->actingAs($this->owner)->postJson($this->api("/$id/message"), ['variant' => 'A', 'from' => 'blank'])->assertCreated()->json('message.id');

    $their = ($this->cmp)($this->other);
    $theirTpl = ($this->tpl)($this->other);
    $this->actingAs($this->otherOwner)->postJson("$their/$id/message", ['variant' => 'A', 'from' => 'blank'])->assertNotFound();
    $this->actingAs($this->otherOwner)->getJson("$their/$id")->assertNotFound();
    $this->actingAs($this->otherOwner)->getJson("$theirTpl/$message")->assertNotFound();
    $this->actingAs($this->otherOwner)->postJson("$theirTpl/$message/save-as-template", ['name' => 'Robada'])->assertNotFound();
    $this->actingAs($this->otherOwner)->deleteJson("$theirTpl/$message")->assertNotFound();
    // Tampoco por la ruta del negocio ajeno.
    $this->actingAs($this->otherOwner)->postJson($this->api("/$id/message"), ['variant' => 'A', 'from' => 'blank'])->assertNotFound();

    expect($this->actingAs($this->otherOwner)->getJson($theirTpl)->json('data'))->toBe([])
        ->and(DB::table('templates')->where('workspace_id', $this->other->id)->count())->toBe(0)
        ->and(DB::table('templates')->where('id', substr($message, 4))->value('campaign_id'))->toBe(substr($id, 4));
});

it('una plantilla de otro espacio de trabajo no se copia en la campaña, ni al empezar ni al guardar', function () {
    $foreign = $this->template('email', 'Ajena', $this->other);
    $id = $this->actingAs($this->owner)->postJson($this->api(), ['name' => 'Black Friday VIP', 'channel' => 'email'])->assertCreated()->json('id');

    $this->actingAs($this->owner)->postJson($this->api("/$id/message"), ['variant' => 'A', 'from' => 'template', 'template_id' => $foreign])
        ->assertUnprocessable()->assertJsonValidationErrors('template_id');
    $this->actingAs($this->owner)->patchJson($this->api("/$id"), ['template_id' => $foreign])->assertUnprocessable()->assertJsonValidationErrors('template_id');

    expect(DB::table('templates')->where('workspace_id', $this->ws->id)->count())->toBe(0)
        ->and(DB::table('campaigns')->where('id', substr($id, 4))->value('template_id'))->toBeNull();
});

it('borrar, duplicar o cambiar el mensaje de una campaña no toca filas de otro espacio de trabajo con el mismo campaign_id', function () {
    $id = $this->actingAs($this->owner)->postJson($this->api(), ['name' => 'Black Friday VIP', 'channel' => 'email'])->assertCreated()->json('id');
    $raw = substr($id, 4);
    // Una fila ajena con el mismo campaign_id (datos corruptos o malintencionados) nunca se borra ni se copia desde aquí.
    $forged = strtoupper((string) Str::ulid());
    DB::table('templates')->insert([
        'id' => $forged, 'workspace_id' => $this->other->id, 'campaign_id' => $raw, 'channel' => 'email', 'name' => 'Ajena',
        'category' => 'marketing', 'status' => 'draft', 'subject' => 'Ajena', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->actingAs($this->owner)->postJson($this->api("/$id/message"), ['variant' => 'A', 'from' => 'blank'])->assertCreated();
    $this->actingAs($this->owner)->postJson($this->api("/$id/message"), ['variant' => 'A', 'from' => 'design', 'key' => 'gal_promotion'])->assertCreated();
    $copy = $this->actingAs($this->owner)->postJson($this->api("/$id/duplicate"))->assertCreated()->json('id');
    expect(DB::table('templates')->where('campaign_id', substr($copy, 4))->pluck('workspace_id')->all())->toBe([$this->ws->id]);

    $this->actingAs($this->owner)->deleteJson($this->api("/$id"))->assertSuccessful();
    expect(DB::table('templates')->where('id', $forged)->exists())->toBeTrue()
        ->and(DB::table('templates')->where('workspace_id', $this->ws->id)->where('campaign_id', $raw)->exists())->toBeFalse();
});

it('la migración no pasa a una campaña una plantilla de otro espacio de trabajo', function () {
    $foreign = substr($this->template('whatsapp', 'WhatsApp · Regreso', $this->other, null), 4);
    $campaign = strtoupper((string) Str::ulid());
    DB::table('campaigns')->insert([
        'id' => $campaign, 'workspace_id' => $this->ws->id, 'name' => 'Regreso', 'channel' => 'whatsapp', 'status' => 'draft', 'audience' => '{}',
        'template_id' => $foreign, 'created_at' => now(), 'updated_at' => now(),
    ]);

    $migration = require database_path('migrations/2027_07_01_620100_add_campaign_id_to_templates.php');
    (fn () => $this->adoptCampaignMessages())->call($migration);

    expect(DB::table('templates')->where('id', $foreign)->value('campaign_id'))->toBeNull();
});
