<?php

use App\Domain\Cases\CaseDesk;
use App\Domain\Cases\Models\SupportCase;
use App\Domain\Cases\Models\SupportCaseFile;
use App\Domain\Cases\Support\CaseLink;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Messaging\Support\MessagingFixtures;

require_once __DIR__.'/CaseFixtures.php';

uses(MessagingFixtures::class);

/*
 * Atender un caso en el panel (0.91.0, docs/diseno/casos-pqr-ayuda.md §2.4): qué pasó, para cuándo y qué falta, escribir al equipo o al cliente
 * sin confundirse, y responderlo. Ayudas con el prefijo `cpn`.
 */

beforeEach(function () {
    Storage::fake('local');
    casSetup($this);
    $this->chat = casChat($this);
});

function cpnUrl($test, ?SupportCase $case = null, string $path = ''): string
{
    return "/api/w/{$test->ws->publicId()}/cases".($case !== null ? '/'.$case->publicId() : '').$path;
}

/** Un caso abierto, como lo ve en el panel esa persona. */
function cpnShow($test, SupportCase $case, ?User $as = null): array
{
    return $test->actingAs($as ?? $test->owner)->getJson(cpnUrl($test, $case))->assertOk()->json('data');
}

function cpnDo($test, SupportCase $case, string $step, array $data = [], ?User $as = null): TestResponse
{
    return $test->actingAs($as ?? $test->owner)->post(cpnUrl($test, $case, '/'.$step), $data, ['Accept' => 'application/json']);
}

it('abre un caso con lo que pasó, su plazo, su historia y por dónde se le va a escribir', function () {
    $case = casOpen($this, ['via' => 'chat', 'chat' => $this->chat, 'subject' => 'Tapa rota', 'files' => [UploadedFile::fake()->image('caja.jpg', 20, 20)]]);
    casDo($this, fn (CaseDesk $d) => $d->note($case, 'Hablé con la bodega: hay reemplazo.', [], $this->owner->id));
    casDo($this, fn (CaseDesk $d) => $d->tell($case, 'Ya pedimos uno nuevo.', [], $this->owner->id));
    casDo($this, fn (CaseDesk $d) => $d->add($case, 'customer', 'Gracias, ¿cuándo llega?'));
    $data = cpnShow($this, $case);

    expect($data)->toMatchArray(['number' => 1001, 'status' => 'reviewing', 'title' => 'Tapa rota', 'subject' => 'Tapa rota', 'what' => 'El pedido llegó con la tapa rota y se regó la mitad.', 'theirs' => false, 'known' => true,
        'sender' => null, 'days' => 15, 'due_on' => '2027-01-26', 'first_due_on' => null, 'left' => 15, 'tone' => 'ok', 'answer' => null, 'news' => 'added', 'checklist' => [], 'parent' => null, 'reopen_until' => null])
        ->and($data['conversation_id'])->toBe($this->chat->publicId())->and($data['link'])->toBe(CaseLink::url($this->ws->refresh(), $case))
        ->and($data['route'])->toMatchArray(['via' => 'chat', 'channel' => 'whatsapp', 'missing' => [], 'to' => null, 'away' => false])
        // Lo que cabe en un envío lo dice el hub: el panel avisa antes de subir algo que no va a entrar.
        ->and($data['limits'])->toMatchArray(['files' => 5, 'fileMb' => 10, 'types' => ['image/jpeg', 'image/png', 'image/webp', 'application/pdf']]);
    $history = $data['history'];
    expect(array_column($history, 'kind'))->toBe(['opened', 'reviewing', 'note', 'told', 'added'])->and(array_column($history, 'visible'))->toBe([true, true, false, true, true])
        ->and($history[2])->toMatchArray(['body' => 'Hablé con la bodega: hay reemplazo.', 'by' => $this->owner->name, 'mine' => true, 'sent' => null])->and($history[3]['sent'])->toMatchArray(['via' => 'chat'])
        ->and($history[4])->toMatchArray(['actor' => 'customer', 'by' => null])->and($data['version'])->toBe($history[4]['id'])
        ->and($history[0]['files'][0])->toMatchArray(['name' => 'caja.jpg', 'image' => true]);
});

it('uno que no puede ver no existe para esa persona, ni para leerlo ni para cambiarlo', function () {
    $case = casOpen($this);
    $agent = casAgent($this);
    $this->actingAs($agent)->getJson(cpnUrl($this, $case))->assertNotFound();
    foreach (['seen', 'note', 'tell', 'assign', 'review', 'wait', 'step', 'extend', 'resolve', 'reopen', 'cancel'] as $step) {
        cpnDo($this, $case, $step, ['body' => 'x'], $agent)->assertNotFound();
    }
    $this->patchJson(cpnUrl($this, $case), ['subject' => 'x'])->assertNotFound();
    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer, true);
    $this->actingAs($viewer)->getJson(cpnUrl($this, $case))->assertForbidden();
    expect(casHistory($case))->toBe(['opened']);
});

it('una nota se queda en el equipo y lo del cliente le llega, cada uno por su puerta', function () {
    $case = casOpen($this, ['tell' => false, 'chat' => $this->chat]);
    cpnDo($this, $case, 'note', ['body' => 'No le digas que fue la bodega.', 'client_id' => 'n1'])->assertOk()->assertJsonPath('data.history.2.visible', false);
    expect(casTexts($this))->toBe([]);
    cpnDo($this, $case, 'tell', ['body' => 'Mañana te llega el nuevo.', 'client_id' => 't1'])->assertOk()->assertJsonPath('data.history.3.sent.via', 'chat');
    cpnDo($this, $case, 'tell', ['body' => 'Mañana te llega el nuevo.', 'client_id' => 't1'])->assertOk();
    expect(casTexts($this))->toHaveCount(1)->and(casTexts($this)[0])->toContain('Mañana te llega el nuevo.')->not->toContain('bodega');
    cpnDo($this, $case, 'tell', ['body' => ' '])->assertUnprocessable()->assertJsonPath('reason', 'empty');
});

it('si alguien lo cambió mientras se escribía, contesta con lo nuevo y no manda nada', function () {
    $case = casOpen($this, ['tell' => false, 'chat' => $this->chat]);
    $seen = cpnShow($this, $case)['version'];
    $laura = $this->addMember($this->ws, WorkspaceRole::Admin, true);
    cpnDo($this, $case, 'tell', ['body' => 'Te devolvemos el dinero.', 'since' => $seen], $laura)->assertOk();
    $answer = cpnDo($this, $case, 'resolve', ['answer' => 'Te mandamos otro.', 'since' => $seen, 'client_id' => 'r1'])->assertConflict()->assertJsonPath('reason', 'changed')->json();
    expect($answer['message'])->toContain('Alguien más cambió este caso')->and($answer['data']['history'][2])->toMatchArray(['by' => $laura->name, 'body' => 'Te devolvemos el dinero.'])->and(casTexts($this))->toHaveCount(1);
    cpnDo($this, $case, 'resolve', ['answer' => 'Te mandamos otro.', 'since' => $answer['data']['version'], 'client_id' => 'r1'])->assertOk()->assertJsonPath('data.status', 'resolved');
});

it('cambia de responsable, y quien lo suelta y ya no lo ve recibe el aviso de que salió de su lista', function () {
    $agent = casAgent($this);
    $laura = casAgent($this);
    $team = casIn($this, fn () => InboxTeam::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Soporte', 'member_ids' => [$laura->id], 'method' => 'round_robin']));
    $case = casOpen($this, ['ownerId' => $agent->id]);
    cpnDo($this, $case, 'assign', ['owner' => $laura->publicId()], $agent)->assertOk()->assertJsonPath('data', null);
    cpnDo($this, $case, 'assign', ['owner' => null, 'team' => $team->publicId()])->assertOk()->assertJsonPath('data.owner', null)->assertJsonPath('data.team.name', 'Soporte');
    expect(cpnShow($this, $case, $laura)['history'][2])->toMatchArray(['kind' => 'assigned', 'from' => ['owner' => $laura->name, 'team' => null], 'to' => ['owner' => null, 'team' => 'Soporte']]);
    // Uno que ya salió del equipo no se puede elegir, y el que lo tenía se ve como que ya no atiende.
    casDo($this, fn (CaseDesk $d) => $d->assign($case, $laura->id, null, $this->owner->id));
    DB::table('workspace_user')->where('user_id', $laura->id)->delete();
    cpnDo($this, $case, 'assign', ['owner' => $laura->publicId(), 'team' => $team->publicId()])->assertUnprocessable()->assertJsonPath('reason', 'owner');
    cpnDo($this, $case, 'assign', ['owner' => 'usr_01ARZ3NDEKTSV4RRFFQ69G5FAV'])->assertUnprocessable()->assertJsonPath('reason', 'owner');
    expect(cpnShow($this, $case)['owner'])->toMatchArray(['name' => $laura->name, 'here' => false]);
});

it('lo pone a esperar, le da más tiempo, marca sus pasos, lo responde, lo vuelve a abrir y lo anula', function () {
    $case = casOpen($this, ['kind' => 'return', 'tell' => false, 'chat' => $this->chat]);
    cpnDo($this, $case, 'wait', ['on' => 'customer', 'check_on' => '2027-01-08'])->assertOk()->assertJsonPath('data.waiting_on', 'customer')->assertJsonPath('data.check_on', '2027-01-08');
    cpnDo($this, $case, 'wait', ['on' => 'otro'])->assertUnprocessable();
    cpnDo($this, $case, 'wait', ['on' => 'other', 'check_on' => '2027-01-04'])->assertUnprocessable()->assertJsonPath('reason', 'check');
    cpnDo($this, $case, 'review')->assertOk()->assertJsonPath('data.status', 'reviewing');
    cpnDo($this, $case, 'extend', ['until' => '2027-02-05', 'reason' => 'El fabricante no contesta.', 'client_id' => 'e1'])->assertOk()->assertJsonPath('data.due_on', '2027-02-05')->assertJsonPath('data.first_due_on', '2027-01-26');
    cpnDo($this, $case, 'extend', ['until' => '2027-02-01', 'reason' => 'x'])->assertUnprocessable()->assertJsonPath('reason', 'date');
    $step = cpnDo($this, $case, 'step', ['key' => 's1', 'done' => true])->assertOk()->json('data.checklist.0');
    expect($step)->toMatchArray(['key' => 's1', 'label' => 'Recibimos el producto', 'by' => $this->owner->name])->and($step['done_at'])->not->toBeNull();
    cpnDo($this, $case, 'resolve', ['answer' => 'Te enviamos el cambio con la guía 551.', 'tell' => true, 'client_id' => 'r1'])->assertOk()->assertJsonPath('data.status', 'resolved')->assertJsonPath('data.reopen_until', '2027-01-11')
        ->assertJsonPath('data.answer', 'Te enviamos el cambio con la guía 551.');
    cpnDo($this, $case, 'reopen', ['body' => 'Llegó otro roto.', 'tell' => false])->assertOk()->assertJsonPath('data.status', 'reviewing')->assertJsonPath('data.reopened', 1);
    cpnDo($this, $case, 'cancel', ['reason' => ''])->assertUnprocessable()->assertJsonPath('reason', 'reason');
    cpnDo($this, $case, 'cancel', ['reason' => 'Era de otro negocio.', 'tell' => false])->assertOk()->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.cancel_reason', 'Era de otro negocio.')->assertJsonPath('data.route', null);
});

it('corrige de qué es sin mover el plazo, y lo que escribió la persona en el formulario no se toca', function () {
    $case = casOpen($this, ['tell' => false]);
    $patch = fn (SupportCase $c, array $data) => $this->actingAs($this->owner)->patchJson(cpnUrl($this, $c), $data);
    $patch($case, ['kind' => 'warranty', 'subject' => 'Tapa rota', 'reference' => 'FV-88'])->assertOk()->assertJsonPath('data.kind', 'warranty')->assertJsonPath('data.due_on', '2027-01-26')->assertJsonPath('data.checklist.0.key', 's1')
        ->assertJsonPath('data.reference', 'FV-88')->assertJsonPath('data.history.1.fields', ['kind', 'subject', 'reference'])->assertJsonPath('data.history.1.kinds', ['claim', 'warranty']);
    $form = casOpen($this, ['via' => 'form', 'by' => null, 'known' => false, 'sender' => ['name' => 'Ana R.', 'email' => 'otra@ejemplo.com', 'phone' => null]]);
    $patch($form, ['what' => 'Otra cosa'])->assertUnprocessable()->assertJsonPath('reason', 'theirs');
    $data = cpnShow($this, $form);
    expect($data)->toMatchArray(['theirs' => true, 'known' => false, 'sender' => ['name' => 'Ana R.', 'email' => 'otra@ejemplo.com', 'phone' => null]])->and($data['route'])->toMatchArray(['via' => 'email', 'to' => 'otra@ejemplo.com']);
    // El pedido de otra persona no se le puede poner.
    $patch($case, ['order' => 'ord_01ARZ3NDEKTSV4RRFFQ69G5FAV'])->assertUnprocessable();
});

it('ver lo que agregó el cliente quita la marca para todos', function () {
    $case = casOpen($this, ['tell' => false]);
    casDo($this, fn (CaseDesk $d) => $d->add($case, 'customer', 'Aquí va la foto.'));
    expect(cpnShow($this, $case)['news'])->toBe('added')->and(cpnShow($this, $case)['news_at'])->not->toBeNull();
    cpnDo($this, $case, 'seen')->assertOk();
    expect(cpnShow($this, $case)['news'])->toBeNull();
});

it('baja los archivos del caso y solo muestra una foto en la página', function () {
    $case = casOpen($this, ['tell' => false]);
    cpnDo($this, $case, 'note', ['body' => '', 'files' => [UploadedFile::fake()->image('foto.png', 10, 10), UploadedFile::fake()->createWithContent('factura.pdf', "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF")]])->assertOk();
    [$photo, $pdf] = casIn($this, fn () => SupportCaseFile::query()->orderBy('id')->get()->all());
    $url = fn (SupportCaseFile $f, string $more = '') => cpnUrl($this, $case, '/files/'.$f->publicId().$more);
    expect($this->actingAs($this->owner)->get($url($photo, '?view=1'))->assertOk()->headers->get('Content-Disposition'))->toStartWith('inline')
        ->and($this->get($url($pdf, '?view=1'))->assertOk()->headers->get('Content-Disposition'))->toStartWith('attachment')->and($this->get($url($photo))->headers->get('Content-Disposition'))->toContain('foto.png');
    $other = casOpen($this, ['tell' => false]);
    $this->get(cpnUrl($this, $other, '/files/'.$photo->publicId()))->assertNotFound();
    $this->actingAs(casAgent($this))->get($url($photo))->assertNotFound();
    cpnDo($this, $case, 'note', ['files' => [UploadedFile::fake()->createWithContent('virus.exe', 'MZ nada')]])->assertUnprocessable()->assertJsonPath('reason', 'file_type');
    cpnDo($this, $case, 'note', ['files' => array_fill(0, 6, UploadedFile::fake()->image('a.jpg', 5, 5))])->assertUnprocessable()->assertJsonPath('reason', 'files');
});

it('dice qué hacer con quien no dejó por dónde escribirle, y no se rompe con quien pidió borrar sus datos', function () {
    $case = casOpen($this, ['contact' => casPerson($this, 'Rosa')]);
    $data = cpnShow($this, $case);
    expect($data['route'])->toMatchArray(['via' => 'page', 'missing' => ['address']])->and($data['link'])->toStartWith('http')->and($data['history'][0]['sent'])->toMatchArray(['via' => 'page', 'state' => 'page']);
    DB::table('support_cases')->where('id', $case->id)->update(['contact_id' => null, 'what' => null, 'subject' => null]);
    expect(cpnShow($this, $case))->toMatchArray(['contact' => null, 'title' => '', 'link' => null, 'route' => null]);
    cpnDo($this, $case, 'note', ['body' => 'x'])->assertUnprocessable()->assertJsonPath('reason', 'erased');
});

it('pone al lado la política de cambios y devoluciones que ya tiene el agente', function () {
    $case = casOpen($this, ['kind' => 'return', 'tell' => false]);
    expect(cpnShow($this, $case)['policy'])->toBeNull();
    casIn($this, function (): void {
        $settings = AgentSettings::current($this->ws->id);
        $settings->profile = ['returns' => 'Cambios dentro de los 5 días, con la factura.'];
        $settings->save();
    });
    expect(cpnShow($this, $case)['policy'])->toBe('Cambios dentro de los 5 días, con la factura.');
});

it('un caso vencido hace un mes dice cuánto lleva así, y uno nuevo recuerda de cuál viene', function () {
    $case = casOpen($this, ['tell' => false]);
    $this->travelTo(CarbonImmutable::parse('2027-02-26 10:00', 'America/Bogota'));
    expect(cpnShow($this, $case))->toMatchArray(['tone' => 'late', 'left' => -23]);
    casDo($this, fn (CaseDesk $d) => $d->resolve($case, 'Ya quedó.', [], false, $this->owner->id));
    $next = casOpen($this, ['tell' => false, 'parentId' => $case->id]);
    expect(cpnShow($this, $next)['parent'])->toMatchArray(['number' => 1001, 'id' => $case->publicId()])->and(cpnShow($this, $case)['next'][0])->toMatchArray(['number' => 1002, 'id' => $next->publicId()]);
});
