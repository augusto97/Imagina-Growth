<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Calls\Support\CallingAccount;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Messaging\Support\WaTemplateText;
use App\Domain\Templates\Contracts\TemplateRenderer;
use App\Domain\Templates\Data\RenderContext;
use App\Domain\Templates\Models\Template;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

/*
 * Llamadas de WhatsApp en el editor de una sola pantalla (0.36.0, docs/diseno/llamadas-whatsapp.md §3.2): el botón
 * «Llamar por WhatsApp» y «Pedir permiso para llamar» con las mismas reglas que Las de Meta (WaTemplateBuilder) y solo con
 * el interruptor encendido y un número oficial que recibe llamadas (CallingAccount). Con WhatsApp no oficial no salen.
 */

beforeEach(function () {
    config(['igr-messaging.meta.graph_url' => 'https://graph.test', 'igr-messaging.links_url' => 'https://go.test', 'igr-messaging.meta.calls.enabled' => true]);
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner, 'Pinturas La 14');
    $this->ws->forceFill(['country' => 'CO'])->save();
    $this->url = "/api/w/{$this->ws->publicId()}/templates";
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
});

function composeCallsAccount($test, string $provider = 'meta_cloud', bool $calls = true): ChannelAccount
{
    return ($test->in)(function () use ($test, $provider, $calls) {
        $account = ChannelAccount::query()->create([
            'workspace_id' => $test->ws->id, 'channel' => 'whatsapp', 'provider' => $provider, 'display_name' => 'WhatsApp',
            'status' => 'active', 'quality_rating' => 'GREEN', 'is_default' => true, 'external_id' => '1111', 'identity' => '+57 300 0000000',
            'config' => ['waba_id' => '2222', 'phone_number_id' => '1111', 'access_token' => 'EAAB-token-de-prueba'],
        ]);
        if ($calls) {
            CallingAccount::remember($account, ['enabled' => true]);
        }

        return $account;
    });
}

function composeCallsDraft($test, array $compose, array $overrides = []): TestResponse
{
    return $test->actingAs($test->owner)->postJson($test->url, $overrides + [
        'channel' => 'whatsapp', 'name' => 'Llámanos', 'category' => 'marketing',
        'body_text' => 'Hola {{ contacto.nombre }}, si tienes dudas sobre tu pintura te ayudamos por aquí.',
        'wa_compose' => $compose,
    ]);
}

/** @return list<array<string, mixed>> los componentes que llegaron a Meta */
function composeCallsSent(): array
{
    $request = collect(Http::recorded()->all())->first(fn ($p) => str_contains($p[0]->url(), 'message_templates'));

    return $request === null ? [] : $request[0]->data()['components'];
}

it('ofrece el botón y el permiso solo con el interruptor y un número oficial que recibe llamadas', function () {
    $id = composeCallsDraft($this, ['footer' => null, 'buttons' => []])->assertCreated()->json('id');
    $calls = fn () => $this->actingAs($this->owner)->getJson("{$this->url}/{$id}")->json('wa_numbers.calls');
    expect($calls())->toBeFalse();

    $account = composeCallsAccount($this, calls: false);
    expect($calls())->toBeFalse();
    ($this->in)(fn () => CallingAccount::remember($account, ['enabled' => true]));
    expect($calls())->toBeTrue();
    config(['igr-messaging.meta.calls.enabled' => false]);
    expect($calls())->toBeFalse();
});

it('guarda el botón «Llamar por WhatsApp» y lo envía a Meta con sus días', function () {
    composeCallsAccount($this);
    Http::fake(['graph.test/*/2222/message_templates*' => Http::response(['id' => '999', 'status' => 'PENDING', 'category' => 'MARKETING'])]);
    $draft = composeCallsDraft($this, ['footer' => 'Pinturas La 14', 'buttons' => [
        ['type' => 'URL', 'text' => 'Ver la tienda', 'url' => 'https://tienda.co'],
        ['type' => 'VOICE_CALL', 'text' => 'Llámanos', 'ttl_days' => 7],
    ]])->assertCreated()->json();
    expect($draft['wa_compose']['buttons'][1])->toBe(['type' => 'VOICE_CALL', 'text' => 'Llámanos', 'ttl_days' => 7])
        ->and($draft['wa_compose']['call_permission'])->toBeFalse();

    $res = $this->actingAs($this->owner)->postJson("{$this->url}/{$draft['id']}/whatsapp/submit")->assertOk();
    expect($res->json('whatsapp_submission.status'))->toBe('submitted');
    $buttons = collect(composeCallsSent())->firstWhere('type', 'BUTTONS')['buttons'];
    expect($buttons[1])->toBe(['type' => 'voice_call', 'text' => 'Llámanos', 'ttl_minutes' => 10080])
        ->and($buttons[0]['type'])->toBe('URL');

    // Sin días elegidos va sin `ttl_minutes` (Meta usa los suyos).
    $plain = composeCallsDraft($this, ['buttons' => [['type' => 'VOICE_CALL', 'text' => 'Llámanos']]], ['name' => 'Sin días'])->assertCreated()->json('id');
    Http::fake(['graph.test/*/2222/message_templates*' => Http::response(['id' => '1000', 'status' => 'PENDING', 'category' => 'MARKETING'])]);
    $this->actingAs($this->owner)->postJson("{$this->url}/{$plain}/whatsapp/submit")->assertOk();
    expect(collect(composeCallsSent())->firstWhere('type', 'BUTTONS')['buttons'])->toBe([['type' => 'voice_call', 'text' => 'Llámanos']]);
});

it('pide permiso para llamar: Meta pone su botón y no van otros', function () {
    composeCallsAccount($this);
    Http::fake(['graph.test/*/2222/message_templates*' => Http::response(['id' => '999', 'status' => 'PENDING', 'category' => 'UTILITY'])]);
    $draft = composeCallsDraft($this, ['footer' => 'Pinturas La 14', 'call_permission' => true], ['category' => 'utility'])->assertCreated()->json();
    expect($draft['wa_compose']['call_permission'])->toBeTrue()->and($draft['wa_compose']['buttons'])->toBe([]);

    $this->actingAs($this->owner)->postJson("{$this->url}/{$draft['id']}/whatsapp/submit")->assertOk()->assertJsonPath('whatsapp_submission.status', 'submitted');
    $types = array_map(fn (array $c) => $c['type'], composeCallsSent());
    expect($types)->toBe(['BODY', 'FOOTER', 'call_permission_request']);

    composeCallsDraft($this, ['call_permission' => true, 'buttons' => [['type' => 'QUICK_REPLY', 'text' => 'Sí']]], ['name' => 'Con botones'])
        ->assertUnprocessable()->assertJsonValidationErrors('wa_compose.buttons');
});

it('aplica las reglas de Meta del botón de llamar al guardar', function () {
    composeCallsAccount($this);
    $two = [['type' => 'VOICE_CALL', 'text' => 'Llamar'], ['type' => 'VOICE_CALL', 'text' => 'Otra vez']];
    composeCallsDraft($this, ['buttons' => $two])->assertUnprocessable()->assertJsonValidationErrors('wa_compose.buttons');
    composeCallsDraft($this, ['buttons' => [['type' => 'VOICE_CALL', 'text' => str_repeat('a', 21)]]])->assertUnprocessable()->assertJsonValidationErrors('wa_compose.buttons');
    composeCallsDraft($this, ['buttons' => [['type' => 'VOICE_CALL', 'text' => 'Llamar', 'ttl_days' => 31]]])->assertUnprocessable()->assertJsonValidationErrors('wa_compose.buttons.0.ttl_days');
    composeCallsDraft($this, ['buttons' => [['type' => 'PHONE_NUMBER', 'text' => 'Llamar']]])->assertUnprocessable()->assertJsonValidationErrors('wa_compose.buttons.0.type');
});

it('sin las llamadas activas o con el interruptor apagado no deja agregarlos, con el motivo en palabras', function () {
    $account = composeCallsAccount($this, calls: false);
    $voice = ['buttons' => [['type' => 'VOICE_CALL', 'text' => 'Llámanos']]];
    $res = composeCallsDraft($this, $voice)->assertUnprocessable()->assertJsonValidationErrors('wa_compose.buttons');
    expect($res->json('errors')['wa_compose.buttons'][0])->toContain('activa las llamadas de WhatsApp');
    composeCallsDraft($this, ['call_permission' => true])->assertUnprocessable()->assertJsonValidationErrors('wa_compose.call_permission');

    ($this->in)(fn () => CallingAccount::remember($account, ['enabled' => true]));
    config(['igr-messaging.meta.calls.enabled' => false]);
    composeCallsDraft($this, $voice)->assertUnprocessable()->assertJsonValidationErrors('wa_compose.buttons');
    // Sin nada de llamadas, todo sigue igual.
    composeCallsDraft($this, ['buttons' => [['type' => 'QUICK_REPLY', 'text' => 'Sí']]])->assertCreated();
});

it('si las llamadas se apagan después, se puede editar el texto pero no se envía a Meta hasta quitarlo', function () {
    $account = composeCallsAccount($this);
    $draft = composeCallsDraft($this, ['buttons' => [['type' => 'VOICE_CALL', 'text' => 'Llámanos', 'ttl_days' => 3]]])->assertCreated()->json();
    ($this->in)(fn () => CallingAccount::remember($account, ['enabled' => false]));
    Http::fake();

    // El editor manda lo que tenía: el botón se puede dejar mientras se cambia el texto, pero no agregar otro permiso.
    $this->actingAs($this->owner)->patchJson("{$this->url}/{$draft['id']}", ['body_text' => 'Hola {{ contacto.nombre }}, ¿te ayudamos con tu pintura?', 'wa_compose' => $draft['wa_compose']])->assertOk();
    $this->actingAs($this->owner)->patchJson("{$this->url}/{$draft['id']}", ['wa_compose' => ['call_permission' => true, 'buttons' => []]])
        ->assertUnprocessable()->assertJsonValidationErrors('wa_compose.call_permission');

    $res = $this->actingAs($this->owner)->postJson("{$this->url}/{$draft['id']}/whatsapp/submit")->assertUnprocessable()->assertJsonValidationErrors('wa_compose');
    expect($res->json('errors.wa_compose.0'))->toBe('Activa las llamadas de WhatsApp en este número para usar el botón de llamar o pedir permiso para llamar.');
    Http::assertNothingSent();

    // Quitándolo, sale.
    Http::fake(['graph.test/*/2222/message_templates*' => Http::response(['id' => '999', 'status' => 'PENDING', 'category' => 'MARKETING'])]);
    $this->actingAs($this->owner)->patchJson("{$this->url}/{$draft['id']}", ['wa_compose' => ['footer' => null, 'buttons' => []]])->assertOk();
    $this->actingAs($this->owner)->postJson("{$this->url}/{$draft['id']}/whatsapp/submit")->assertOk()->assertJsonPath('whatsapp_submission.status', 'submitted');
});

it('con WhatsApp no oficial no se ofrece y el texto no promete una llamada', function () {
    composeCallsAccount($this, 'imagina_whats', calls: false);
    $id = composeCallsDraft($this, ['buttons' => []])->assertCreated()->json('id');
    expect($this->actingAs($this->owner)->getJson("{$this->url}/{$id}")->json('wa_numbers'))->toBe(['official' => false, 'text_only' => true, 'calls' => false]);
    composeCallsDraft($this, ['buttons' => [['type' => 'VOICE_CALL', 'text' => 'Llámanos']]])->assertUnprocessable()->assertJsonValidationErrors('wa_compose.buttons');

    // Una que ya lo traía (escrita cuando había un número oficial) queda lista sin el botón ni el permiso.
    ($this->in)(fn () => Template::findByPublicId($id)->forceFill(['wa_compose' => ['footer' => 'Pinturas La 14', 'buttons' => [['type' => 'VOICE_CALL', 'text' => 'Llámanos']]]])->save());
    Http::fake();
    $res = $this->actingAs($this->owner)->postJson("{$this->url}/{$id}/whatsapp/submit")->assertOk();
    expect($res->json('whatsapp_submission.status'))->toBe('text_only')
        ->and($res->json('whatsapp_submission.message'))->toContain('sin el botón de llamar');
    Http::assertNothingSent();
    $model = ($this->in)(fn () => Template::findByPublicId($id));
    $contact = ($this->in)(fn () => Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Marta']));
    $text = ($this->in)(fn () => app(TemplateRenderer::class)->render($model->id, new RenderContext($this->ws, $contact, [])))->text;
    expect($text)->toStartWith('Hola Marta')->toEndWith('Pinturas La 14')->not->toContain('Llám');

    // Una plantilla aprobada de Meta con el botón o el permiso, por un número sin plantillas: el texto no los promete.
    $wa = new WaTemplate(['name' => 'llamanos', 'language' => 'es', 'category' => 'MARKETING', 'status' => 'APPROVED', 'components' => [
        ['type' => 'BODY', 'text' => 'Hola {{1}}, estamos para ayudarte.'],
        ['type' => 'call_permission_request'],
        ['type' => 'BUTTONS', 'buttons' => [['type' => 'voice_call', 'text' => 'Llamar por WhatsApp', 'ttl_minutes' => 10080], ['type' => 'QUICK_REPLY', 'text' => 'Más tarde']]],
    ]]);
    $degraded = WaTemplateText::degrade($wa, [['type' => 'body', 'parameters' => [['type' => 'text', 'text' => 'Marta']]]]);
    expect($degraded['text'])->toContain('Hola Marta, estamos para ayudarte.')->toContain('Más tarde')->not->toContain('Llamar')
        ->and($degraded['dropped'])->toBe(['call_permission', 'voice_call']);
});

it('la IA solo escribe el texto: «Crear con IA» nunca trae el botón de llamar ni el permiso', function () {
    composeCallsAccount($this);
    $ai = FakeAiGateway::install()->replyJson(['body' => 'Hola {{1}}, ¿quieres que te llamemos para asesorarte?', 'variables' => [
        ['index' => 1, 'meaning' => 'nombre', 'example' => 'Laura', 'source' => '{{ contacto.nombre }}'],
    ]]);
    $res = $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/copilot/content/whatsapp", ['goal' => 'Ofrecer una llamada de asesoría', 'with_sources' => true])->assertOk();
    expect(array_keys($res->json()))->not->toContain('buttons')->not->toContain('wa_compose')->not->toContain('call_permission')
        ->and(json_encode($ai->requests[0]['request']->outputSchema))->not->toContain('voice_call')->not->toContain('call_permission');
});
