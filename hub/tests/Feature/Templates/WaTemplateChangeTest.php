<?php

use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Campaigns\Support\CampaignMessages;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowVersion;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Templates\Contracts\TemplateRenderer;
use App\Domain\Templates\Data\RenderContext;
use App\Domain\Templates\Models\Template;
use App\Domain\Templates\Support\WhatsAppApproval;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/*
 * Cambiar una plantilla de WhatsApp aprobada sin parar los envíos (0.78.0): el cambio va a Meta aparte y el relevo se hace
 * cuando lo aprueba. Y dos pestañas con la misma plantilla no se pisan en silencio.
 */

beforeEach(function () {
    config(['igr-messaging.meta.graph_url' => 'https://graph.test', 'igr-messaging.links_url' => 'https://go.test']);
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner, 'Pinturas La 14');
    $this->ws->forceFill(['country' => 'CO'])->save();
    $this->url = "/api/w/{$this->ws->publicId()}/templates";
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->meta = 0;
    Http::fake(['graph.test/*/message_templates*' => function () {
        return Http::response(['id' => 'meta-'.(++$this->meta), 'status' => 'PENDING', 'category' => 'MARKETING']);
    }, 'graph.test/*' => Http::response(['success' => true])]);
    $this->account = ($this->in)(fn () => ChannelAccount::query()->create([
        'workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'Ventas',
        'status' => 'active', 'quality_rating' => 'GREEN', 'is_default' => true, 'external_id' => '1111', 'identity' => '+57 300 0000000',
        'config' => ['waba_id' => '2222', 'phone_number_id' => '1111', 'access_token' => 'EAAB-token-de-prueba'],
    ]));

    // «Carrito», escrita aquí y ya aprobada por Meta.
    $this->id = $this->actingAs($this->owner)->postJson($this->url, ['channel' => 'whatsapp', 'name' => 'Carrito', 'category' => 'marketing',
        'body_text' => 'Hola {{ contacto.nombre }}, dejaste algo en tu carrito.'])->assertCreated()->json('id');
    $this->submit = fn (string $text) => [
        $this->actingAs($this->owner)->patchJson("{$this->url}/{$this->id}", ['body_text' => $text])->assertOk(),
        $this->actingAs($this->owner)->postJson("{$this->url}/{$this->id}/whatsapp/submit"),
    ][1];
    $this->template = fn () => ($this->in)(fn () => Template::findByPublicId($this->id));
    // Meta responde: por Eloquent, como el aviso de Meta y la sincronización.
    $this->answer = fn (string $id, string $status) => ($this->in)(fn () => WaTemplate::query()->findOrFail($id)->forceFill(['status' => $status, 'rejected_reason' => $status === 'REJECTED' ? 'INVALID_FORMAT' : null])->save());
    $this->sends = fn () => ($this->in)(fn () => app(TemplateRenderer::class)->render(($this->template)()->id, new RenderContext($this->ws, null, ['contacto' => ['nombre' => 'Ana'], 'tienda' => ['nombre' => 'Pinturas']])))->waTemplateName;

    $this->actingAs($this->owner)->postJson("{$this->url}/{$this->id}/whatsapp/submit")->assertOk();
    $this->first = ($this->template)()->wa_template_id;
    ($this->answer)($this->first, 'APPROVED');
});

it('mientras Meta revisa el cambio sigue saliendo la aprobada, y al aprobarlo sale la nueva', function () {
    $res = ($this->submit)('Hola, {{ tienda.nombre }} te guardó el carrito, {{ contacto.nombre }}. Vuelve cuando quieras.')->assertOk();
    expect($res->json('whatsapp_submission.status'))->toBe('change_submitted')->and($res->json('whatsapp_submission.message'))->toContain('sigue saliendo el mensaje de antes')
        ->and($res->json('wa_status'))->toBe('APPROVED')->and($res->json('wa_change.status'))->toBe('PENDING');

    $tpl = ($this->template)();
    expect($tpl->wa_template_id)->toBe($this->first)->and($tpl->variables['body'])->toBe([1 => '{{ contacto.nombre }}'])
        ->and(DB::table('wa_templates')->where('id', $this->first)->value('status'))->toBe('APPROVED')
        ->and(($this->in)(fn () => WhatsAppApproval::issue($this->ws->id, $this->id)))->toBeNull()
        ->and(($this->sends)())->toBe('igr_carrito');
    // Nada se edita en Meta: la aprobada no vuelve a revisión.
    Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/meta-1'));

    // Otra vez el mismo texto no la repite; otro distinto espera la respuesta de Meta.
    expect($this->actingAs($this->owner)->postJson("{$this->url}/{$this->id}/whatsapp/submit")->json('whatsapp_submission.status'))->toBe('unchanged')->and($this->meta)->toBe(2);
    ($this->submit)('Hola {{ contacto.nombre }}, otro texto más para el carrito.')->assertUnprocessable()->assertJsonValidationErrors('body_text');

    $next = $tpl->wa_next_template_id;
    ($this->answer)($next, 'APPROVED');
    $tpl = ($this->template)();
    expect($tpl->wa_template_id)->toBe($next)->and($tpl->wa_next_template_id)->toBeNull()->and($tpl->wa_next_variables)->toBeNull()
        ->and($tpl->variables['body'])->toBe([1 => '{{ tienda.nombre }}', 2 => '{{ contacto.nombre }}'])
        ->and(($this->sends)())->toBe('igr_carrito_2')
        ->and(DB::table('audit_logs')->where('action', 'wa_template.switched')->count())->toBe(1);
});

it('si Meta rechaza el cambio sigue la anterior; se corrige ese mismo cambio o se vuelve al texto de antes', function () {
    ($this->submit)('Hola {{ contacto.nombre }}, este cambio no le va a gustar a Meta.')->assertOk();
    $next = ($this->template)()->wa_next_template_id;
    ($this->answer)($next, 'REJECTED');

    $list = collect($this->actingAs($this->owner)->getJson("{$this->url}?channel=whatsapp")->json('data'))->firstWhere('id', $this->id);
    expect($list['wa_status'])->toBe('APPROVED')->and($list['wa_change']['status'])->toBe('REJECTED')
        ->and($list['wa_change']['rejected_text'])->toBe(WhatsAppApproval::reason('INVALID_FORMAT'))
        ->and(($this->sends)())->toBe('igr_carrito');

    $fixed = ($this->submit)('Hola {{ contacto.nombre }}, corregimos lo que pidió Meta.')->assertOk();
    expect($fixed->json('whatsapp_submission.status'))->toBe('change_submitted')->and($fixed->json('wa_change.status'))->toBe('PENDING')
        ->and(($this->template)()->wa_next_template_id)->toBe($next)->and($this->meta)->toBe(2);
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/meta-2'));

    ($this->answer)($next, 'REJECTED');
    $back = ($this->submit)('Hola {{ contacto.nombre }}, dejaste algo en tu carrito.')->assertOk();
    expect($back->json('whatsapp_submission.status'))->toBe('unchanged')->and($back->json('wa_change'))->toBeNull()
        ->and(($this->template)()->wa_template_id)->toBe($this->first);
});

it('la campaña que copia la plantilla con un cambio en revisión espera el texto nuevo, que es el que muestra', function () {
    ($this->submit)('Hola {{ contacto.nombre }}, este es el texto nuevo del carrito.')->assertOk();
    $tpl = ($this->template)();
    $copy = ($this->in)(function () use ($tpl) {
        $campaign = Campaign::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Regreso', 'channel' => 'whatsapp', 'status' => 'draft', 'created_by' => $this->owner->id]);

        return CampaignMessages::copy($campaign, $tpl, 'A', $this->owner->id);
    });
    expect($copy->body_text)->toContain('texto nuevo')->and($copy->wa_template_id)->toBe($tpl->wa_next_template_id)->and($copy->wa_next_template_id)->toBeNull();
});

it('el editor avanzado de Meta dice en cuántas automatizaciones y campañas se usa la aprobada', function () {
    ($this->in)(function () {
        $flow = Flow::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Carrito', 'status' => 'active', 'trigger' => ['type' => 'event', 'event' => 'cart.abandoned']]);
        FlowVersion::query()->create(['workspace_id' => $this->ws->id, 'flow_id' => $flow->id, 'version' => 1, 'published_at' => now(),
            'graph' => ['nodes' => [['id' => 'n1', 'type' => 'send_whatsapp', 'config' => ['template_id' => $this->id]]], 'edges' => []]]);
    });
    $row = $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/wa-templates")->assertOk()->json('data.0');
    expect($row['usage'])->toBe(['flows' => 1, 'campaigns' => 0]);
});

it('dos pestañas con la misma plantilla no se pisan: la segunda avisa y decide', function () {
    $sms = $this->actingAs($this->owner)->postJson($this->url, ['channel' => 'sms', 'name' => 'Aviso', 'category' => 'utility', 'body_text' => 'Tu pedido salió.'])->assertCreated();
    $path = "{$this->url}/{$sms->json('id')}";
    $opened = $this->actingAs($this->owner)->getJson($path)->json('revision');
    expect($opened)->toBe($sms->json('revision'));

    $one = $this->actingAs($this->owner)->patchJson($path, ['body_text' => 'Tu pedido va en camino.', 'base_revision' => $opened])->assertOk();
    $this->actingAs($this->owner)->patchJson($path, ['body_text' => 'Otra cosa.', 'base_revision' => $opened])->assertUnprocessable()->assertJsonValidationErrors('revision');
    expect($this->actingAs($this->owner)->getJson($path)->json('body_text'))->toBe('Tu pedido va en camino.');
    // Con la huella de lo último, o sin ella (guardar encima), sí.
    $this->actingAs($this->owner)->patchJson($path, ['body_text' => 'La tercera.', 'base_revision' => $one->json('revision')])->assertOk();
    $this->actingAs($this->owner)->patchJson($path, ['body_text' => 'Encima.'])->assertOk()->assertJsonPath('body_text', 'Encima.');
});

it('que Meta apruebe el cambio no cuenta como que otro la editó', function () {
    $res = ($this->submit)('Hola {{ contacto.nombre }}, este es el texto nuevo del carrito.')->assertOk();
    ($this->answer)(($this->template)()->wa_next_template_id, 'APPROVED');
    $this->actingAs($this->owner)->patchJson("{$this->url}/{$this->id}", ['name' => 'Carrito 2', 'base_revision' => $res->json('revision')])->assertOk();
});
