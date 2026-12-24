<?php

use App\Domain\Cases\CaseDesk;
use App\Domain\Cases\Models\SupportCase;
use App\Domain\Cases\Queries\CaseList;
use App\Domain\Cases\Support\CaseDeadline;
use App\Domain\Commerce\Models\Order;
use App\Domain\Contacts\Queries\ContactSearch;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\User;
use App\Support\Pii\BlindIndex;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Messaging\Support\MessagingFixtures;

require_once __DIR__.'/CaseFixtures.php';

uses(MessagingFixtures::class);

/*
 * «Conversaciones → Casos» (0.91.0, docs/diseno/casos-pqr-ayuda.md §2.5): lo vencido primero, después lo que se vence antes. Las cifras son las
 * de la lista: el mismo periodo y la misma regla de quién ve qué. Ayudas con el prefijo `csl`.
 */

beforeEach(fn () => casSetup($this));

/** Los números de los casos que salen, en orden. */
function cslNumbers($test, array $query = [], ?User $as = null): array
{
    return array_column(cslPage($test, $query, $as)['data'], 'number');
}

function cslPage($test, array $query = [], ?User $as = null): array
{
    return $test->actingAs($as ?? $test->owner)->getJson("/api/w/{$test->ws->publicId()}/cases?".http_build_query($query))->assertOk()->json();
}

/** Uno que entró ese día (a las 9, en Bogotá) y se resolvió ese otro. */
function cslOn($test, string $day, array $more = [], ?string $answered = null): SupportCase
{
    $test->travelTo(CarbonImmutable::parse($day.' 09:00', 'America/Bogota'));
    $case = casOpen($test, $more + ['tell' => false]);
    if ($answered !== null) {
        $test->travelTo(CarbonImmutable::parse($answered.' 10:00', 'America/Bogota'));
        $case = casDo($test, fn (CaseDesk $d) => $d->resolve($case, 'Ya quedó.', [], false, $test->owner->id));
    }

    return $case;
}

function cslOrder($test, string $number): Order
{
    return casIn($test, fn () => Order::query()->create(['workspace_id' => $test->ws->id, 'site_id' => DB::table('sites')->where('workspace_id', $test->ws->id)->value('id'), 'external_id' => '9'.$number, 'number' => $number,
        'contact_id' => $test->contact->id, 'status' => 'completed', 'currency' => 'COP', 'total' => '120000', 'is_paid' => true, 'created_at' => now(), 'updated_at' => now()]));
}

it('pone primero lo vencido, después lo que se vence antes, y dice cómo va cada uno', function () {
    cslOn($this, '2026-12-01');                              // 1001: hasta el 23 de diciembre
    cslOn($this, '2027-01-04');                              // 1002: el 26 de enero
    casSettings($this, ['kinds' => ['request' => ['days' => 2]]]);
    cslOn($this, '2027-01-04', ['kind' => 'request']);       // 1003: el 6 de enero
    $page = cslPage($this);

    expect(array_column($page['data'], 'number'))->toBe([1001, 1003, 1002])->and(array_column($page['data'], 'tone'))->toBe(['late', 'soon', 'ok'])
        ->and(array_column($page['data'], 'left'))->toBe([-6, 2, 15])->and($page['next_page'])->toBeNull()->and($page['any'])->toBeTrue();
    $first = $page['data'][0];
    expect($first)->toMatchArray(['kind' => 'claim', 'status' => 'received', 'title' => 'El pedido llegó con la tapa rota y se regó la mitad.', 'due_on' => '2026-12-23', 'via' => 'team', 'news' => null, 'on_time' => null, 'took' => null, 'steps' => null, 'order' => null])
        ->and($first['id'])->toStartWith('case_')->and($first['contact'])->toMatchArray(['id' => $this->contact->publicId(), 'can_open' => true])->and($first['owner']['name'])->toBe($this->owner->name)
        ->and($first)->not->toHaveKey('what');
});

it('uno que nadie ha abierto dice «Nuevo»; si el cliente escribió después, «Agregó algo»', function () {
    $case = casOpen($this, ['via' => 'form', 'by' => null, 'known' => false, 'sender' => ['name' => 'Ana', 'email' => null, 'phone' => null]]);
    expect(cslPage($this)['data'][0]['news'])->toBe('new');
    $this->travel(10)->minutes();
    casDo($this, fn (CaseDesk $d) => $d->add($case, 'customer', 'Aquí va la foto.'));
    expect(cslPage($this)['data'][0]['news'])->toBe('new'); // sigue sin verse desde que llegó
    casDo($this, fn (CaseDesk $d) => $d->seen(casNow($this, $case), $this->owner->id));
    casDo($this, fn (CaseDesk $d) => $d->add(casNow($this, $case), 'customer', 'Y esta otra.'));
    expect(cslPage($this)['data'][0]['news'])->toBe('added');
});

it('el que llegó solo es nuevo hasta que alguien lo abre, también si lo abrió el agente con el cliente o vino de otro sistema', function (string $via) {
    $case = casOpen($this, ['via' => $via, 'by' => null]);
    expect(cslPage($this)['data'][0]['news'])->toBe('new');
    casDo($this, fn (CaseDesk $d) => $d->seen($case, $this->owner->id));
    expect(cslPage($this)['data'][0]['news'])->toBeNull();
})->with(['form', 'agent', 'api']);

it('sin asunto, el título no empieza por el saludo: en una lista no dice de qué es', function (string $what, string $title) {
    casOpen($this, ['what' => $what]);
    expect(cslPage($this)['data'][0]['title'])->toBe($title);
})->with([
    ['Hola, buenas tardes. Quiero devolver un producto.', 'Quiero devolver un producto.'],
    ["Buenos días\nel pedido llegó roto", 'El pedido llegó roto'],
    ['Buenas, me cobraron dos veces', 'Me cobraron dos veces'],
    ['¡Hola! ¿Cómo están? ¿Ya salió mi pedido?', '¿Ya salió mi pedido?'],
    ['Cordial saludo: solicito una copia de la factura.', 'Solicito una copia de la factura.'],
    ['Buenas noticias no son: sigue roto.', 'Buenas noticias no son: sigue roto.'],
    ['Hola', 'Hola'],
]);

it('filtra por míos, sin responsable, por vencerse, vencidos, esperando y resueltos, y cada conteo es el de su lista', function () {
    $laura = $this->addMember($this->ws, WorkspaceRole::Admin, true);
    cslOn($this, '2026-12-01');
    cslOn($this, '2026-12-10', [], '2026-12-16');
    casSettings($this, ['kinds' => ['request' => ['days' => 2]]]);
    $soon = cslOn($this, '2027-01-04', ['kind' => 'request', 'ownerId' => $laura->id]);
    $free = cslOn($this, '2027-01-04', ['by' => null, 'via' => 'form']);
    $waits = cslOn($this, '2027-01-04');
    casDo($this, fn (CaseDesk $d) => $d->wait($waits, 'other', null, $this->owner->id));
    $gone = cslOn($this, '2027-01-04');
    casDo($this, fn (CaseDesk $d) => $d->cancel($gone, 'Repetido', false, $this->owner->id));

    $lists = ['open' => [1001, 1003, 1004, 1005], 'mine' => [1001, 1005], 'unassigned' => [1004], 'soon' => [1003], 'late' => [1001], 'waiting' => [1005], 'resolved' => [1002], 'all' => [1001, 1003, 1004, 1005, 1006, 1002]];
    foreach ($lists as $state => $numbers) {
        $page = cslPage($this, ['state' => $state]);
        expect(array_column($page['data'], 'number'))->toBe($numbers, $state)->and($page['totals'][$state])->toBe(count($numbers), $state);
    }
    expect(cslNumbers($this, ['state' => 'mine'], $laura))->toBe([$soon->number])->and($free->owner_id)->toBeNull();
    $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/cases?state=otro")->assertUnprocessable();
});

it('las cuatro cifras son las del periodo: abiertos, resueltos, a tiempo y lo que tardan', function () {
    cslOn($this, '2026-09-01', [], '2026-09-02');            // fuera de los 90 días
    cslOn($this, '2026-11-03', [], '2026-12-15');            // tarde: 28 días hábiles
    cslOn($this, '2026-12-09', [], '2026-12-10');            // a tiempo: 1
    cslOn($this, '2026-12-14', [], '2026-12-18');            // a tiempo: 4
    cslOn($this, '2026-12-01');                              // vencido
    cslOn($this, '2027-01-04');

    $figures = cslPage($this, ['days' => 90])['figures'];
    expect($figures)->toBe(['open' => 2, 'late' => 1, 'resolved' => 3, 'on_time' => 2, 'days' => 11])->and(cslPage($this, ['days' => 90, 'state' => 'resolved'])['totals']['resolved'])->toBe(3);
    expect(cslPage($this, ['days' => 0])['figures']['resolved'])->toBe(4)
        // Con una búsqueda, las cifras siguen siendo las del negocio.
        ->and(cslPage($this, ['days' => 90, 'q' => 'nadie'])['figures'])->toBe($figures);
    // Y con una media que no es entera, un decimal.
    cslOn($this, '2027-01-04', [], '2027-01-04');
    expect(cslPage($this, ['days' => 90])['figures']['days'])->toBe(8.3);
});

it('sin ninguno resuelto no inventa un porcentaje ni unos días', function () {
    expect(cslPage($this))->toMatchArray(['data' => [], 'any' => false, 'figures' => ['open' => 0, 'late' => 0, 'resolved' => 0, 'on_time' => 0, 'days' => null]]);
});

it('busca por número, nombre, teléfono o pedido, también entre los que ya se cerraron', function () {
    $luis = casPerson($this, 'Luis', '+573015550188', 'luis@ejemplo.com');
    $luis->forceFill(['name_prefix_bidx' => ContactSearch::namePrefixes($this->ws->id, 'Luis'), 'phone_tail_bidx' => BlindIndex::phoneTail($this->ws->id, '0188')])->save();
    $order = cslOrder($this, '7315');
    cslOn($this, '2026-10-01', ['orderId' => $order->id], '2026-10-02');  // 1001, hace tres meses
    cslOn($this, '2027-01-04', ['contact' => $luis, 'reference' => 'FV-88']); // 1002
    cslOn($this, '2027-01-04');                                           // 1003

    foreach (['1002' => [1002], '#1002' => [1002], 'caso 1003' => [1003], 'luis' => [1002], '301 555 0188' => [1002], '0188' => [1002], '7315' => [1001], 'fv-88' => [1002], '%' => [], 'nadie' => []] as $q => $numbers) {
        expect(cslNumbers($this, ['state' => 'all', 'q' => (string) $q]))->toBe($numbers, (string) $q);
    }
    $page = cslPage($this, ['state' => 'open', 'q' => '7315']);
    expect($page['data'])->toBe([])->and($page['totals']['resolved'])->toBe(1)->and($page['totals']['all'])->toBe(1);
    // El pedido que se encontró; lo que escribió la persona sin que se encontrara es una referencia, no un pedido.
    expect(cslPage($this, ['state' => 'all', 'q' => '7315'])['data'][0])->toMatchArray(['order' => '7315', 'reference' => null])
        ->and(cslPage($this, ['state' => 'all', 'q' => 'fv-88'])['data'][0])->toMatchArray(['order' => null, 'reference' => 'FV-88']);
});

it('cada quien ve los suyos: los que tiene, los que abrió, los de su equipo sin tomar y los del chat que atiende', function () {
    $agent = casAgent($this);
    $other = casAgent($this);
    $team = casIn($this, fn () => InboxTeam::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Soporte', 'member_ids' => [$agent->id], 'method' => 'round_robin']));
    $chat = casChat($this, null, null, ['assignee_id' => $agent->id]);
    cslOn($this, '2027-01-04', ['ownerId' => $agent->id]);                 // 1001: suyo
    cslOn($this, '2027-01-04', ['by' => $agent->id, 'ownerId' => $other->id]); // 1002: lo abrió
    cslOn($this, '2027-01-04', ['teamId' => $team->id]);                   // 1003: de su equipo, sin tomar
    cslOn($this, '2027-01-04', ['chat' => $chat, 'ownerId' => $other->id]); // 1004: del chat que atiende
    cslOn($this, '2027-01-04', ['ownerId' => $other->id]);                 // 1005: de otra persona
    cslOn($this, '2027-01-04', ['teamId' => $team->id, 'ownerId' => $other->id]); // 1006: de su equipo, pero ya lo tomaron

    $page = cslPage($this, [], $agent);
    expect(array_column($page['data'], 'number'))->toBe([1001, 1002, 1003, 1004])->and($page['figures']['open'])->toBe(4)->and($page['totals'])->toMatchArray(['open' => 4, 'mine' => 1, 'unassigned' => 1, 'all' => 4])
        ->and($page['data'][2]['team']['name'])->toBe('Soporte')->and(cslNumbers($this, ['state' => 'all', 'q' => '1005'], $agent))->toBe([])
        ->and($page['data'][3]['contact']['phone'])->not->toBe($this->contact->phone, 'sin permiso para verlo completo');
    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer, true);
    $this->actingAs($viewer)->getJson("/api/w/{$this->ws->publicId()}/cases")->assertForbidden();
});

it('«por vencerse» es lo mismo que pinta la fila, un sábado, un festivo o el mismo día', function (string $now) {
    $case = casOpen($this, ['tell' => false]);
    $this->travelTo($at = CarbonImmutable::parse($now, 'America/Bogota'));
    for ($i = -4; $i <= 12; $i++) {
        DB::table('support_cases')->where('id', $case->id)->update(['due_at' => CaseDeadline::endOf($this->ws, $at->addDays($i)->toDateString())]);
        $tone = CaseDeadline::tone($this->ws, casNow($this, $case));
        $page = cslPage($this);
        expect([$page['totals']['late'], $page['totals']['soon']])->toBe([(int) ($tone === 'late'), (int) in_array($tone, ['today', 'soon'], true)], $now.' '.$i.' '.$tone);
    }
})->with(['2027-01-08 09:00', '2027-01-09 23:30', '2027-01-11 07:00', '2027-01-13 18:00']);

it('muestra de a treinta, sin una consulta por fila', function () {
    $open = function (int $n): void {
        for ($i = 0; $i < $n; $i++) {
            casOpen($this, ['tell' => false, 'contact' => casPerson($this, 'Persona '.$i)]);
        }
    };
    $count = function (array $query = []): int {
        cslPage($this, $query);
        DB::flushQueryLog();
        DB::enableQueryLog();
        cslPage($this, $query);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $open(2);
    $few = $count();
    $open(30);
    expect($count())->toBe($few);
    $page = cslPage($this);
    expect($page['data'])->toHaveCount(30)->and($page['next_page'])->toBe(2)->and(cslPage($this, ['page' => 2])['data'])->toHaveCount(2)
        ->and(array_intersect(array_column($page['data'], 'number'), cslNumbers($this, ['page' => 2])))->toBe([]);
});

it('deja lista la consulta de los vencidos para «Para hoy», con lo mismo que ve cada quien', function () {
    cslOn($this, '2026-11-20');
    $case = cslOn($this, '2026-12-01');
    cslOn($this, '2027-01-04');
    $late = fn (string $user, bool $all): array => casIn($this, fn () => app(CaseList::class)->late($this->ws, $user, $all));
    $mine = $late($this->owner->id, true);
    expect($mine['count'])->toBe(2)->and($mine['oldest']->toDateString())->toBe('2026-12-15')->and($mine['cases'][1]->id)->toBe($case->id)
        ->and($late(casAgent($this)->id, false)['count'])->toBe(0);
});
