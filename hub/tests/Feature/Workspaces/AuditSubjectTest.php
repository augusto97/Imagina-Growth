<?php

use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Flows\Models\Flow;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Segments\Models\Segment;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/*
 * El registro de actividad dice qué se tocó (0.84.0, P19): «Publicó una automatización» no decía cuál, y «Nombre: C*******»
 * tampoco. Una cosa del negocio sale con su nombre de hoy y su enlace; una persona del equipo, con su nombre; un cliente, solo con
 * el enlace a su ficha. Y ningún valor interno («Origen: calendar») sale tal cual.
 */

beforeEach(function () {
    $this->owner = $this->userWith2fa(['name' => 'Laura Dueña']);
    $this->ws = $this->workspaceFor($this->owner);
    $this->url = "/api/w/{$this->ws->publicId()}/audit-logs";
    $this->make = fn (Closure $fn): Model => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->flow = ($this->make)(fn () => Flow::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Carrito abandonado', 'status' => 'active', 'trigger' => ['type' => 'manual']]));
    $this->log = fn (string $action, ?Model $subject, array $changes = []) => app(RecordAuditLog::class)->handle($action, $subject, $changes, $this->ws->id, $this->ws->account_id, $this->owner->id);
    $this->entry = fn (string $action): array => collect($this->actingAs($this->owner)->getJson($this->url)->assertOk()->json('data'))->firstWhere('action', $action);
});

it('dice cuál automatización, con su nombre de hoy y su enlace', function () {
    ($this->log)('flow.published', $this->flow, ['version' => 2, 'name' => 'Carrito abandonado']);
    $this->flow->forceFill(['name' => 'Carrito, segundo aviso'])->save();

    $entry = ($this->entry)('flow.published');
    expect($entry['subject'])->toBe(['name' => 'Carrito, segundo aviso', 'path' => 'flujos/'.$this->flow->publicId(), 'kind' => 'thing'])
        // El nombre no se repite abajo.
        ->and($entry['details'])->toBe([['label' => 'Versión', 'value' => '2']]);
});

it('de lo que ya se borró queda el nombre que tenía, sin enlace', function () {
    ($this->log)('flow.deleted', $this->flow, ['name' => 'Carrito abandonado']);
    $this->flow->delete();
    $segment = ($this->make)(fn () => Segment::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Compraron en mayo', 'kind' => 'dynamic', 'definition' => []]));
    ($this->log)('segment.deleted', $segment);
    DB::table('audit_logs')->where('action', 'segment.deleted')->update(['changes' => null]);
    $segment->delete();

    expect(($this->entry)('flow.deleted')['subject'])->toBe(['name' => 'Carrito abandonado', 'path' => null, 'kind' => 'thing'])
        // Un grupo borrado se guarda: su nombre sale aunque la entrada sea de antes.
        ->and(($this->entry)('segment.deleted')['subject'])->toBe(['name' => 'Compraron en mayo', 'path' => null, 'kind' => 'thing']);
});

it('de un cliente no dice el nombre: solo abre su ficha', function () {
    $contact = ($this->make)(fn () => Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Marcela', 'last_name' => 'Restrepo']));
    ($this->log)('contact.updated', $contact, ['name' => 'Marcela Restrepo', 'fields' => ['first_name']]);

    $entry = ($this->entry)('contact.updated');
    expect($entry['subject'])->toBe(['name' => null, 'path' => 'contactos/'.$contact->publicId(), 'kind' => 'client'])
        ->and(json_encode($entry))->not->toContain('Marcela')
        ->and((string) DB::table('audit_logs')->where('action', 'contact.updated')->value('changes'))->not->toContain('Marcela');

    // Si el contacto ya no está, no hay ficha que abrir.
    $contact->delete();
    expect(($this->entry)('contact.updated')['subject'])->toBeNull();
});

it('de alguien del equipo dice quién es', function () {
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $agent->forceFill(['name' => 'Andrés Asesor'])->save();
    $this->actingAs($this->owner)->patchJson("/api/w/{$this->ws->publicId()}/members/{$agent->publicId()}", ['role' => 'admin'])->assertOk();

    expect(($this->entry)('member.role_changed')['subject'])->toBe(['name' => 'Andrés Asesor', 'path' => 'equipo', 'kind' => 'team']);
});

it('un cambio de nombre se lee: lo que se llama algo del negocio no se tapa', function () {
    ($this->log)('flow.published', $this->flow, ['before' => ['name' => 'Carrito'], 'after' => ['name' => 'Carrito abandonado', 'email' => 'ana@cafe.co']]);

    $stored = (string) DB::table('audit_logs')->where('action', 'flow.published')->value('changes');
    expect($stored)->toContain('Carrito abandonado')->not->toContain('ana@cafe.co')
        ->and(collect(($this->entry)('flow.published')['changes'])->firstWhere('field', 'name'))->toBe(['field' => 'name', 'label' => 'Nombre', 'before' => 'Carrito', 'after' => 'Carrito abandonado']);
});

it('ningún valor interno sale tal cual: con palabras, o no sale', function () {
    $campaign = ($this->make)(fn () => Campaign::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Amor y Amistad', 'channel' => 'whatsapp', 'status' => 'draft']));
    ($this->log)('campaign.created', $campaign, ['name' => 'Amor y Amistad', 'channel' => 'whatsapp', 'source' => 'calendar', 'moment' => 'amor_amistad_co']);
    ($this->log)('loyalty.storefront_saved', null, ['launcher' => true, 'position' => 'left']);
    ($this->log)('loyalty.adjusted', null, ['reason' => 'cortesía', 'kind' => 'algo_interno_nuevo']);

    expect(collect(($this->entry)('campaign.created')['details'])->pluck('value', 'label')->all())->toBe(['Canal' => 'WhatsApp', 'Origen' => 'El calendario de fechas'])
        ->and(collect(($this->entry)('loyalty.storefront_saved')['details'])->pluck('value', 'label')->all())->toMatchArray(['Posición' => 'A la izquierda'])
        // Lo que escribió una persona sí se muestra.
        ->and(collect(($this->entry)('loyalty.adjusted')['details'])->pluck('value', 'label')->all())->toBe(['Motivo' => 'cortesía']);
});

it('lo que se cambió se lee: los campos con su nombre, los precios con miles y la zona horaria por su ciudad', function () {
    ($this->log)('booking_service.updated', null, ['fields' => ['name', 'price', 'buffer_after_secret']]);
    ($this->log)('workspace.updated', null, ['before' => ['timezone' => 'America/Bogota', 'price' => 80000], 'after' => ['timezone' => 'America/Mexico_City', 'price' => 95000]]);
    ($this->log)('contact.updated', null, ['fields' => ['algo_interno']]);

    expect(($this->entry)('booking_service.updated')['details'])->toBe([['label' => 'Campos', 'value' => 'Nombre, Precio']])
        ->and(($this->entry)('contact.updated')['details'])->toBe([])
        ->and(collect(($this->entry)('workspace.updated')['changes'])->mapWithKeys(fn ($c) => [$c['field'] => [$c['before'], $c['after']]])->all())
        ->toBe(['timezone' => ['Bogota', 'Mexico City'], 'price' => ['80.000', '95.000']]);
});

it('un equipo borrado dice cuál era', function () {
    $team = ($this->make)(fn () => InboxTeam::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Ventas', 'member_ids' => []]));
    $this->actingAs($this->owner)->deleteJson("/api/w/{$this->ws->publicId()}/inbox/teams/{$team->publicId()}")->assertOk();

    expect(($this->entry)('inbox.team_deleted')['subject'])->toBe(['name' => 'Ventas', 'path' => null, 'kind' => 'thing'])
        ->and(($this->entry)('inbox.team_deleted')['details'])->toBe([]);
});

it('una página llena no pregunta por cada fila', function () {
    foreach (range(1, 20) as $i) {
        $flow = ($this->make)(fn () => Flow::query()->create(['workspace_id' => $this->ws->id, 'name' => "Automatización {$i}", 'status' => 'active', 'trigger' => ['type' => 'manual']]));
        $contact = ($this->make)(fn () => Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => "Persona {$i}"]));
        ($this->log)('flow.published', $flow);
        ($this->log)('contact.updated', $contact);
    }
    $this->actingAs($this->owner)->getJson($this->url)->assertOk();
    DB::enableQueryLog();
    $this->actingAs($this->owner)->getJson($this->url)->assertOk()->assertJsonCount(40 + 1, 'data');
    expect(count(DB::getQueryLog()))->toBeLessThan(25);
});

it('el CSV dice cuál, sin el nombre de los clientes', function () {
    $contact = ($this->make)(fn () => Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Marcela']));
    ($this->log)('flow.published', $this->flow);
    ($this->log)('contact.updated', $contact);

    $csv = $this->actingAs($this->owner)->get($this->url.'/export')->assertOk()->streamedContent();
    expect($csv)->toContain('Publicó una automatización: Carrito abandonado')->not->toContain('Marcela')->not->toContain($contact->id);
});
