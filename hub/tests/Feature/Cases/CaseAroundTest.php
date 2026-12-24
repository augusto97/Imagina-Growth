<?php

use App\Domain\Cases\CaseDesk;
use App\Domain\Cases\Support\CaseForm;
use App\Domain\Cases\Support\CaseSettings;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\AuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

require_once __DIR__.'/CaseFixtures.php';

uses(MessagingFixtures::class);

/*
 * Lo que rodea a los casos en el panel (0.91.0, docs/diseno/casos-pqr-ayuda.md §2): los ajustes, cuándo salen en el menú, «Abrir un caso» en las
 * acciones de un chat y la franja que recuerda el que está abierto. Ayudas con el prefijo `car`.
 */

beforeEach(function () {
    casSetup($this);
    $this->base = "/api/w/{$this->ws->publicId()}";
});

function carMenu($test): bool
{
    $workspaces = $test->actingAs($test->owner->fresh())->getJson('/api/me')->assertOk()->json('workspaces');

    return collect($workspaces)->firstWhere('id', $test->ws->publicId())['connections']['cases'];
}

function carStrip($test, string $chat, $as = null): array
{
    return $test->actingAs($as ?? $test->owner)->getJson("{$test->base}/inbox/conversations/{$chat}")->assertOk()->json('cases');
}

it('los ajustes muestran lo que rige hoy y se cambia solo lo que se manda', function () {
    $laura = casAgent($this);
    $team = casIn($this, fn () => InboxTeam::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Garantías', 'member_ids' => [$laura->id], 'method' => 'round_robin']));
    $get = fn () => $this->actingAs($this->owner)->getJson("{$this->base}/cases/settings")->assertOk()->json();
    expect($get())->toMatchArray(['country' => 'CO', 'legal' => 15, 'limits' => ['days' => 60, 'steps' => 8, 'step' => 80]])
        ->and($get()['settings'])->toMatchArray(['owner' => null, 'team' => null, 'quiet' => true, 'menu' => false])
        ->and($get()['settings']['kinds']['claim'])->toBe(['on' => true, 'days' => 15])->and($get()['settings']['steps']['return'])->toHaveCount(3)
        ->and($get()['settings'])->not->toHaveKey('template');

    $saved = $this->patchJson("{$this->base}/cases/settings", ['kinds' => ['claim' => ['days' => 5], 'suggestion' => ['on' => false]], 'owner' => $laura->publicId(), 'team' => $team->publicId(),
        'steps' => ['return' => ['Recibirlo ', 'Devolver el dinero']], 'quiet' => false])->assertOk()->json('settings');
    expect($saved['kinds']['claim'])->toBe(['on' => true, 'days' => 5])->and($saved['kinds']['suggestion'])->toBe(['on' => false, 'days' => 15])->and($saved['kinds']['warranty'])->toBe(['on' => true, 'days' => 15])
        ->and($saved['owner'])->toBe(['id' => $laura->publicId(), 'name' => $laura->name, 'here' => true])->and($saved['team'])->toBe(['id' => $team->publicId(), 'name' => 'Garantías'])
        ->and($saved['steps']['return'])->toBe(['Recibirlo', 'Devolver el dinero'])->and($saved['steps']['warranty'])->toHaveCount(4)->and($saved['quiet'])->toBeFalse();
    // Por dentro va el ID interno, que es el que lee quien reparte.
    $this->ws->refresh();
    expect(casOpen($this)->owner_id)->toBe($laura->id);
    expect(CaseSettings::for(Workspace::query()->findOrFail($this->ws->id))['owner'])->toBe($laura->id)
        ->and(AuditLog::query()->where('action', 'support_case.settings_updated')->sole()->changes['fields'])->toBe(['kinds', 'owner', 'team', 'steps', 'quiet']);

    // Quien ya no atiende sigue a la vista, para cambiarlo.
    DB::table('workspace_user')->where('user_id', $laura->id)->delete();
    expect($this->getJson("{$this->base}/cases/settings")->json('settings.owner'))->toBe(['id' => $laura->publicId(), 'name' => $laura->name, 'here' => false]);
    $this->patchJson("{$this->base}/cases/settings", ['owner' => null])->assertOk()->assertJsonPath('settings.owner', null);
});

it('los ajustes no dejan el negocio sin ningún tipo, ni con un plazo imposible, ni con alguien de afuera', function () {
    $stranger = $this->userWith2fa();
    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer, true);
    $this->actingAs($this->owner);
    $patch = fn (array $body) => $this->patchJson("{$this->base}/cases/settings", $body)->assertUnprocessable();
    $patch(['kinds' => array_fill_keys(['request', 'complaint', 'claim', 'return', 'warranty', 'suggestion'], ['on' => false])])->assertJsonValidationErrors(['kinds' => 'Deja al menos un tipo']);
    $patch(['kinds' => ['claim' => ['days' => 0]]])->assertJsonValidationErrors('kinds.claim.days');
    $patch(['kinds' => ['claim' => ['days' => 61]]])->assertJsonValidationErrors('kinds.claim.days');
    $patch(['kinds' => ['otro' => ['on' => true]]]);
    $patch(['owner' => $stranger->publicId()])->assertJsonValidationErrors('owner');
    $patch(['owner' => $viewer->publicId()])->assertJsonValidationErrors(['owner' => 'atienda']);
    $patch(['team' => PrefixedId::encode(InboxTeam::ID_PREFIX, (string) Str::ulid())])->assertJsonValidationErrors('team');
    $patch(['steps' => ['return' => array_fill(0, 9, 'Un paso')]])->assertJsonValidationErrors('steps.return');
    $patch(['steps' => ['return' => ['   ']]])->assertJsonValidationErrors('steps.return.0');
    expect(CaseSettings::for($this->ws->refresh()))->toEqual(CaseSettings::defaults($this->ws));
    $this->actingAs(casAgent($this))->getJson("{$this->base}/cases/settings")->assertForbidden();
    $this->patchJson("{$this->base}/cases/settings", ['quiet' => false])->assertForbidden();
});

it('«Casos» sale en el menú con el primero, con el formulario prendido, si el agente los abre o si lo piden en los ajustes', function () {
    // `alone`: ya sale sin pedirlo, así que los ajustes no lo preguntan.
    $alone = fn (): bool => $this->actingAs($this->owner)->getJson("{$this->base}/cases/settings")->assertOk()->json('alone');
    expect(carMenu($this))->toBeFalse()->and($alone())->toBeFalse();
    $this->patchJson("{$this->base}/cases/settings", ['menu' => true])->assertOk()->assertJsonPath('alone', false);
    expect(carMenu($this))->toBeTrue();
    $this->patchJson("{$this->base}/cases/settings", ['menu' => false])->assertOk();
    expect(carMenu($this))->toBeFalse();
    CaseForm::save($this->ws->refresh(), ['on' => true]);
    expect(carMenu($this))->toBeTrue()->and($alone())->toBeTrue();
    CaseForm::save($this->ws->refresh(), ['on' => false]);
    expect($alone())->toBeFalse();
    // El agente que los abre (0.93.0): el dueño ve a dónde le van a llegar antes del primero. Apagado, se va.
    foreach (['customer' => true, 'team' => true, 'off' => false] as $mode => $shown) {
        $this->actingAs($this->owner)->putJson("{$this->base}/agent/permissions/open_case", ['mode' => $mode])->assertOk();
        expect(carMenu($this))->toBe($shown, $mode)->and($alone())->toBe($shown, $mode);
    }
    $case = casOpen($this);
    expect(carMenu($this))->toBeTrue()->and($alone())->toBeTrue();
    // Anularlo no lo esconde: alguien lo va a buscar ahí.
    casDo($this, fn (CaseDesk $d) => $d->cancel($case, 'Repetido', false, $this->owner->id));
    expect(carMenu($this))->toBeTrue();
});

it('«Abrir un caso» está entre las acciones de cualquier chat, también si ya no se le puede escribir por ahí', function () {
    $chat = casChat($this);
    $case = fn (): ?array => collect($this->actingAs($this->owner)->getJson("{$this->base}/inbox/conversations/{$chat->publicId()}/actions")->assertOk()->json('actions'))->firstWhere('key', 'case');
    expect($case())->toBe(['key' => 'case', 'available' => true, 'reason' => null]);
    casIn($this, fn () => $chat->forceFill(['window_expires_at' => now()->subDay()])->save());
    expect($case()['available'])->toBeTrue();
});

it('el chat lleva a la vista el caso abierto, el que se vence antes primero, y no pregunta de más si no hay ninguno', function () {
    $chat = casChat($this);
    expect(carStrip($this, $chat->publicId()))->toBe([]);
    $late = casOpen($this, ['kind' => 'claim']);
    casSettings($this, ['kinds' => ['complaint' => ['days' => 2]]]);
    $first = casOpen($this, ['kind' => 'complaint', 'chat' => $chat]);
    casOpen($this, ['contact' => casPerson($this, 'Luz')]);
    $strip = carStrip($this, $chat->publicId());
    expect(array_column($strip, 'number'))->toBe([$first->number, $late->number])
        ->and($strip[0])->toMatchArray(['id' => $first->publicId(), 'status' => 'received', 'due_on' => '2027-01-06', 'reopen_until' => null]);

    casDo($this, fn (CaseDesk $d) => $d->cancel($late, 'Repetido', false, $this->owner->id));
    casDo($this, fn (CaseDesk $d) => $d->resolve($first, 'Te devolvimos el valor.', [], false, $this->owner->id));
    expect(carStrip($this, $chat->publicId()))->toBe([], 'resuelto, y no ha vuelto a escribir');
});

it('si vuelve a escribir después de la respuesta, el chat recuerda que ese caso se puede volver a abrir, por siete días', function () {
    $chat = casChat($this);
    $case = casOpen($this, ['chat' => $chat]);
    casDo($this, fn (CaseDesk $d) => $d->resolve($case, 'Te devolvimos el valor.', [], false, $this->owner->id));
    $this->travelTo(now()->addDays(2));
    casIn($this, fn () => $chat->forceFill(['last_inbound_at' => now()])->save());
    $strip = carStrip($this, $chat->publicId());
    expect($strip)->toHaveCount(1)->and($strip[0])->toMatchArray(['number' => $case->number, 'status' => 'resolved', 'reopen_until' => '2027-01-11']);
    $this->travelTo(now()->addDays(6));
    expect(carStrip($this, $chat->publicId()))->toBe([]);
});

it('del caso que lleva otra persona, el chat solo dice que existe; a quien solo nombraron, nada', function () {
    $agent = casAgent($this);
    $chat = casChat($this, null, null, ['assignee_id' => $agent->id]);
    casOpen($this, ['ownerId' => $this->owner->id, 'subject' => 'Tapa rota']);
    expect(carStrip($this, $chat->publicId(), $agent)[0])->toMatchArray(['id' => null, 'number' => 1001, 'status' => 'received', 'title' => '', 'contact' => null])
        ->and(carStrip($this, $chat->publicId())[0]['title'])->toBe('Tapa rota');

    $guest = casAgent($this);
    $guest->forceFill(['name' => 'Laura Gómez'])->save();
    $this->actingAs($agent)->postJson("{$this->base}/inbox/conversations/{$chat->publicId()}/notes", ['body' => '@Laura Gómez mira esto', 'mentions' => [$guest->publicId()]])->assertCreated();
    expect(carStrip($this, $chat->publicId(), $guest))->toBe([]);
});
