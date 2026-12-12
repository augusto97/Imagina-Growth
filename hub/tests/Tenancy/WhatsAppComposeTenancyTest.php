<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Calls\Support\CallingAccount;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/*
 * El WhatsApp en una sola pantalla (0.28.0, M2 y M9; hub/CLAUDE.md §4): enviar a Meta, la prueba por WhatsApp y la
 * vista previa con un cliente real solo ven las plantillas y los contactos del propio espacio de trabajo. Las llamadas
 * (0.36.0): el número con las llamadas activas de otro espacio de trabajo no ofrece ni deja usar el botón de llamar.
 */

beforeEach(function () {
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Negocio {$k}");
        $this->{$k} = compact('owner', 'ws');
    }
    $this->theirs = $this->actingAs($this->b['owner'])->postJson("/api/w/{$this->b['ws']->publicId()}/templates", [
        'channel' => 'whatsapp', 'name' => 'De ellos', 'body_text' => 'Hola {{ contacto.nombre }}, gracias por tu compra.',
    ])->assertCreated()->json('id');
    app(CurrentWorkspace::class)->run($this->b['ws'], fn () => Contact::query()->create(['workspace_id' => $this->b['ws']->id, 'first_name' => 'Secreta']));
});

it('no envía a Meta ni prueba la plantilla de otro espacio de trabajo', function () {
    Http::fake();
    $fake = FakeMessageDispatcher::install();
    $mine = "/api/w/{$this->a['ws']->publicId()}/templates/{$this->theirs}";
    $this->actingAs($this->a['owner'])->postJson("{$mine}/whatsapp/submit")->assertNotFound();
    $this->actingAs($this->a['owner'])->postJson("{$mine}/test-whatsapp", ['to' => '3001234567'])->assertNotFound();
    // Ni por la URL del otro espacio de trabajo.
    $this->actingAs($this->a['owner'])->postJson("/api/w/{$this->b['ws']->publicId()}/templates/{$this->theirs}/whatsapp/submit")->assertNotFound();
    Http::assertNothingSent();
    expect($fake->dispatched)->toBe([])->and(DB::table('wa_templates')->count())->toBe(0);
});

it('la vista previa con un cliente real nunca toma un contacto de otro espacio de trabajo', function () {
    $draft = $this->actingAs($this->a['owner'])->postJson("/api/w/{$this->a['ws']->publicId()}/templates", [
        'channel' => 'whatsapp', 'name' => 'Mía', 'body_text' => 'Hola {{ contacto.nombre }}, gracias por tu compra.',
    ])->assertCreated()->json('id');
    $res = $this->actingAs($this->a['owner'])->postJson("/api/w/{$this->a['ws']->publicId()}/templates/{$draft}/preview", ['real' => true])->assertOk();
    expect($res->json('contact'))->toBeNull()->and($res->json('text'))->not->toContain('Secreta');
});

it('el número con las llamadas activas de otro espacio de trabajo no ofrece ni deja usar el botón de llamar', function () {
    config(['igr-messaging.meta.calls.enabled' => true, 'igr-messaging.meta.graph_url' => 'https://graph.test']);
    app(CurrentWorkspace::class)->run($this->b['ws'], function () {
        $account = ChannelAccount::query()->create([
            'workspace_id' => $this->b['ws']->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'WhatsApp',
            'status' => 'active', 'quality_rating' => 'GREEN', 'is_default' => true, 'external_id' => '1111', 'identity' => '+57 300 0000000',
            'config' => ['waba_id' => '2222', 'phone_number_id' => '1111', 'access_token' => 'EAAB-token-de-prueba'],
        ]);
        CallingAccount::remember($account, ['enabled' => true]);
    });
    Http::fake();
    $url = "/api/w/{$this->a['ws']->publicId()}/templates";
    $mine = $this->actingAs($this->a['owner'])->postJson($url, ['channel' => 'whatsapp', 'name' => 'Mía', 'body_text' => 'Hola {{ contacto.nombre }}, gracias por tu compra.'])
        ->assertCreated()->json();
    expect($mine['wa_numbers']['calls'])->toBeFalse();
    $this->actingAs($this->a['owner'])->patchJson("{$url}/{$mine['id']}", ['wa_compose' => ['buttons' => [['type' => 'VOICE_CALL', 'text' => 'Llámanos']]]])
        ->assertUnprocessable()->assertJsonValidationErrors('wa_compose.buttons');
    expect($this->actingAs($this->a['owner'])->postJson("{$url}/{$mine['id']}/whatsapp/submit")->json('whatsapp_submission.status'))->toBe('not_connected');
    // Y el de ellos sí lo ofrece en su espacio de trabajo.
    expect($this->actingAs($this->b['owner'])->getJson("/api/w/{$this->b['ws']->publicId()}/templates/{$this->theirs}")->json('wa_numbers.calls'))->toBeTrue();
    Http::assertNothingSent();
});
