<?php

use App\Analytics\Semantic\MetricQuery;
use App\Analytics\Semantic\MetricQueryRunner;
use App\Analytics\Semantic\Period;
use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\PackageMovement;
use App\Domain\Bookings\Models\PackagePurchase;
use App\Domain\Bookings\Packages\PackagePrices;
use App\Domain\Contacts\Actions\MergeContacts;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Privacy\Actions\DeleteContactData;
use App\Domain\Privacy\Actions\ExportContactData;
use App\Domain\Privacy\Support\ContactDataPdf;
use App\Domain\Workspaces\Actions\PurgeClosedWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

require_once __DIR__.'/PackageFixtures.php';
require_once __DIR__.'/BookingRulesFixtures.php';
require_once __DIR__.'/../Api/ApiHelpers.php';

/*
 * Lo que rodea a un paquete (0.83.0, docs/diseno/paquetes-sesiones.md §3, §6.1 y §7): el dinero cuenta una sola vez, al vender; quien
 * mira el pago de una cita sabe qué es «con paquete»; la tarea de cada hora; y unir, exportar y borrar los datos de la persona.
 */
beforeEach(function () {
    packageSetup($this);
    $this->month = [CarbonImmutable::now()->startOfMonth(), CarbonImmutable::now()->addDays(20)];
    $this->manage = function (Appointment $a): string {
        $site = DB::table('sites')->where('workspace_id', $this->ws->id)->value('public_key');

        return '/p/'.$site.'/cita/'.$a->manage_token;
    };
});

it('el dinero de un paquete cuenta una vez, al venderlo: sus citas no suman en ningún lado', function () {
    $this->service->forceFill(['payment_mode' => 'before'])->save();
    $p = packageBought($this);
    $snapshot = function (): array {
        $money = app(MoneyGenerated::class);
        $by = $money->forWorkspace($this->ws, ...$this->month);
        $metrics = $this->actingAs($this->owner)->getJson("{$this->base}/metrics")->assertOk()->json('payments');
        $links = app(MetricQueryRunner::class)->run($this->ws, new MetricQuery(['links_revenue'], [], Period::make('America/Bogota', '2027-01-01', '2027-01-20')));
        $profile = $this->getJson("/api/w/{$this->ws->publicId()}/contacts/{$this->ana->publicId()}")->assertOk()->json();

        return ['store' => $by['store_total'], 'orders' => $by['store_orders'], 'modules' => collect($by['modules'])->map(fn ($m) => (array) $m)->where('orders', '>', 0)->pluck('revenue', 'module')->all(),
            'agenda' => [$metrics['paid'], $metrics['collected'], $metrics['due']], 'links' => $links['totals']['links_revenue'],
            'profile' => json_encode(data_get($profile, 'data.stats') ?? data_get($profile, 'stats') ?? [data_get($profile, 'data.charges_count'), data_get($profile, 'data.charges_total')]),
            'leads' => bookingIn($this->ws, fn () => DB::table('leads')->where('workspace_id', $this->ws->id)->count())];
    };
    $sold = $snapshot();
    expect($sold['store'])->toBe('450000.00')->and($sold['orders'])->toBe(1)->and($sold['links'])->toEqual(450000)->and($sold['agenda'])->toBe([0, '0.00', '0.00']);
    expect(array_values($sold['modules']))->toBe(['450000.00']);

    [$a, $b] = [packageAppointment($this, packageBook($this)), packageAppointment($this, packageBook($this, $this->at->addDay()))];
    $this->travelTo($this->at->addDays(2));
    foreach ([[$a, 'complete'], [$b, 'no-show']] as [$appointment, $action]) {
        $this->actingAs($this->owner)->postJson("{$this->base}/appointments/{$appointment->publicId()}/{$action}")->assertOk();
    }
    expect($snapshot())->toBe($sold)->and(packageOf($p))->toBe(['active', 8]);
});

it('«Cobros» dice que es la compra de un paquete y de quién', function () {
    $p = packageBought($this);
    $row = $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/payments/links?state=all")->assertOk()->assertJsonCount(1, 'data')->json('data.0');
    expect($row['package'])->toBe(['purchase_id' => $p->publicId()])->and($row['paid_amount'])->toBe('450000.00')
        ->and($this->get("/api/w/{$this->ws->publicId()}/payments/links/export?state=all")->assertOk()->streamedContent())->toContain('Compra de un paquete');
});

it('la API pública y los webhooks dicen que la cita es de un paquete, sin dinero', function () {
    Http::fake(['hooks.ejemplo.test/*' => Http::response('ok', 200)]);
    $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/webhooks", ['name' => 'CRM', 'url' => 'https://hooks.ejemplo.test/igr', 'events' => ['appointment.*'], 'include_pii' => false])->assertCreated();
    packageManual($this);
    $a = packageAppointment($this, packageBook($this));
    $token = apiToken($this->ws, ['appointments:read'])[0];
    $row = $this->getJson('/api/v1/appointments/'.$a->publicId(), apiHeaders($token))->assertOk()->json('data');
    expect([$row['payment_status'], $row['paid'], $row['balance_due']])->toBe(['package', null, null]);
    $sent = Http::recorded(fn ($r) => str_contains($r->url(), 'hooks.ejemplo.test'))->map(fn (array $pair) => (array) json_decode($pair[0]->body(), true))->where('event', 'appointment.booked')->last()['data'] ?? [];
    expect($sent)->toHaveKey('appointment_id')->not->toHaveKeys(['total', 'paid_amount', 'balance_due', 'paid']);
});

it('la página de la cita dice antes de cancelar si recupera la sesión, y si el plazo se acabó vuelve a preguntar', function () {
    $p = packageManual($this);
    [$a, $b] = [packageAppointment($this, packageBook($this)), packageAppointment($this, packageBook($this, $this->at->addDays(6)))];
    $this->get(($this->manage)($a))->assertOk()->assertSee('Si la cancelas ahora, recuperas la sesión de tu paquete.')->assertSee('name="sesion" value="1"', false)->assertDontSee('te devolvemos');
    $this->travelTo($this->at->subHours(23));
    $this->post(($this->manage)($a).'/cancelar', ['sesion' => '1'])->assertStatus(409)->assertSee('Ya pasó el plazo: si la cancelas ahora, no recuperas la sesión de tu paquete.')
        ->assertSee('Faltan menos de 24 horas: si la cancelas, no recuperas la sesión de tu paquete.');
    expect($a->refresh()->status)->toBe('booked')->and(packageOf($p))->toBe(['active', 8]);
    $this->post(($this->manage)($a).'/cancelar')->assertRedirect();
    $this->get(($this->manage)($a).'?ok=cancelada')->assertSee('No recuperas la sesión de tu paquete.');
    $this->post(($this->manage)($b).'/cancelar', ['sesion' => '1'])->assertRedirect();
    $this->get(($this->manage)($b).'?ok=cancelada')->assertSee('Recuperaste la sesión. Te quedan 9 de 10.');
    expect(packageOf($p))->toBe(['active', 9]);
});

it('con su enlace personal ve que es con su paquete; en la página pública nadie lo sabe', function () {
    $this->service->forceFill(['payment_mode' => 'before'])->save();
    packageManual($this, ['expiresOn' => CarbonImmutable::parse('2027-01-07')]);
    $site = DB::table('sites')->where('workspace_id', $this->ws->id)->value('public_key');
    [, $token] = bookingAccessLink($this->ws, $this->ana);
    $mine = "/p/{$site}/reservar/mi/{$token}";
    $this->get("{$mine}/clase-de-yoga")->assertOk()->assertSee('Con tu paquete');
    $this->get("/p/{$site}/reservar/clase-de-yoga")->assertOk()->assertDontSee('Con tu paquete');
    // Después de que vence, se le dice hasta cuándo.
    $form = fn (string $at) => ['start' => CarbonImmutable::parse($at, 'America/Bogota')->utc()->toIso8601ZuluString(), 't' => bookingStamp($this->ws)];
    $this->post("{$mine}/clase-de-yoga", $form('2027-01-12 10:00'))->assertStatus(422)->assertSee('Tu paquete vence el 7 de enero. Elige una fecha antes.');
    $this->post("{$mine}/clase-de-yoga", $form('2027-01-06 10:00'))->assertStatus(303);
    $a = paidAppointments($this);
    expect($a)->toHaveCount(1)->and($a[0]->payment_status)->toBe('package');
});

it('cada hora: vence los que pasaron su fecha y avisa los que están por vencer, una sola vez', function () {
    expect(collect(app(Schedule::class)->events())->first(fn ($e) => str_contains((string) $e->command, 'igr:bookings:packages'))?->expression)->toBe('0 * * * *');
    $run = fn (string $out) => $this->artisan('igr:bookings:packages')->expectsOutput($out)->assertSuccessful();
    $soon = packageManual($this, ['expiresOn' => CarbonImmutable::parse('2027-01-20')]);
    $far = packageManual($this, ['expiresOn' => CarbonImmutable::parse('2027-04-30')]);
    $never = packageManual($this, [], packageFor($this, ['name' => 'Sin fecha', 'valid_days' => null]));
    $days = fn () => array_map('intval', array_column($this->chRows($this->ws, "SELECT toString(properties.days_left) AS d FROM events WHERE workspace_id = {workspace_id:UInt32} AND event = 'package.expiring' ORDER BY occurred_at"), 'd'));
    $run('0 vencidos, 0 por vencer, 0 retomados.'); // el día que se compra no avisa
    $this->travelTo(CarbonImmutable::parse('2027-01-05 09:00', 'America/Bogota'));
    $run('0 vencidos, 1 por vencer, 0 retomados.');
    $run('0 vencidos, 0 por vencer, 0 retomados.');
    expect($days())->toBe([15]);
    // Si la tarea no corrió unos días, sale solo el que toca hoy.
    $this->travelTo(CarbonImmutable::parse('2027-01-17 09:00', 'America/Bogota'));
    $run('0 vencidos, 1 por vencer, 0 retomados.');
    expect($days())->toBe([15, 3]);
    $this->travelTo(CarbonImmutable::parse('2027-01-21 00:10', 'America/Bogota'));
    $run('1 vencidos, 0 por vencer, 0 retomados.');
    $run('0 vencidos, 0 por vencer, 0 retomados.');
    expect([packageOf($soon), packageOf($far), packageOf($never)])->toBe([['expired', 0], ['active', 10], ['active', 10]])
        ->and(packageLedgerOf($soon))->toBe([['purchase', 10], ['expire', -10]])
        ->and($this->chRows($this->ws, "SELECT count() AS n FROM events WHERE workspace_id = {workspace_id:UInt32} AND event = 'package.expired'")[0]['n'])->toEqual(1);
});

it('unir dos perfiles lleva los paquetes al que queda, y los usa', function () {
    $p = packageManual($this);
    packageBook($this);
    bookingIn($this->ws, fn () => app(MergeContacts::class)->handle($this->luis, $this->ana, 'manual'));
    expect($p->refresh()->contact_id)->toBe($this->luis->id);
    $a = packageAppointment($this, packageBook($this, $this->at->addDay(), contact: $this->luis->refresh()));
    expect($a->package_purchase_id)->toBe($p->id)->and(packageOf($p))->toBe(['active', 8]);
});

it('exportar los datos los trae con su historia; borrarlos los quita y avisa si queda dinero por devolver', function () {
    $p = packageBought($this);
    packageManual($this, ['alreadyUsed' => 4]);
    packageBook($this);
    $data = bookingIn($this->ws, fn () => app(ExportContactData::class)->handle($this->ws, $this->ana));
    expect($data['packages'])->toHaveCount(2)->and($data['packages'][0])->toMatchArray(['name' => '10 clases de yoga', 'status' => 'active', 'price' => '450000.00', 'currency' => 'COP', 'total' => 10])
        ->and(array_sum(array_column($data['packages'], 'available')))->toBe(15)->and($data['packages'][0]['movements'][0])->toMatchArray(['kind' => 'purchase', 'amount' => 10]);
    $section = collect(bookingIn($this->ws, fn () => ContactDataPdf::view($this->ws, $data))['sections'])->firstWhere('title', 'Paquetes de sesiones');
    expect(json_encode($section, JSON_UNESCAPED_UNICODE))->toContain('10 clases de yoga')->toContain('usadas de 10');

    $money = packageMoney($this);
    $owed = bookingIn($this->ws, fn () => PackagePrices::refund($p->refresh()));
    bookingIn($this->ws, fn () => app(DeleteContactData::class)->handle($this->ws, $this->ana));
    expect(PackagePurchase::withoutWorkspaceScope()->count())->toBe(0)->and(PackageMovement::withoutWorkspaceScope()->count())->toBe(0)
        ->and(bookingIn($this->ws, fn () => PaymentLink::query()->whereNotNull('contact_id')->count()))->toBe(0)
        ->and(packageMoney($this))->toBe($money, 'la venta sigue contando, sin sus datos');
    $notices = packageNotices();
    expect($notices)->toHaveCount(2)->and(implode(' ', $notices))->toContain('$'.number_format((float) $owed, 0, ',', '.'))->not->toContain('Ana');
});

it('borrar un negocio cerrado se lleva sus paquetes y su libro', function () {
    packageManual($this);
    packageBook($this);
    $this->actingAs($this->owner)->postJson('/api/w/'.$this->ws->publicId().'/close', ['confirm_name' => $this->ws->name])->assertOk();
    $this->travel(61)->days();
    expect(app(PurgeClosedWorkspace::class)->handle($this->ws->fresh()))->not->toBeNull();
    foreach (['booking_packages', 'package_purchases', 'package_movements'] as $table) {
        expect(DB::table($table)->count())->toBe(0, $table);
    }
});
