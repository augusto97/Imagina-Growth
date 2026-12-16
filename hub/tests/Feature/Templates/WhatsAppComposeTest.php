<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Templates\Contracts\TemplateRenderer;
use App\Domain\Templates\Data\RenderContext;
use App\Domain\Templates\Models\Template;
use App\Domain\Templates\Support\WhatsAppApproval;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/*
 * El WhatsApp en una sola pantalla (0.28.0, revisión M2 y M9): se escribe en Plantillas, se ve con los datos de un
 * cliente real, se envía a Meta desde ahí y se prueba en el WhatsApp de quien la escribe. Con WhatsApp no oficial no hay
 * Meta: el texto queda listo para usar.
 */

beforeEach(function () {
    config(['igr-messaging.meta.graph_url' => 'https://graph.test', 'igr-messaging.links_url' => 'https://go.test']);
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner, 'Pinturas La 14');
    $this->ws->forceFill(['country' => 'CO'])->save();
    $this->url = "/api/w/{$this->ws->publicId()}/templates";
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
});

function composeAccount($test, string $provider = 'meta_cloud'): ChannelAccount
{
    return ($test->in)(fn () => ChannelAccount::query()->create([
        'workspace_id' => $test->ws->id, 'channel' => 'whatsapp', 'provider' => $provider, 'display_name' => 'WhatsApp',
        'status' => 'active', 'quality_rating' => 'GREEN', 'is_default' => true, 'external_id' => '1111', 'identity' => '+57 300 0000000',
        'config' => ['waba_id' => '2222', 'phone_number_id' => '1111', 'access_token' => 'EAAB-token-de-prueba'],
    ]));
}

function composeDraft($test, array $overrides = []): array
{
    return $test->actingAs($test->owner)->postJson($test->url, $overrides + [
        'channel' => 'whatsapp', 'name' => 'Regreso de clientes', 'category' => 'marketing',
        'body_text' => "Hola {{ contacto.nombre | default: 'hola' }}, te extrañamos en {{ tienda.nombre }}.\nMira lo nuevo de esta semana.",
        'wa_compose' => ['footer' => 'Responde BAJA para no recibir más', 'buttons' => [['type' => 'URL', 'text' => 'Ver la tienda', 'url' => 'https://tienda.co']]],
    ])->assertCreated()->json();
}

it('escribe, envía a Meta y enlaza la plantilla con su pie, botones y datos', function () {
    composeAccount($this);
    Http::fake(['graph.test/*/2222/message_templates*' => Http::response(['id' => '999', 'status' => 'PENDING', 'category' => 'MARKETING'])]);
    $draft = composeDraft($this);
    expect($draft['wa_compose']['footer'])->toBe('Responde BAJA para no recibir más')->and($draft['wa_compose']['buttons'][0]['url'])->toBe('https://tienda.co');

    $res = $this->actingAs($this->owner)->postJson("{$this->url}/{$draft['id']}/whatsapp/submit")->assertOk();
    expect($res->json('whatsapp_submission.status'))->toBe('submitted')->and($res->json('wa_status'))->toBe('PENDING')
        ->and($res->json('wa_template_name'))->toBe('igr_regreso_de_clientes');
    $sent = array_values(array_filter(Http::recorded()->all(), fn ($p) => str_contains($p[0]->url(), 'message_templates')))[0][0]->data();
    $body = collect($sent['components'])->firstWhere('type', 'BODY');
    expect($body['text'])->toBe("Hola {{1}}, te extrañamos en {{2}}.\nMira lo nuevo de esta semana.")
        ->and(collect($sent['components'])->firstWhere('type', 'FOOTER')['text'])->toBe('Responde BAJA para no recibir más')
        ->and($sent['category'])->toBe('MARKETING');
    $model = ($this->in)(fn () => Template::findByPublicId($draft['id']));
    expect($model->variables['body'])->toBe([1 => "{{ contacto.nombre | default: 'hola' }}", 2 => '{{ tienda.nombre }}']);
    expect(DB::table('audit_logs')->where('action', 'wa_template.submitted')->exists())->toBeTrue();

    // Sin cambios: no se vuelve a mandar. Rechazada y corregida: se edita en Meta y vuelve a revisión.
    expect($this->actingAs($this->owner)->postJson("{$this->url}/{$draft['id']}/whatsapp/submit")->json('whatsapp_submission.status'))->toBe('unchanged');
    DB::table('wa_templates')->where('id', $model->wa_template_id)->update(['status' => 'REJECTED', 'rejected_reason' => 'INVALID_FORMAT']);
    $list = collect($this->actingAs($this->owner)->getJson("{$this->url}?channel=whatsapp")->json('data'))->firstWhere('id', $draft['id']);
    expect($list['wa_rejected_text'])->toBe(WhatsAppApproval::reason('INVALID_FORMAT'))->and($list['wa_rejected_advice'])->toContain('no empiece ni termine');
    Http::fake(['graph.test/*' => Http::response(['success' => true])]);
    $this->actingAs($this->owner)->patchJson("{$this->url}/{$draft['id']}", ['body_text' => 'Hola {{ contacto.nombre }}, volvió lo que te gusta en la tienda.'])->assertOk();
    $again = $this->actingAs($this->owner)->postJson("{$this->url}/{$draft['id']}/whatsapp/submit")->assertOk();
    expect($again->json('whatsapp_submission.status'))->toBe('resubmitted')->and($again->json('wa_status'))->toBe('PENDING')
        ->and(DB::table('wa_templates')->where('id', $model->wa_template_id)->value('rejected_reason'))->toBeNull();
});

it('no envía a Meta un texto que rompe sus reglas ni uno con listas', function () {
    composeAccount($this);
    Http::fake();
    $starts = composeDraft($this, ['name' => 'Mal', 'body_text' => '{{ contacto.nombre }} hola']);
    $this->actingAs($this->owner)->postJson("{$this->url}/{$starts['id']}/whatsapp/submit")->assertUnprocessable()->assertJsonValidationErrors('body_text');
    $loop = composeDraft($this, ['name' => 'Lista', 'body_text' => "Tu carrito:\n{% for item in carrito.items %}{{ item.nombre }}{% endfor %} te espera."]);
    $this->actingAs($this->owner)->postJson("{$this->url}/{$loop['id']}/whatsapp/submit")->assertUnprocessable()->assertJsonValidationErrors('body_text');
    Http::assertNothingSent();
});

it('sin número oficial pide conectarlo; con solo WhatsApp no oficial el texto sale tal cual, sin Meta', function () {
    $draft = composeDraft($this);
    expect($this->actingAs($this->owner)->postJson("{$this->url}/{$draft['id']}/whatsapp/submit")->json('whatsapp_submission.status'))->toBe('not_connected');

    composeAccount($this, 'imagina_whats');
    $res = $this->actingAs($this->owner)->postJson("{$this->url}/{$draft['id']}/whatsapp/submit")->assertOk();
    expect($res->json('whatsapp_submission.status'))->toBe('text_only')
        ->and($this->actingAs($this->owner)->getJson("{$this->url}?channel=whatsapp")->json('meta.whatsapp_text_only'))->toBeTrue();
    $model = ($this->in)(fn () => Template::findByPublicId($draft['id']));
    expect(WhatsAppApproval::issue($this->ws->id, $model->id))->toBeNull();
    $contact = ($this->in)(fn () => Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Marta']));
    $text = ($this->in)(fn () => app(TemplateRenderer::class)->render($model->id, new RenderContext($this->ws, $contact, [])))->text;
    expect($text)->toStartWith('Hola Marta, te extrañamos en')->toEndWith('Responde BAJA para no recibir más');

    // Con un número oficial además, vuelve a hacer falta la aprobación de Meta.
    composeAccount($this);
    expect(WhatsAppApproval::issue($this->ws->id, $model->id)['code'])->toBe(WhatsAppApproval::NOT_LINKED);
});

it('el número de la demostración tampoco pasa por Meta: el texto queda listo (0.62.0)', function () {
    composeAccount($this, 'demo');
    expect(WhatsAppApproval::textOnly($this->ws->id))->toBeTrue();
    $draft = composeDraft($this);
    expect($this->actingAs($this->owner)->postJson("{$this->url}/{$draft['id']}/whatsapp/submit")->json('whatsapp_submission.status'))->toBe('text_only')
        ->and($this->actingAs($this->owner)->getJson("{$this->url}/{$draft['id']}")->json('wa_numbers.text_only'))->toBeTrue();

    // Un proveedor que no conocemos no cuenta como «sin Meta».
    DB::table('channel_accounts')->where('workspace_id', $this->ws->id)->update(['provider' => 'otro']);
    expect(WhatsAppApproval::textOnly($this->ws->id))->toBeFalse();
});

it('la lista dice la primera línea y en cuántas automatizaciones y campañas se usa', function () {
    $draft = composeDraft($this);
    $model = ($this->in)(fn () => Template::findByPublicId($draft['id']));
    $flowId = strtoupper((string) Str::ulid());
    DB::table('flows')->insert(['id' => $flowId, 'workspace_id' => $this->ws->id, 'name' => 'Regreso', 'status' => 'active', 'trigger' => '{}', 'created_at' => now(), 'updated_at' => now()]);
    foreach ([1 => 'tpl_'.$model->id, 2 => $model->id] as $version => $ref) {
        DB::table('flow_versions')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'flow_id' => $flowId, 'version' => $version,
            'graph' => json_encode(['nodes' => [['id' => 'a', 'type' => 'send_whatsapp', 'config' => ['template_id' => $ref]], ['id' => 'b', 'type' => 'send_whatsapp', 'config' => ['template_id' => $ref]]], 'edges' => []]),
            'created_at' => now(), 'updated_at' => now()]);
    }
    foreach (['draft', 'sent', 'cancelled'] as $status) {
        DB::table('campaigns')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'name' => "Campaña {$status}", 'channel' => 'whatsapp',
            'status' => $status, 'audience' => '{}', 'template_id' => $status === 'sent' ? null : $model->id,
            'variants' => $status === 'sent' ? json_encode([['key' => 'a', 'template_id' => 'tpl_'.$model->id, 'weight' => 1]]) : null, 'created_at' => now(), 'updated_at' => now()]);
    }
    $row = collect($this->actingAs($this->owner)->getJson("{$this->url}?channel=whatsapp")->assertOk()->json('data'))->firstWhere('id', $draft['id']);
    expect($row['excerpt'])->toBe("Hola {{ contacto.nombre | default: 'hola' }}, te extrañamos en {{ tienda.nombre }}.")
        // La miniatura de la lista (0.61.0): el texto entero (hasta 280 letras), no solo la primera línea.
        ->and($row['preview'])->toStartWith("Hola {{ contacto.nombre | default: 'hola' }}, te extrañamos en {{ tienda.nombre }}.")
        ->and($row['usage'])->toBe(['flows' => 1, 'campaigns' => 2]);
});

it('la vista previa usa un cliente real del espacio de trabajo y el texto escrito', function () {
    ($this->in)(fn () => Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Rosa']));
    $draft = composeDraft($this);
    $res = $this->actingAs($this->owner)->postJson("{$this->url}/{$draft['id']}/preview", ['real' => true])->assertOk();
    expect($res->json('text'))->toStartWith('Hola Rosa, te extrañamos en Pinturas La 14')->and($res->json('contact.name'))->toBe('Rosa')
        ->and($res->json('wa_compose.buttons.0.text'))->toBe('Ver la tienda');
    $sample = $this->actingAs($this->owner)->postJson("{$this->url}/{$draft['id']}/preview")->assertOk();
    expect($sample->json('contact'))->toBeNull()->and($sample->json('text'))->toStartWith('Hola Laura');
});

it('la prueba por WhatsApp sale solo aprobada, a quien la pide y como prueba', function () {
    $fake = FakeMessageDispatcher::install();
    composeAccount($this);
    $draft = composeDraft($this);
    $pending = $this->actingAs($this->owner)->postJson("{$this->url}/{$draft['id']}/test-whatsapp", ['to' => '300 123 4567'])->assertOk();
    expect($pending->json('sent'))->toBeFalse()->and($pending->json('message'))->toContain('envíala a Meta')->and($fake->dispatched)->toBe([]);

    $model = ($this->in)(fn () => Template::findByPublicId($draft['id']));
    $wa = ($this->in)(fn () => WaTemplate::query()->create(['workspace_id' => $this->ws->id, 'channel_account_id' => ChannelAccount::query()->value('id'),
        'name' => 'igr_regreso', 'language' => 'es', 'category' => 'MARKETING', 'status' => 'APPROVED', 'components' => [['type' => 'BODY', 'text' => 'Hola {{1}}']]]));
    $model->forceFill(['wa_template_id' => $wa->id])->save();
    $this->actingAs($this->owner)->postJson("{$this->url}/{$draft['id']}/test-whatsapp", ['to' => 'no-es-un-numero'])->assertUnprocessable()->assertJsonValidationErrors('to');
    $ok = $this->actingAs($this->owner)->postJson("{$this->url}/{$draft['id']}/test-whatsapp", ['to' => '300 123 4567'])->assertOk();
    expect($ok->json('sent'))->toBeTrue()->and($ok->json('to'))->not->toContain('1234567');
    $message = $fake->dispatched[0];
    expect($message->channel)->toBe(Channel::WhatsApp)->and($message->kind)->toBe(MessageKind::Transactional)->and($message->isTest)->toBeTrue()
        ->and($message->to)->toBe('+573001234567')->and($message->templateId)->toBe($model->id)->and($message->contactId)->toBeNull();
    expect(DB::table('audit_logs')->where('action', 'template.whatsapp_test_sent')->value('changes'))->not->toContain('3001234567');
});

it('la IA escribe el texto con los datos del selector y corrige uno rechazado sin inventar cifras', function () {
    $ai = FakeAiGateway::install()
        ->replyJson(['body' => 'Hola {{1}}, en {{2}} tenemos 20% en pinturas esta semana.', 'variables' => [
            ['index' => 1, 'meaning' => 'nombre', 'example' => 'Laura', 'source' => "{{ contacto.nombre | default: 'hola' }}"],
            ['index' => 2, 'meaning' => 'negocio', 'example' => 'Pinturas La 14', 'source' => '{{ tienda.nombre }}'],
        ]])
        ->replyJson(['body' => 'Hola {{1}}, tu pedido está listo.', 'variables' => [['index' => 1, 'meaning' => 'nombre', 'example' => 'Laura', 'source' => 'inventado']]]);
    $copilot = "/api/w/{$this->ws->publicId()}/copilot/content/whatsapp";
    $res = $this->actingAs($this->owner)->postJson($copilot, ['goal' => 'Promoción de pinturas', 'offer' => '20% en pinturas', 'with_sources' => true])->assertOk();
    expect($res->json('text'))->toBe("Hola {{ contacto.nombre | default: 'hola' }}, en {{ tienda.nombre }} tenemos 20% en pinturas esta semana.");
    expect(json_encode($ai->requests[0]['request']->outputSchema))->toContain('tienda.nombre')
        ->and($ai->requests[0]['request']->system)->toContain('Nombre del negocio');

    $fix = $this->actingAs($this->owner)->postJson($copilot, ['goal' => 'Corregir el texto rechazado por Meta', 'with_sources' => true,
        'fix_text' => 'Tu pedido está listo, {{ contacto.nombre }}', 'fix_reason' => 'el formato no es válido'])->assertOk();
    expect($fix->json('text'))->toBeNull()->and($fix->json('variables.0.source'))->toBeNull();
    expect($ai->requests[1]['request']->messages[0]['content'])->toContain('fix_reason');
});

it('una de la biblioteca guardada sin tocar su pie ni sus botones conserva los de su entrada', function () {
    $installed = $this->actingAs($this->owner)->postJson("{$this->url}/library/wa_appointment_confirm")->assertSuccessful()->json();
    $detail = $this->actingAs($this->owner)->getJson("{$this->url}/{$installed['id']}")->assertOk()->json();
    expect($detail['wa_compose']['buttons'])->not->toBe([]);

    // El editor manda lo que recibió: no se vuelve «propio» (seguiría con otro nombre en Meta).
    $this->actingAs($this->owner)->patchJson("{$this->url}/{$installed['id']}", ['body_text' => $detail['body_text'], 'wa_compose' => $detail['wa_compose']])->assertOk();
    expect(($this->in)(fn () => Template::query()->findOrFail(substr($installed['id'], 4))->wa_compose))->toBeNull();

    // Un cambio en el pie sí queda guardado.
    $changed = ['footer' => 'Te esperamos', 'buttons' => $detail['wa_compose']['buttons']];
    $saved = $this->actingAs($this->owner)->patchJson("{$this->url}/{$installed['id']}", ['wa_compose' => $changed])->assertOk()->json();
    expect($saved['wa_compose']['footer'])->toBe('Te esperamos');
});
