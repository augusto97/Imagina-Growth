<?php

use App\Domain\Bookings\Actions\ChangeAppointment;
use App\Domain\Bookings\Models\BookingPackage;
use App\Domain\Bookings\Models\PackagePurchase;
use App\Domain\Identity\IdentityResolver;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\AuditLog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

require_once __DIR__.'/PackageFixtures.php';

/*
 * Los paquetes en el panel (0.83.0, docs/diseno/paquetes-sesiones.md §5): crearlos, venderlos, ver los vendidos y arreglarlos, con quién
 * puede hacer cada cosa.
 */
beforeEach(function () {
    packageSetup($this);
    $this->url = "{$this->base}/packages/{$this->package->publicId()}";
    $this->body = ['name' => '4 clases', 'service_ids' => [$this->service->publicId()], 'sessions' => 4, 'price' => 180000, 'valid_days' => 90, 'return_hours' => 24];
    $this->audits = fn (string $like = 'package.%') => bookingIn($this->ws, fn () => AuditLog::query()->where('workspace_id', $this->ws->id)->where('action', 'like', $like)->orderBy('id')->pluck('action')->all());
    $this->purchase = fn (PackagePurchase $p) => "{$this->base}/package-purchases/{$p->publicId()}";
});

it('crear, cambiar, pausar y archivar un paquete, con lo que sale cada sesión y lo que ahorra', function () {
    $this->actingAs($this->owner);
    $row = $this->postJson("{$this->base}/packages", $this->body)->assertCreated()->json('data');
    expect($row)->toMatchArray(['name' => '4 clases', 'sessions' => 4, 'price' => '180000.00', 'currency' => 'COP', 'per_session' => '45000.00', 'valid_days' => 90, 'return_hours' => 24,
        'book_after_expiry' => false, 'on_page' => true, 'on_chat' => true, 'state' => 'on_sale', 'issue' => null, 'sold' => 0, 'in_use' => 0])
        ->and($row['services'][0])->toMatchArray(['id' => $this->service->publicId(), 'name' => 'Clase de yoga', 'active' => true]);
    $preview = $this->postJson("{$this->base}/packages/preview", ['service_ids' => $this->body['service_ids'], 'sessions' => 4, 'price' => 180000])->assertOk()->json();
    expect($preview['per_session'])->toBe('45000.00')->and($preview['savings'])->toBe($row['savings'])->not->toBeNull();

    $one = "{$this->base}/packages/{$row['id']}";
    $this->patchJson($one, ['valid_days' => null, 'return_hours' => null, 'price' => '200000', 'on_page' => false])->assertOk()
        ->assertJsonPath('data.valid_days', null)->assertJsonPath('data.return_hours', null)->assertJsonPath('data.per_session', '50000.00')->assertJsonPath('data.savings', null)->assertJsonPath('data.name', '4 clases');
    foreach ([['pause', 'paused'], ['resume', 'on_sale'], ['archive', 'archived'], ['restore', 'paused']] as [$do, $state]) {
        $this->postJson("{$one}/state", ['state' => $do])->assertOk()->assertJsonPath('data.state', $state);
    }
    $this->postJson("{$one}/state", ['state' => 'archive'])->assertOk();
    $this->postJson("{$one}/state", ['state' => 'resume'])->assertUnprocessable()->assertJsonValidationErrorFor('state');
    $this->getJson("{$this->base}/packages")->assertOk()->assertJsonPath('can_manage', true)->assertJsonPath('currency', 'COP')->assertJsonPath('data.0.id', $this->package->publicId())->assertJsonPath('data.1.state', 'archived');
    $this->deleteJson($one)->assertOk()->assertJsonPath('deleted', true);
    expect(($this->audits)())->toBe(['package.created', 'package.updated', 'package.paused', 'package.resumed', 'package.archived', 'package.restored', 'package.archived', 'package.deleted']);

    // Uno que ya se vendió no se borra.
    $p = packageManual($this);
    $this->deleteJson($this->url)->assertOk()->assertJsonPath('deleted', false)->assertJsonPath('data.state', 'archived')->assertJsonPath('data.sold', 1);
    expect(packageOf($p))->toBe(['active', 10]);
});

it('no guarda un paquete que no cuadra', function (array $bad, string $field) {
    $this->actingAs($this->owner)->postJson("{$this->base}/packages", $bad + $this->body)->assertUnprocessable()->assertJsonValidationErrorFor($field);
    expect(bookingIn($this->ws, fn () => BookingPackage::query()->count()))->toBe(1);
})->with([
    'una sola sesión' => [['sessions' => 1], 'sessions'],
    'gratis' => [['price' => 0], 'price'],
    'sin servicios' => [['service_ids' => []], 'service_ids'],
    'un servicio que no existe' => [['service_ids' => ['svc_01HZZZZZZZZZZZZZZZZZZZZZZZ']], 'service_ids'],
    'una vigencia que no está en la lista' => [['valid_days' => 45], 'valid_days'],
    'sin decir cuándo vence' => [['valid_days' => 'x'], 'valid_days'],
    'un plazo raro' => [['return_hours' => 5000], 'return_hours'],
]);

it('vender por un enlace: lo crea una vez y, si se pide, lo manda por su chat', function () {
    $this->actingAs($this->marketing);
    $first = $this->postJson("{$this->url}/sell", ['contact' => $this->ana->publicId()])->assertCreated()->json();
    expect($first['data'])->toMatchArray(['status' => 'pending', 'total' => 10, 'left_text' => null, 'price' => '450000.00'])->and($first['link'])->toMatchArray(['status' => 'pending', 'amount' => '450000.00'])
        ->and($first['data']['link']['id'])->toBe($first['link']['id'])->and($first['data']['contact']['name'])->toBe('Ana Ruiz');
    $this->postJson("{$this->url}/sell", ['contact' => $this->ana->publicId()])->assertOk()->assertJsonPath('link.id', $first['link']['id']);

    // Con `send` y sin chat, el enlace queda para pasarlo por otro medio.
    $this->postJson("{$this->url}/sell", ['contact' => $this->ana->publicId(), 'send' => true])->assertUnprocessable()->assertJsonValidationErrorFor('client_id');
    $this->postJson("{$this->url}/sell", ['contact' => $this->ana->publicId(), 'send' => true, 'client_id' => (string) Str::uuid()])->assertUnprocessable()
        ->assertJsonPath('reason', 'no_chat')->assertJsonPath('link.id', $first['link']['id']);
    $chat = bookingIn($this->ws, fn () => paidChat($this, $this->ana));
    $this->postJson("{$this->url}/sell", ['contact' => $this->ana->publicId(), 'send' => true, 'client_id' => (string) Str::uuid()])->assertCreated()
        ->assertJsonPath('status', 'queued')->assertJsonPath('link.id', $first['link']['id'])->assertJsonPath('data.id', $first['data']['id']);
    expect(last($this->mailer->dispatched)->context['text'])->toContain('10 clases de yoga')->toContain('$450.000')->toContain($first['link']['url'])
        ->and(bookingIn($this->ws, fn () => [PaymentLink::query()->count(), PaymentLink::query()->sole()->conversation_id]))->toBe([1, $chat->id]);

    $mine = $this->getJson("{$this->base}/packages/for/{$this->ana->publicId()}")->assertOk()->json();
    expect($mine['data'])->toHaveCount(1)->and($mine['data'][0]['status'])->toBe('pending')->and($mine['can_manage'])->toBeFalse();
    bookingIn($this->ws, fn () => $this->package->forceFill(['active' => false])->save());
    $this->postJson("{$this->url}/sell", ['contact' => $this->luis->publicId()])->assertUnprocessable()->assertJsonValidationErrorFor('status');
});

it('registrar una compra: hoy cuenta; una de antes, solo si se dice; lo que no se cobró, quien administra', function () {
    $register = fn (array $more = []) => $this->postJson("{$this->url}/register", $more + ['contact' => $this->ana->publicId(), 'amount' => 450000, 'method' => 'cash']);
    $this->actingAs($this->marketing);
    $key = (string) Str::uuid();
    $made = $register(['already_used' => 3, 'note' => 'Vino en persona', 'client_id' => $key])->assertCreated()->json('data');
    expect($made)->toMatchArray(['status' => 'active', 'total' => 10, 'used' => 3, 'available' => 7, 'left_text' => 'Te quedan 7 de 10.', 'counts' => true, 'manual' => true, 'method' => 'efectivo']);
    $register(['already_used' => 3, 'client_id' => $key])->assertOk()->assertJsonPath('data.id', $made['id']);
    foreach ([['counts' => false], ['amount' => 0]] as $free) {
        $register($free)->assertUnprocessable()->assertJsonValidationErrorFor(array_key_first($free));
    }
    $register(['method' => 'bitcoin'])->assertUnprocessable()->assertJsonValidationErrorFor('method');
    $register(['already_used' => 10])->assertUnprocessable();
    expect(packageMoney($this))->toBe('450000.00');

    $this->actingAs($this->owner);
    $register(['paid_on' => '2026-12-20'])->assertCreated()->assertJsonPath('data.counts', false);
    $register(['amount' => 0])->assertCreated()->assertJsonPath('data.counts', false);
    expect(packageMoney($this))->toBe('450000.00')->and(packageCharges($this))->toHaveCount(1);
});

it('los vendidos: por estado, por paquete, por persona y de a página', function () {
    $this->actingAs($this->owner);
    bookingIn($this->ws, fn () => $this->luis->forceFill(['name_prefix_bidx' => IdentityResolver::namePrefixes($this->ws->id, 'Luis Mora')])->save());
    $other = packageFor($this, ['name' => '4 clases', 'sessions' => 4, 'price' => '180000']);
    $fresh = packageManual($this);
    $used = packageManual($this, ['alreadyUsed' => 2, 'expiresOn' => CarbonImmutable::parse('2027-01-12')], $other, $this->luis);
    packageLink($this, $other);
    $list = fn (string $query = '') => $this->getJson("{$this->base}/package-purchases?{$query}")->assertOk()->json();
    $ids = fn (array $body) => array_column($body['data'], 'id');
    expect($ids($list()))->toBe([$used->publicId(), $fresh->publicId()])
        ->and($list()['counts'])->toBe(['all' => 2, 'active' => 2, 'expiring' => 1, 'unused' => 1, 'finished' => 0, 'pending' => 1, 'refunded' => 0])
        ->and($ids($list('state=expiring')))->toBe([$used->publicId()])->and($ids($list('state=unused')))->toBe([$fresh->publicId()])
        ->and($ids($list('q=Luis')))->toBe([$used->publicId()])->and($ids($list('package='.$this->package->publicId())))->toBe([$fresh->publicId()])
        ->and($list('state=pending')['data'][0]['link'])->toMatchArray(['status' => 'pending'])
        ->and($list()['data'][0])->toMatchArray(['available' => 2, 'used' => 2, 'total' => 4, 'expires_text' => 'Vence el 12 de enero.'])->and($list()['data'][0]['contact']['name'])->toBe('Luis Mora');
    foreach (range(1, 30) as $i) {
        packageManual($this);
    }
    $page = $list();
    expect($page['data'])->toHaveCount(30)->and($list('cursor='.$page['next_cursor'])['data'])->toHaveCount(2)->and($list('cursor='.$page['next_cursor'])['next_cursor'])->toBeNull();
    // Con un estado, la segunda página sigue donde iba, sin repetir ni saltarse ninguno.
    bookingIn($this->ws, fn () => PackagePurchase::query()->where('status', 'active')->update(['expires_at' => CarbonImmutable::parse('2027-01-16 04:59:59')]));
    bookingIn($this->ws, fn () => PackagePurchase::query()->where('status', 'active')->orderBy('id')->limit(1)->update(['expires_at' => null]));
    foreach (['active', 'expiring', 'unused'] as $state) {
        $first = $list("state={$state}");
        $second = $first['next_cursor'] !== null ? $list("state={$state}&cursor={$first['next_cursor']}") : ['data' => []];
        expect(count(array_unique([...$ids($first), ...$ids($second)])))->toBe($first['counts'][$state], $state);
    }
    $this->getJson("{$this->base}/package-purchases?state=otro")->assertUnprocessable();
});

it('arreglar una compra: ajustar, cambiar el vencimiento y devolver, con su motivo, su historia y su registro', function () {
    $this->actingAs($this->owner);
    $p = packageManual($this);
    $url = ($this->purchase)($p);
    $a = packageAppointment($this, packageBook($this));
    $detail = $this->getJson($url)->assertOk()->json('data');
    expect($detail)->toMatchArray(['total' => 10, 'used' => 1, 'available' => 9, 'can_manage' => true, 'sold_by' => $this->marketing->name])
        ->and(array_map(fn ($m) => [$m['kind'], $m['amount']], $detail['movements']))->toBe([['purchase', 10], ['use', -1]])
        ->and($detail['appointments'][0])->toMatchArray(['id' => $a->publicId(), 'spent' => true, 'returnable' => false, 'service' => 'Clase de yoga'])
        ->and($detail['refund'])->toBe(['suggested' => '405000.00', 'max' => '450000.00', 'returned' => '0.00', 'currency' => 'COP', 'scheduled' => 1]);

    $this->postJson("{$url}/adjust", ['amount' => 2])->assertUnprocessable()->assertJsonValidationErrorFor('reason');
    $this->postJson("{$url}/adjust", ['amount' => 2, 'reason' => 'Cortesía', 'expected' => 5])->assertUnprocessable()->assertJsonValidationErrorFor('status'); // cambió mientras miraba
    $this->postJson("{$url}/adjust", ['amount' => 2, 'reason' => 'Cortesía', 'expected' => 9])->assertOk()->assertJsonPath('data.available', 11)->assertJsonPath('data.total', 12);
    $this->postJson("{$url}/adjust", ['amount' => -20, 'reason' => 'Error'])->assertUnprocessable()->assertJsonValidationErrorFor('status');

    $this->postJson("{$url}/expiry", ['until' => '2027-06-30', 'reason' => 'Estuvo de viaje'])->assertOk()->assertJsonPath('data.expires_at', '2027-07-01T04:59:59Z')->assertJsonPath('data.expires_text', 'Vence el 30 de junio.');
    $this->postJson("{$url}/expiry", ['until' => '2026-01-01', 'reason' => 'x'])->assertUnprocessable();
    $this->postJson("{$url}/expiry", ['until' => null, 'reason' => 'Sin fecha'])->assertOk()->assertJsonPath('data.expires_at', null);

    $this->postJson("{$url}/refund", ['amount' => 900000])->assertUnprocessable()->assertJsonValidationErrorFor('amount');
    $closed = $this->postJson("{$url}/refund", ['amount' => 100000, 'reason' => 'Se mudó'])->assertOk()->json('data');
    expect($closed)->toMatchArray(['status' => 'refunded', 'available' => 0, 'refund' => null])->and($closed['refunded']['amount'])->toBe('100000.00')->and(packageMoney($this))->toBe('350000.00');
    $this->postJson("{$url}/refund", ['amount' => 100000])->assertUnprocessable();
    expect(array_values(array_unique(($this->audits)())))->toContain('package.adjusted', 'package.expiry', 'package.refunded');
});

it('devolver la sesión de una cita: solo si no asistió o canceló tarde, una vez', function () {
    $this->actingAs($this->owner);
    $p = packageManual($this);
    $a = packageAppointment($this, packageBook($this));
    $back = "{$this->base}/appointments/{$a->publicId()}/package-return";
    $this->postJson($back, ['reason' => 'Se enfermó'])->assertUnprocessable()->assertJsonValidationErrorFor('status');
    $this->travelTo($this->at->addDay());
    bookingIn($this->ws, fn () => app(ChangeAppointment::class)->mark($this->ws, $a, 'no_show'));
    $this->getJson("{$this->base}/appointments/{$a->publicId()}")->assertOk()->assertJsonPath('package.can_return', true)->assertJsonPath('package.position', 'Es la 1 de 10 de tu paquete.')->assertJsonPath('payment', null);
    $this->actingAs($this->marketing)->postJson($back, ['reason' => 'x'])->assertForbidden();
    $this->actingAs($this->owner)->postJson($back, ['reason' => 'Se enfermó'])->assertOk()->assertJsonPath('data.available', 10);
    $this->postJson($back, ['reason' => 'Otra vez'])->assertUnprocessable();
    $this->getJson("{$this->base}/appointments/{$a->publicId()}")->assertJsonPath('package.returned', true)->assertJsonPath('package.position', null);
    // Una cita que no es de un paquete.
    $plain = packageAppointment($this, packageBook($this, $this->at->addDays(2), contact: $this->luis));
    $this->postJson("{$this->base}/appointments/{$plain->publicId()}/package-return", ['reason' => 'x'])->assertNotFound();
    expect(packageOf($p))->toBe(['active', 10])->and(($this->audits)('package.returned'))->toHaveCount(1);
});

it('agendar desde el panel: dice qué paquete usa, y se puede agendar sin usarlo', function () {
    $this->actingAs($this->owner);
    $p = packageManual($this, ['expiresOn' => CarbonImmutable::parse('2027-01-08')]);
    $rows = collect($this->getJson("{$this->base}/services/for/{$this->ana->publicId()}")->assertOk()->json('data'));
    expect($rows->firstWhere('service.id', $this->service->publicId())['decision']['package'])->toMatchArray(['id' => $p->publicId(), 'name' => '10 clases de yoga', 'left_text' => 'Te quedan 10 de 10.', 'available' => 10, 'bookable_until' => '2027-01-09T04:59:59Z']);
    $book = fn (CarbonImmutable $at, array $more = []) => $this->postJson("{$this->base}/appointments", $more + ['contact_id' => $this->ana->publicId(), 'service_id' => $this->service->publicId(), 'start' => $at->utc()->toIso8601ZuluString()]);
    $book($this->at)->assertSuccessful();
    $book($this->at->addDay(), ['use_package' => false])->assertSuccessful();
    expect(packageOf($p))->toBe(['active', 9])->and(array_map(fn ($a) => $a->payment_status, paidAppointments($this)))->toBe(['package', null]);
    $book($this->at->addDays(6))->assertUnprocessable()->assertJsonPath('reason', 'package_expires')->assertJsonPath('message', 'El paquete de Ana vence antes de esa fecha.');
});

it('quién puede: el equipo vende a las personas que ve; solo quien administra crea y arregla; quien solo mira, nada', function () {
    $p = packageManual($this);
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->actingAs($agent);
    $this->getJson("{$this->base}/packages")->assertOk()->assertJsonPath('can_manage', false);
    foreach ([['get', "{$this->base}/packages/for/{$this->ana->publicId()}", []], ['post', "{$this->url}/sell", ['contact' => $this->ana->publicId()]],
        ['post', "{$this->url}/register", ['contact' => $this->ana->publicId(), 'amount' => 1, 'method' => 'cash']], ['get', ($this->purchase)($p), []]] as [$verb, $path, $body]) {
        $this->json($verb, $path, $body)->assertNotFound();
    }
    $this->getJson("{$this->base}/package-purchases")->assertOk()->assertJsonPath('data', [])->assertJsonPath('counts.all', 0);
    bookingIn($this->ws, fn () => paidChat($this, $this->ana)->forceFill(['assignee_id' => $agent->id])->save());
    $this->getJson("{$this->base}/package-purchases")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('counts.all', 1);
    $this->getJson(($this->purchase)($p))->assertOk()->assertJsonPath('data.can_manage', false);
    $this->postJson("{$this->url}/sell", ['contact' => $this->ana->publicId()])->assertCreated();

    foreach ([$agent, $this->marketing] as $user) {
        $this->actingAs($user);
        $this->postJson("{$this->base}/packages", $this->body)->assertForbidden();
        $this->patchJson($this->url, ['price' => 1])->assertForbidden();
        $this->deleteJson($this->url)->assertForbidden();
        $this->postJson("{$this->url}/state", ['state' => 'pause'])->assertForbidden();
        $this->postJson("{$this->base}/packages/preview", $this->body)->assertForbidden();
        foreach ([['adjust', ['amount' => 1, 'reason' => 'x']], ['expiry', ['until' => null, 'reason' => 'x']], ['refund', ['amount' => 0]]] as [$path, $body]) {
            $this->postJson(($this->purchase)($p).'/'.$path, $body)->assertForbidden();
        }
    }
    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer);
    $this->actingAs($viewer)->postJson("{$this->url}/sell", ['contact' => $this->ana->publicId()])->assertForbidden();
    expect(packageOf($p))->toBe(['active', 10]);
});

it('un paquete y un servicio con IVA lo dicen donde se ve el precio, y se cobra lo mismo', function () {
    $this->actingAs($this->owner)->patchJson($this->url, ['plus_tax' => true])->assertOk()->assertJsonPath('data.plus_tax', true)->assertJsonPath('data.price', '450000.00')->assertJsonPath('data.per_session', '45000.00');
    $this->patchJson("{$this->base}/services/{$this->service->publicId()}", ['plus_tax' => true])->assertOk()->assertJsonPath('plus_tax', true)->assertJsonPath('price', '50000.00');
    $page = $this->get('/p/'.$this->ws->publicId().'/reservar')->assertOk()->getContent();
    expect($page)->toContain('+ IVA')->toContain('$450.000')
        // El enlace para pagarlo cobra el precio que puso el negocio, sin sumarle nada.
        ->and((string) packageLink($this)->link->amount)->toBe('450000.00');
    // Cambiar otra cosa no quita la marca.
    $this->actingAs($this->owner)->patchJson($this->url, ['name' => 'Diez clases'])->assertOk()->assertJsonPath('data.plus_tax', true);
});
