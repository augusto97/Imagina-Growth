<?php

use App\Domain\Cases\CaseDesk;
use App\Domain\Cases\Models\SupportCase;
use App\Domain\Cases\Realtime\CaseUpdated;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Notices\Actions\NotifyTeam;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Notices\Mail\TeamNoticeMail;
use App\Domain\Notices\Models\Notice;
use App\Domain\Notices\Support\NoticePreferences;
use App\Domain\Privacy\Actions\DeleteContactData;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\User;
use App\Support\Ids\PrefixedId;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Messaging\Support\MessagingFixtures;

require_once __DIR__.'/CaseFixtures.php';

uses(MessagingFixtures::class);

/*
 * Lo que se le avisa al equipo sobre los casos (0.91.0, docs/avisos.md §2): a quien le toca, una vez cada cosa y nunca a quien la hizo. Ayudas
 * con el prefijo `cno`.
 */

beforeEach(function () {
    casSetup($this);
    $this->luis = casAgent($this);
    $this->luis->forceFill(['name' => 'Luis Mora'])->save();
    Queue::fake([DeliverTeamNotice::class]);
});

/** @return list<array<string, mixed>> los avisos que salieron mientras se hacía eso */
function cnoTold(Closure $do): array
{
    $before = Queue::pushed(DeliverTeamNotice::class)->count();
    $do();

    return Queue::pushed(DeliverTeamNotice::class)->slice($before)->map(fn (DeliverTeamNotice $j) => $j->notice)->values()->all();
}

/** @return list<array{0: string, 1: string, 2: list<string>}> qué, cómo lo dice y a quiénes */
function cnoShort(array $told): array
{
    return array_map(fn (array $n): array => [$n['kind'], $n['title'], collect($n['userIds'])->sort()->values()->all()], $told);
}

function cnoIds(User ...$users): array
{
    return collect($users)->map(fn (User $u) => $u->id)->sort()->values()->all();
}

/** El reloj, a esa hora de Bogotá. */
function cnoClock($test, string $at): array
{
    $test->travelTo(CarbonImmutable::parse($at, 'America/Bogota'));

    return cnoTold(fn () => $test->artisan('igr:cases:tick')->assertSuccessful());
}

function cnoTeam($test, string $name, User ...$members): InboxTeam
{
    return casIn($test, fn () => InboxTeam::query()->create(['workspace_id' => $test->ws->id, 'name' => $name, 'member_ids' => cnoIds(...$members)]));
}

function cnoAssign($test, SupportCase $case, ?User $owner, ?InboxTeam $team = null, ?User $by = null): SupportCase
{
    return casDo($test, fn (CaseDesk $d) => $d->assign($case, $owner?->id, $team?->id, ($by ?? $test->owner)->id));
}

it('uno que entra por el formulario le llega a quien le toca y a quien ve todo el negocio, con para cuándo es', function () {
    $marta = $this->addMember($this->ws, WorkspaceRole::Marketing);
    casSettings($this, ['owner' => $this->luis->id]);
    $told = cnoTold(fn () => $this->case = casOpen($this, ['via' => 'form', 'by' => null]));

    expect(cnoShort($told))->toBe([['case.opened', 'Caso nuevo 1001: reclamo de Ana', cnoIds($this->owner, $this->luis)]], 'Marta no lo tiene ni administra')
        ->and($told[0])->toMatchArray(['group' => 'cases', 'body' => 'El pedido llegó con la tapa rota y se regó la mitad. Hay que responder a más tardar el 26 de enero.',
            'path' => 'casos?caso='.$this->case->publicId(), 'subjectType' => 'case', 'subjectId' => $this->case->id, 'contactId' => $this->contact->id, 'privateBody' => true]);

    // Sin nadie a cargo, a quien ve todo el negocio.
    casSettings($this, ['owner' => null]);
    expect(cnoShort(cnoTold(fn () => casOpen($this, ['via' => 'agent', 'by' => null, 'kind' => 'warranty']))))->toBe([['case.opened', 'Caso nuevo 1002: garantía de Ana', [$this->owner->id]]]);
});

it('uno que abre alguien del equipo solo le avisa a la persona o al equipo a quien se lo dejó', function () {
    expect(cnoTold(fn () => casOpen($this)))->toBe([], 'se lo dejó a sí mismo');
    expect(cnoShort(cnoTold(fn () => casOpen($this, ['ownerId' => $this->luis->id]))))->toBe([['case.assigned', 'Te asignaron el caso 1002 de Ana', [$this->luis->id]]]);

    $team = cnoTeam($this, 'Garantías', $this->luis, $this->owner);
    $told = cnoTold(fn () => casOpen($this, ['teamId' => $team->id]));
    expect(cnoShort($told))->toBe([['case.assigned', 'Un caso espera en Garantías: 1003 de Ana', [$this->luis->id]]], 'quien lo abrió también es de Garantías')
        ->and($told[0]['excludeUserId'])->toBe($this->owner->id);
});

it('al pasárselo a alguien le avisa a esa persona o a su equipo, y a nadie si lo toma', function () {
    $case = casOpen($this);
    expect(cnoShort(cnoTold(fn () => cnoAssign($this, $case, $this->luis))))->toBe([['case.assigned', 'Te asignaron el caso 1001 de Ana', [$this->luis->id]]])
        ->and(cnoTold(fn () => cnoAssign($this, $case, $this->owner)))->toBe([], 'lo tomó')
        ->and(cnoTold(fn () => cnoAssign($this, $case, null)))->toBe([], 'lo dejó sin nadie');
    $team = cnoTeam($this, 'Bodega', $this->luis);
    expect(cnoShort(cnoTold(fn () => cnoAssign($this, $case, null, $team))))->toBe([['case.assigned', 'Un caso espera en Bodega: 1001 de Ana', [$this->luis->id]]]);
});

it('lo que agrega el cliente avisa una vez hasta que alguien lo mira', function () {
    $case = casOpen($this, ['ownerId' => $this->luis->id]);
    $add = fn (string $text) => cnoTold(fn () => casDo($this, fn (CaseDesk $d) => $d->add($case, 'customer', $text)));
    $first = $add('Aquí va la foto de la caja.');
    expect(cnoShort($first))->toBe([['case.added', 'Ana agregó algo al caso 1001', [$this->luis->id]]])->and($first[0])->toMatchArray(['body' => 'Aquí va la foto de la caja.', 'privateBody' => true]);
    $this->travel(10)->minutes();
    $second = $add('Y otra.');
    casDo($this, fn (CaseDesk $d) => $d->seen(casNow($this, $case), $this->luis->id));
    $this->travel(10)->minutes();
    $third = $add('¿Ya la vieron?');
    expect($second[0]['dedupe'])->toBe($first[0]['dedupe'], 'todavía no ha mirado la primera')->and($third[0]['dedupe'])->not->toBe($first[0]['dedupe']);

    // La nota de otra persona del equipo también le llega; la suya no.
    $note = cnoTold(fn () => casDo($this, fn (CaseDesk $d) => $d->note($case, 'Ya llegó a bodega.', [], $this->owner->id)));
    expect(cnoShort($note))->toBe([['case.note', $this->owner->name.' escribió una nota en el caso 1001', [$this->luis->id]]])->and($note[0]['excludeUserId'])->toBe($this->owner->id)
        ->and(cnoTold(fn () => casDo($this, fn (CaseDesk $d) => $d->note($case, 'La reviso hoy.', [], $this->luis->id))))->toBe([])
        ->and(cnoTold(fn () => casDo($this, fn (CaseDesk $d) => $d->tell($case, 'Ya la recibimos.', [], $this->owner->id))))->toBe([]);
});

it('si dice que no quedó resuelto o lo califica mal, también se entera quien ve todo el negocio', function () {
    $case = casOpen($this, ['ownerId' => $this->luis->id]);
    casDo($this, fn (CaseDesk $d) => $d->resolve($case, 'Te cambiamos la tapa.', [], true, $this->luis->id));
    expect(cnoTold(fn () => casDo($this, fn (CaseDesk $d) => $d->rate($case, 4))))->toBe([]);
    expect(cnoShort(cnoTold(fn () => casDo($this, fn (CaseDesk $d) => $d->rate($case, 2)))))->toBe([['case.rated', 'Ana calificó con 2 de 5 la respuesta del caso 1001', cnoIds($this->owner, $this->luis)]]);
    $told = cnoTold(fn () => casDo($this, fn (CaseDesk $d) => $d->reopen($case, 'customer', 'La tapa nueva también llegó rota.')));
    expect(cnoShort($told))->toBe([['case.reopened', 'Ana dice que el caso 1001 no quedó resuelto', cnoIds($this->owner, $this->luis)]])
        ->and($told[0]['body'])->toBe('La tapa nueva también llegó rota. Hay que responder a más tardar el 26 de enero.');
});

it('avisa antes de que se venza diciendo el día, y al vencerse también a quien ve todo el negocio', function () {
    casOpen($this, ['ownerId' => $this->luis->id]); // vence el martes 26 de enero
    $soon = cnoClock($this, '2027-01-21 09:00');
    expect(cnoShort($soon))->toBe([['case.soon', 'El caso 1001 de Ana se vence el martes 26 de enero', [$this->luis->id]]])
        ->and($soon[0]['body'])->toBe('El pedido llegó con la tapa rota y se regó la mitad.')
        ->and(cnoShort(cnoClock($this, '2027-01-25 09:00')))->toBe([['case.tomorrow', 'El caso 1001 de Ana se vence mañana', [$this->luis->id]]]);
    $late = cnoClock($this, '2027-01-27 09:00');
    expect(cnoShort($late))->toBe([['case.late', 'Se venció el caso 1001 de Ana', cnoIds($this->owner, $this->luis)]])
        ->and($late[0]['body'])->toBe('El pedido llegó con la tapa rota y se regó la mitad. Había que responder el 26 de enero.')
        ->and(cnoClock($this, '2027-01-28 09:00'))->toBe([]);
});

it('dice «hoy», o qué día si hay un fin de semana en el medio', function () {
    casOpen($this, ['ownerId' => $this->luis->id]);
    DB::table('support_cases')->update(['due_at' => CarbonImmutable::parse('2027-01-18 23:59:59', 'America/Bogota')->utc()]);
    expect(cnoClock($this, '2027-01-15 09:00')[0]['title'])->toBe('El caso 1001 de Ana se vence el lunes 18 de enero', 'el viernes, mañana no es hábil');
    DB::table('support_cases')->update(['warned' => null]);
    expect(cnoClock($this, '2027-01-18 09:00')[0]['title'])->toBe('El caso 1001 de Ana se vence hoy');
});

it('cuando llega el día de volver a mirarlo, a quien lo tiene; si espera al cliente y se vence, lo dice', function () {
    $case = casOpen($this, ['ownerId' => $this->luis->id]);
    casDo($this, fn (CaseDesk $d) => $d->wait($case, 'other', '2027-01-08', $this->luis->id));
    expect(cnoShort(cnoClock($this, '2027-01-08 09:00')))->toBe([['case.check', 'Hoy toca volver a mirar el caso 1001 de Ana', [$this->luis->id]]]);
    casDo($this, fn (CaseDesk $d) => $d->wait($case, 'customer', null, $this->luis->id));
    expect(cnoClock($this, '2027-01-25 09:00')[0]['body'])->toBe('El pedido llegó con la tapa rota y se regó la mitad. Está esperando algo del cliente: escríbele o dale más tiempo.');
});

it('si quien lo tenía ya no atiende, o en su equipo no queda nadie, le llega a quien administra', function () {
    $case = casOpen($this, ['ownerId' => $this->luis->id]);
    $this->ws->users()->detach($this->luis->id);
    expect(cnoClock($this, '2027-01-21 09:00')[0]['userIds'])->toBe([$this->owner->id]);

    $team = cnoTeam($this, 'Sin nadie', $this->luis);
    DB::table('support_cases')->where('id', $case->id)->update(['owner_id' => null, 'team_id' => $team->id]);
    expect(cnoClock($this, '2027-01-25 09:00')[0]['userIds'])->toBe([$this->owner->id]);

    // Quien administra y eligió «Solo las mías» se entera igual: si no, no se enteraría nadie.
    casIn($this, fn () => NoticePreferences::save($this->ws, $this->owner->id, WorkspaceRole::Owner, ['cases' => ['scope' => 'mine']], null, false));
    expect(cnoClock($this, '2027-01-27 09:00')[0]['userIds'])->toBe([$this->owner->id]);
});

it('llega a la campana y al correo como lo pidió cada quien, se lee al abrir el caso y se va con los datos de la persona', function () {
    Mail::fake();
    config(['mail.default' => 'array', 'mail.from.address' => 'no-responder@imagina.test', 'mail.from.name' => 'Imagina Growth']);
    expect(NoticePreferences::defaults(WorkspaceRole::Agent)['cases'])->toBe(['in_app' => true, 'email' => true, 'push' => true, 'whatsapp' => false, 'scope' => 'mine'])
        ->and(NoticePreferences::defaults(WorkspaceRole::Admin)['cases']['scope'])->toBe('all');
    casIn($this, fn () => NoticePreferences::save($this->ws, $this->owner->id, WorkspaceRole::Owner, ['cases' => ['email' => false]], null, false));
    casSettings($this, ['owner' => $this->luis->id]);
    $case = casOpen($this, ['via' => 'form', 'by' => null]);
    casIn($this, fn () => Queue::pushed(DeliverTeamNotice::class)->each(fn (DeliverTeamNotice $j) => $j->handle(app(NotifyTeam::class))));
    $mine = fn (User $u) => casIn($this, fn () => Notice::query()->where('user_id', $u->id)->get());

    expect($mine($this->luis))->toHaveCount(1)->and($mine($this->owner))->toHaveCount(1)
        ->and($mine($this->luis)[0]->only(['kind', 'title', 'url', 'subject_type', 'subject_id', 'read_at']))->toBe(['kind' => 'case.opened', 'title' => 'Caso nuevo 1001: reclamo de Ana',
            'url' => '/w/'.$this->ws->publicId().'/casos?caso='.$case->publicId(), 'subject_type' => 'case', 'subject_id' => $case->id, 'read_at' => null]);
    Mail::assertSent(TeamNoticeMail::class, fn (TeamNoticeMail $m) => $m->hasTo($this->luis->email) && $m->title === 'Caso nuevo 1001: reclamo de Ana');
    Mail::assertNotSent(TeamNoticeMail::class, fn (TeamNoticeMail $m) => $m->hasTo($this->owner->email));

    $url = '/api/w/'.$this->ws->publicId().'/cases/'.$case->publicId().'/seen';
    $this->actingAs($this->luis)->postJson($url)->assertOk()->assertExactJson(['read' => 1]);
    $this->actingAs($this->luis)->postJson($url)->assertOk()->assertExactJson(['read' => 0]);
    expect($mine($this->luis)[0]->read_at)->not->toBeNull()->and($mine($this->owner)[0]->read_at)->toBeNull('lo leyó otra persona');

    casIn($this, fn () => app(DeleteContactData::class)->handle($this->ws, $this->contact->refresh()));
    expect(DB::table('notices')->count())->toBe(0, 'el aviso lleva su nombre');
});

it('la app abierta se entera de cada cambio, solo con los números internos', function () {
    Event::fake([CaseUpdated::class]);
    $case = casOpen($this, ['via' => 'chat', 'chat' => $chat = casChat($this)]);
    $of = PrefixedId::encode('ct', $this->contact->id);
    Event::assertDispatched(CaseUpdated::class, fn (CaseUpdated $e) => $e->broadcastWith() === ['case' => $case->publicId(), 'conversation' => $chat->publicId(), 'contact' => $of, 'reason' => 'opened']
        && $e->broadcastAs() === 'case.updated' && $e->broadcastOn()[0]->name === 'private-workspace.'.$this->ws->publicId().'.inbox');
    casDo($this, fn (CaseDesk $d) => $d->add($case, 'customer', 'Una cosa más.'));
    casDo($this, fn (CaseDesk $d) => $d->seen(casNow($this, $case), $this->owner->id));
    expect(Event::dispatched(CaseUpdated::class)->map(fn (array $e) => $e[0]->reason)->all())->toBe(['opened', 'added', 'seen']);
});

it('una falla al avisar no deshace el caso', function () {
    FakeMessageDispatcher::install();
    DB::table('workspace_user')->where('user_id', $this->owner->id)->update(['role' => 'raro']);
    expect(casOpen($this, ['via' => 'form', 'by' => null])->number)->toBe(1001);
});
