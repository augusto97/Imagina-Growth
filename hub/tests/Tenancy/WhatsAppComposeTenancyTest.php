<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/*
 * El WhatsApp en una sola pantalla (0.28.0, M2 y M9; hub/CLAUDE.md §4): enviar a Meta, la prueba por WhatsApp y la
 * vista previa con un cliente real solo ven las plantillas y los contactos del propio espacio de trabajo.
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
