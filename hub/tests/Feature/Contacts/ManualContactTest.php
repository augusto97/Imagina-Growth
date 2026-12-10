<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;

/*
 * Agregar una persona a mano (K1, modulos.md M03): nombre, WhatsApp y correo, y el permiso de promociones por canal con
 * cómo lo dio. Si ya existe, se une con esa persona; sin permiso no se marca consentimiento.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    $this->owner = $this->userWith2fa(['name' => 'Dueña']);
    $this->ws = $this->workspaceFor($this->owner, 'Clínica Sonrisa');
    $this->api = "/api/w/{$this->ws->publicId()}";
});

function manualContact($test, string $publicId): Contact
{
    return app(CurrentWorkspace::class)->run($test->ws, fn () => Contact::findByPublicId($publicId));
}

it('crea la persona con su WhatsApp en E.164, el origen «manual» y el permiso con su prueba', function () {
    $res = $this->actingAs($this->owner)->postJson("{$this->api}/contacts", [
        'name' => '  Ana María   Gómez ', 'phone' => '300 123 4567', 'email' => 'Ana@Correo.co',
        'permissions' => [['channel' => 'whatsapp', 'how' => 'in_person', 'note' => 'Lo firmó en recepción']],
    ])->assertCreated()->assertJson(['created' => true, 'name' => 'Ana María Gómez', 'consents' => ['whatsapp'], 'skipped' => []]);

    $contact = manualContact($this, $res->json('id'));
    expect($contact->phone)->toBe('+573001234567')
        ->and($contact->email)->toBe('ana@correo.co')
        ->and($contact->first_name)->toBe('Ana María')
        ->and($contact->last_name)->toBe('Gómez')
        ->and($contact->first_source)->toMatchArray(['channel' => 'manual', 'via' => 'team', 'by' => 'usr_'.$this->owner->id]);

    $consent = DB::table('contact_consents')->where('contact_id', $contact->id)->get();
    expect($consent)->toHaveCount(1)
        ->and($consent[0]->channel)->toBe('whatsapp')
        ->and($consent[0]->status)->toBe('granted')
        ->and($consent[0]->source)->toBe('manual');
    $event = DB::table('consent_events')->where('contact_id', $contact->id)->first();
    expect(json_decode((string) $event->evidence, true))->toMatchArray(['how' => 'in_person', 'note' => 'Lo firmó en recepción', 'user_id' => (string) $this->owner->id]);
    expect(DB::table('audit_logs')->where('workspace_id', $this->ws->id)->where('action', 'contact.created_manually')->count())->toBe(1);
});

it('sin permiso no marca consentimiento y no consiente un canal sin su dirección', function () {
    $res = $this->actingAs($this->owner)->postJson("{$this->api}/contacts", [
        'name' => 'Pedro', 'phone' => '+57 310 555 0000',
        'permissions' => [['channel' => 'email', 'how' => 'written']],
    ])->assertCreated()->assertJson(['consents' => [], 'skipped' => ['email']]);

    $contact = manualContact($this, $res->json('id'));
    expect(DB::table('contact_consents')->where('contact_id', $contact->id)->count())->toBe(0)
        ->and($contact->first_name)->toBe('Pedro')
        ->and($contact->last_name)->toBeNull();
});

it('si ya existe alguien con ese WhatsApp se une con esa persona y no la duplica', function () {
    $existing = $this->actingAs($this->owner)->postJson("{$this->api}/contacts", ['name' => 'Ana', 'phone' => '+57 300 123 4567'])->assertCreated()->json('id');

    $this->actingAs($this->owner)->postJson("{$this->api}/contacts", ['name' => 'Otra Persona', 'phone' => '3001234567', 'email' => 'ana@correo.co'])
        ->assertOk()->assertJson(['created' => false, 'id' => $existing, 'name' => 'Ana Persona']); // el nombre de pila se queda; solo llena lo que faltaba

    expect(app(CurrentWorkspace::class)->run($this->ws, fn () => Contact::query()->count()))->toBe(1)
        ->and(manualContact($this, $existing)->email)->toBe('ana@correo.co');
    expect(DB::table('audit_logs')->where('workspace_id', $this->ws->id)->where('action', 'contact.added_manually_existing')->count())->toBe(1);
});

it('pide WhatsApp o correo, un WhatsApp válido y un permiso con su forma', function () {
    $this->actingAs($this->owner)->postJson("{$this->api}/contacts", ['name' => 'Sin datos'])
        ->assertUnprocessable()->assertJsonValidationErrors(['phone', 'email']);
    $this->actingAs($this->owner)->postJson("{$this->api}/contacts", ['name' => 'Mal', 'phone' => '12'])
        ->assertUnprocessable()->assertJsonValidationErrors(['phone']);
    $this->actingAs($this->owner)->postJson("{$this->api}/contacts", ['name' => 'Ana', 'phone' => '3001234567', 'permissions' => [['channel' => 'whatsapp', 'how' => 'adivinado']]])
        ->assertUnprocessable()->assertJsonValidationErrors(['permissions.0.how']);
});

it('el agente agrega personas, las ve después y no recibe los datos de alguien que ya existía', function () {
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent, true);
    $existing = $this->actingAs($this->owner)->postJson("{$this->api}/contacts", ['name' => 'Rosa', 'email' => 'rosa@correo.co'])->assertCreated()->json('id');

    $new = $this->actingAs($agent)->postJson("{$this->api}/contacts", ['name' => 'Luis Pérez', 'phone' => '3205550101',
        'permissions' => [['channel' => 'whatsapp', 'how' => 'phone_call']]])->assertCreated();
    // Un agente no puede dar por otorgado el permiso de alguien que ya existía, pero sí el de quien acaba de agregar.
    expect($new->json('consents'))->toBe(['whatsapp']);
    $this->actingAs($agent)->getJson("{$this->api}/contacts/{$new->json('id')}")->assertOk();

    $same = $this->actingAs($agent)->postJson("{$this->api}/contacts", ['name' => 'Otra', 'email' => 'rosa@correo.co',
        'permissions' => [['channel' => 'email', 'how' => 'written']]])->assertOk();
    expect($same->json())->toMatchArray(['id' => $existing, 'name' => 'Otra', 'email' => null, 'phone' => null, 'created' => false, 'consents' => [], 'skipped' => ['email']]);
    $this->actingAs($agent)->getJson("{$this->api}/contacts/{$existing}")->assertNotFound();
});

it('quien solo mira no agrega personas', function () {
    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer, true);
    $this->actingAs($viewer)->postJson("{$this->api}/contacts", ['name' => 'Ana', 'phone' => '3001234567'])->assertForbidden();
});
