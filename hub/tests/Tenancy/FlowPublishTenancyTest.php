<?php

use App\Domain\Flows\Models\Flow;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Revisar, publicar y activar una automatización (0.84.0) entre espacios de trabajo: A no revisa ni prende la de B, y una plantilla
 * de B no sirve en la de A. Prefijo: «fpt».
 */

function fptFlow($ws): Flow
{
    return app(CurrentWorkspace::class)->run($ws, fn () => Flow::query()->create([
        'workspace_id' => $ws->id, 'name' => 'Bienvenida', 'status' => 'draft', 'trigger' => ['type' => 'manual'],
    ]));
}

it('A no revisa ni activa la automatización de B, ni usa sus plantillas', function () {
    $ownerA = $this->userWith2fa();
    $a = $this->workspaceFor($ownerA);
    $b = $this->workspaceFor($this->userWith2fa(), 'Otro negocio');
    [$flowA, $flowB] = [fptFlow($a), fptFlow($b)];
    $template = strtoupper((string) Str::ulid());
    DB::table('templates')->insert(['id' => $template, 'workspace_id' => $b->id, 'channel' => 'email', 'name' => 'De B', 'category' => 'marketing', 'status' => 'ready', 'subject' => 'Hola',
        'body_html' => '<p>Hola</p>', 'created_at' => now(), 'updated_at' => now()]);
    $graph = ['nodes' => [['id' => 'trigger', 'type' => 'trigger', 'config' => []], ['id' => 'mail', 'type' => 'send_email', 'config' => ['template_id' => "tpl_{$template}"]]], 'edges' => [['from' => 'trigger', 'to' => 'mail']]];
    $body = ['trigger' => ['type' => 'manual'], 'graph' => $graph];
    $api = "/api/w/{$a->publicId()}/flows";

    $this->actingAs($ownerA);
    $this->postJson("{$api}/{$flowB->publicId()}/check", $body)->assertNotFound();
    $this->postJson("{$api}/{$flowB->publicId()}/publish", ['activate' => true])->assertNotFound();
    $this->getJson("{$api}/{$flowB->publicId()}/entry")->assertNotFound();
    expect($this->postJson("{$api}/{$flowA->publicId()}/check", $body)->assertOk()->json('issues.mail.0'))->toBe('Elige una plantilla de correo para este envío.')
        ->and(Flow::withoutWorkspaceScope()->findOrFail($flowB->id)->status)->toBe(Flow::DRAFT);
});
