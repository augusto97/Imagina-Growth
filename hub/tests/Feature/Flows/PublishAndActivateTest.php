<?php

use App\Domain\Flows\Actions\ActivateWaitingFlows;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowVersion;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Flows\Support\FlowFixtures;

uses(FlowFixtures::class);

/*
 * La primera vez, publicar y activar es un solo paso (0.84.0, revisiones M16 y U6): queda activa o no cambia nada. Si lo único que
 * falta es que Meta apruebe sus mensajes, queda esperando y se activa sola, como las de la biblioteca.
 */

beforeEach(function () {
    $this->flowWorld();
    $this->fakeCoupons();
});

/** Un borrador propio que manda ese WhatsApp cuando se paga un pedido. */
function publishDraft($test, array $trigger = ['type' => 'event', 'event' => 'order.paid'], string $template = 'wa_birthday'): string
{
    $id = $test->actingAs($test->owner)->postJson($test->api(), ['name' => 'Gracias por tu compra'])->assertCreated()->json('id');
    $test->patchJson($test->api("/{$id}"), ['trigger' => $trigger, 'graph' => [
        'nodes' => [['id' => 'trigger', 'type' => 'trigger', 'config' => []], ['id' => 'wa', 'type' => 'send_whatsapp', 'config' => ['template_key' => $template]]],
        'edges' => [['from' => 'trigger', 'to' => 'wa']],
    ]])->assertOk();

    return $id;
}

function publishTemplateStatus($test, string $key, string $status): void
{
    DB::table('wa_templates')->where('workspace_id', $test->ws->id)->whereIn('id', DB::table('templates')->where('library_key', $key)->pluck('wa_template_id'))->update(['status' => $status]);
}

it('publica y activa en un solo paso', function () {
    $id = publishDraft($this);

    $this->postJson($this->api("/{$id}/publish"), ['activate' => true])->assertOk()
        ->assertJsonPath('status', 'active')->assertJsonPath('activated', true)
        ->assertJsonPath('current_version.version', 1)->assertJsonPath('has_draft', false);
});

it('sin el canal conectado no la deja a medias: sigue en borrador y dice qué conectar', function () {
    $id = publishDraft($this);
    DB::table('channel_accounts')->where('workspace_id', $this->ws->id)->update(['status' => 'disconnected']);

    $this->postJson($this->api("/{$id}/publish"), ['activate' => true])->assertUnprocessable()->assertJsonValidationErrors('channel');
    // La hoja para activarla lo dice antes, con el enlace a Conexiones.
    $this->getJson($this->api("/{$id}"))->assertJsonPath('status', 'draft')->assertJsonPath('current_version', null)->assertJsonPath('has_draft', true)
        ->assertJsonPath('missing_channels', ['whatsapp']);
    expect(FlowVersion::query()->withoutGlobalScopes()->whereNotNull('published_at')->count())->toBe(0);
});

it('si solo falta que Meta apruebe sus mensajes, queda esperando y se activa sola', function () {
    publishTemplateStatus($this, 'wa_birthday', 'PENDING');
    $id = publishDraft($this);

    // Lo dice antes de tocar nada: no es algo que la persona tenga que corregir.
    $this->getJson($this->api("/{$id}"))->assertJsonPath('waits_for_meta', true);
    $res = $this->postJson($this->api("/{$id}/publish"), ['activate' => true])->assertOk();
    expect($res->json('activated'))->toBeFalse()->and($res->json('status'))->toBe('draft')->and($res->json('waiting.since'))->not->toBeNull();

    publishTemplateStatus($this, 'wa_birthday', 'APPROVED');
    app(ActivateWaitingFlows::class)->handle($this->ws);
    $this->getJson($this->api("/{$id}"))->assertJsonPath('status', 'active')->assertJsonPath('waiting', null)->assertJsonPath('waits_for_meta', false);
});

it('mientras espera a Meta se puede dejar en borrador', function () {
    publishTemplateStatus($this, 'wa_birthday', 'PENDING');
    $id = publishDraft($this);
    $this->postJson($this->api("/{$id}/publish"), ['activate' => true])->assertOk();

    $this->postJson($this->api("/{$id}/pause"))->assertOk()->assertJsonPath('status', 'draft')->assertJsonPath('waiting', null);
    publishTemplateStatus($this, 'wa_birthday', 'APPROVED');
    app(ActivateWaitingFlows::class)->handle($this->ws);
    $this->getJson($this->api("/{$id}"))->assertJsonPath('status', 'draft');
});

it('si además le falta algo por corregir, no espera a Meta: dice qué', function () {
    publishTemplateStatus($this, 'wa_birthday', 'PENDING');
    $id = publishDraft($this);
    $graph = ['nodes' => [['id' => 'trigger', 'type' => 'trigger', 'config' => []], ['id' => 'wa', 'type' => 'send_whatsapp', 'config' => ['template_key' => 'wa_birthday']], ['id' => 'mail', 'type' => 'send_email', 'config' => []]],
        'edges' => [['from' => 'trigger', 'to' => 'wa'], ['from' => 'wa', 'to' => 'mail']]];

    $this->patchJson($this->api("/{$id}"), ['graph' => $graph])->assertOk()->assertJsonPath('waits_for_meta', false);
    $this->postJson($this->api("/{$id}/publish"), ['activate' => true])->assertUnprocessable()->assertJsonValidationErrors('graph.nodes.mail');
    expect(Flow::query()->withoutGlobalScopes()->whereNotNull('waiting_since')->exists())->toBeFalse();
});

it('con una cifra, dice antes a cuántas les escribiría y respeta a quién dejar por fuera', function () {
    $this->flowContact('luis@ejemplo.com', '+573009876543');
    $id = publishDraft($this, ['type' => 'threshold', 'metric' => 'orders_count', 'operator' => 'gte', 'value' => 1]);

    $entry = $this->getJson($this->api("/{$id}/entry"))->assertOk();
    expect($entry->json('threshold.people'))->toBe(2)->and($entry->json('threshold.whatsapp'))->toBe(2);
    $this->postJson($this->api("/{$id}/publish"), ['activate' => true, 'only_new' => true])->assertOk()->assertJsonPath('activated', true);
    expect(DB::table('flow_threshold_skips')->where('workspace_id', $this->ws->id)->count())->toBe(2);
});

it('una en pausa con cambios también: publica, sigue o termina con quienes quedaron a medias y se enciende', function () {
    $id = publishDraft($this);
    $this->postJson($this->api("/{$id}/publish"), ['activate' => true])->assertOk();
    $this->postJson($this->api("/{$id}/pause"))->assertOk();
    $flow = Flow::query()->withoutGlobalScopes()->firstOrFail();
    DB::table('flow_runs')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'flow_id' => $flow->id, 'flow_version_id' => $flow->current_version_id, 'contact_id' => $this->contact->id,
        'status' => 'waiting', 'trigger_key' => 'event:1', 'current_node_id' => 'wa', 'next_run_at' => now()->subHour(), 'started_at' => now()->subDay(), 'context' => '{}']);
    $graph = ['nodes' => [['id' => 'trigger', 'type' => 'trigger', 'config' => []], ['id' => 'mail', 'type' => 'send_email', 'config' => ['template_key' => 'birthday']]], 'edges' => [['from' => 'trigger', 'to' => 'mail']]];
    $this->patchJson($this->api("/{$id}"), ['graph' => $graph])->assertOk();

    $this->postJson($this->api("/{$id}/publish"), ['activate' => true, 'waiting' => 'finish'])->assertOk()
        ->assertJsonPath('status', 'active')->assertJsonPath('current_version.version', 2);
    expect(DB::table('flow_runs')->where('flow_id', $flow->id)->value('status'))->toBe('exited');
});

it('en blanco no tiene elegido cuándo empieza: se puede guardar así y dice que falta', function () {
    $new = $this->actingAs($this->owner)->postJson($this->api(), ['name' => 'Mi automatización'])->assertCreated();
    expect($new->json('trigger.type'))->toBeNull()->and($new->json('issues.trigger'))->toBe(['Elige cuándo empieza.']);
    $id = $new->json('id');

    $graph = ['nodes' => [['id' => 'trigger', 'type' => 'trigger', 'config' => []], ['id' => 'tag', 'type' => 'tag', 'config' => ['add' => ['vip']]]], 'edges' => [['from' => 'trigger', 'to' => 'tag']]];
    $this->patchJson($this->api("/{$id}"), ['trigger' => ['type' => null], 'graph' => $graph])->assertOk()->assertJsonPath('issues', ['trigger' => ['Elige cuándo empieza.']]);
    $this->postJson($this->api("/{$id}/publish"), ['activate' => true])->assertUnprocessable()->assertJsonValidationErrors('graph.nodes.trigger');

    // Ya publicada no puede quedarse sin comienzo.
    $this->patchJson($this->api("/{$id}"), ['trigger' => ['type' => 'manual']])->assertOk();
    $this->postJson($this->api("/{$id}/publish"))->assertOk();
    $this->patchJson($this->api("/{$id}"), ['trigger' => ['type' => null]])->assertUnprocessable()->assertJsonValidationErrors('trigger.type');
});

it('revisa lo que se está editando sin guardarlo', function () {
    $id = publishDraft($this);
    $graph = ['nodes' => [['id' => 'trigger', 'type' => 'trigger', 'config' => []], ['id' => 'mail', 'type' => 'send_email', 'config' => []]], 'edges' => [['from' => 'trigger', 'to' => 'mail']]];
    $check = fn (array $body) => $this->postJson($this->api("/{$id}/check"), $body);

    $check(['trigger' => ['type' => 'event', 'event' => 'order.paid'], 'graph' => $graph])->assertOk()
        ->assertJsonPath('issues.mail.0', 'Elige una plantilla de correo para este envío.')->assertJsonPath('waits_for_meta', false);
    $graph['nodes'][1]['config'] = ['template_key' => 'post_purchase'];
    $check(['trigger' => ['type' => 'event', 'event' => 'order.paid'], 'graph' => $graph])->assertOk()->assertJsonPath('issues', []);
    // Un comienzo a medio elegir dice lo suyo.
    $check(['trigger' => ['type' => 'event', 'event' => null], 'graph' => $graph])->assertOk()->assertJsonPath('issues', ['trigger' => ['Elige qué tiene que pasar para que empiece.']]);

    // Nada quedó guardado, y quien solo mira no la usa.
    $this->getJson($this->api("/{$id}"))->assertJsonPath('graph.nodes.1.id', 'wa');
    $this->actingAs($this->addMember($this->ws, WorkspaceRole::Viewer));
    $check(['trigger' => ['type' => null], 'graph' => $graph])->assertForbidden();
});
