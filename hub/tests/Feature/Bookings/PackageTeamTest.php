<?php

use App\Domain\Bookings\Packages\PackageLedger;
use App\Domain\Bookings\Packages\PurchaseList;
use App\Domain\Flows\Engine\RunState;
use App\Domain\Flows\Graph\Graph;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Flows\Support\TemplateContext;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Webhooks\Support\WebhookEvents;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\AuditLog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;

require_once __DIR__.'/PackageFixtures.php';
require_once __DIR__.'/../Api/ApiHelpers.php';

/*
 * Los paquetes para el equipo (0.83.0, docs/diseno/paquetes-sesiones.md §5): el archivo de los vendidos, «Vendido en paquetes», la historia
 * de la persona, la API pública, los webhooks y los datos para las automatizaciones.
 */
beforeEach(function () {
    packageSetup($this);
    $this->csv = function (string $query = ''): array {
        $text = $this->actingAs($this->owner)->get("{$this->base}/package-purchases/export?{$query}")->assertOk()->streamedContent();
        $rows = array_map(fn (string $line) => str_getcsv($line, ',', '"', ''), array_values(array_filter(explode("\n", ltrim($text, "\xEF\xBB\xBF")))));
        $head = array_shift($rows);

        return array_map(fn (array $r) => array_combine($head, $r), $rows);
    };
});

it('el archivo trae las mismas filas y cifras de la pantalla, sin fórmulas', function () {
    bookingIn($this->ws, fn () => $this->luis->forceFill(['first_name' => '=HYPERLINK("x")', 'last_name' => null])->save());
    $ana = packageBought($this);
    packageBook($this);
    $luis = packageManual($this, ['alreadyUsed' => 4, 'method' => 'transfer', 'note' => '+57 pagó en caja'], null, $this->luis);
    bookingIn($this->ws, fn () => app(PackageLedger::class)->refund($luis, '270000', $this->owner->id));
    $rows = ($this->csv)();
    expect(array_column($rows, 'id'))->toEqualCanonicalizing([$ana->publicId(), $luis->publicId()]);
    $byId = array_column($rows, null, 'id');
    expect($byId[$ana->publicId()])->toMatchArray(['paquete' => '10 clases de yoga', 'nombre' => 'Ana Ruiz', 'correo' => 'ana@example.com', 'estado' => 'Vigente', 'sesiones' => '10', 'usadas' => '1', 'disponibles' => '9', 'perdidas' => '0',
        'valor' => '450000.00', 'moneda' => 'COP', 'comprado_el' => '2027-01-04', 'vence' => '2027-04-04', 'cuenta_como_venta' => 'Sí', 'devuelto' => ''])
        ->and($byId[$luis->publicId()])->toMatchArray(['estado' => 'Devuelto', 'usadas' => '4', 'disponibles' => '0', 'perdidas' => '6', 'devuelto' => '270000.00', 'devuelto_el' => '2027-01-04', 'medio_de_pago' => 'transferencia',
            'nombre' => '\'=HYPERLINK("x")', 'nota' => "'+57 pagó en caja", 'lo_vendio' => $this->marketing->name]);

    // Con los filtros de la pantalla, y queda en la auditoría.
    expect(array_column(($this->csv)('state=refunded'), 'id'))->toBe([$luis->publicId()])->and(($this->csv)('state=finished'))->toBe([])
        ->and(($this->csv)('package='.packageFor($this, ['name' => 'Otro'])->publicId()))->toBe([]);
    $log = bookingIn($this->ws, fn () => AuditLog::query()->where('action', 'package.exported')->orderBy('id')->firstOrFail());
    expect((array) $log->getAttribute('changes'))->toMatchArray(['count' => 2, 'state' => 'all']);
});

it('el archivo es de quien puede descargar personas, y quien no ve a alguien no lo ve en la lista', function () {
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $url = "{$this->base}/package-purchases";
    packageManual($this);
    $luis = packageManual($this, [], null, $this->luis);
    foreach ([$this->marketing, $agent] as $user) {
        $this->actingAs($user)->getJson("{$url}/export")->assertForbidden();
    }
    $this->actingAs($agent)->getJson($url)->assertOk()->assertJsonPath('data', [])->assertJsonPath('counts.all', 0);
    $this->getJson("{$url}/{$luis->publicId()}")->assertNotFound();
    // Con un chat de Luis a su cargo, ve el suyo y nada más.
    bookingIn($this->ws, fn () => paidChat($this, $this->luis)->forceFill(['assignee_id' => $agent->id])->save());
    $this->getJson($url)->assertOk()->assertJsonPath('counts.all', 1)->assertJsonPath('data.0.id', $luis->publicId())->assertJsonPath('data.0.contact.phone', fn (string $p) => ! str_contains($p, '7654321'));
    $this->getJson("{$url}/{$luis->publicId()}")->assertOk()->assertJsonPath('data.can_manage', false);
    foreach (['adjust' => ['amount' => 1, 'reason' => 'x'], 'expiry' => ['until' => null, 'reason' => 'x'], 'refund' => ['amount' => 0]] as $do => $body) {
        $this->postJson("{$url}/{$luis->publicId()}/{$do}", $body)->assertForbidden();
    }
});

it('«por vencer» usa los días que muestra la pantalla', function () {
    $in = fn (string $day) => packageManual($this, ['expiresOn' => CarbonImmutable::parse($day)]);
    $soon = $in('2027-01-19'); // le faltan 15 días y unas horas
    $in('2027-01-20');
    $rows = $this->actingAs($this->owner)->getJson("{$this->base}/package-purchases?state=expiring")->assertOk()->assertJsonPath('counts.expiring', 1)->json('data');
    expect(array_column($rows, 'id'))->toBe([$soon->publicId()])->and($rows[0]['expires_in_days'])->toBe(PurchaseList::SOON_DAYS);
});

it('«Vendido en paquetes» va aparte de lo cobrado por citas y solo si se vendió alguno', function () {
    $this->service->forceFill(['payment_mode' => 'before'])->save();
    $metrics = fn ($user = null) => $this->actingAs($user ?? $this->owner)->getJson("{$this->base}/metrics?days=30")->assertOk()->json('payments');
    expect($metrics())->toMatchArray(['collected' => '0.00', 'paid' => 0])->not->toHaveKey('packages');

    // Una cita pagada aparte.
    paidPay($this, paidBook($this, $this->luis, $this->at->addDay())->link, '7001');
    $before = $metrics();
    expect($before)->toMatchArray(['collected' => '50000.00', 'paid' => 1])->not->toHaveKey('packages');

    $p = packageBought($this);
    packageBook($this); // la cita del paquete no suma
    $free = packageManual($this, ['counts' => false], null, $this->luis);
    expect($metrics())->toBe($before + ['packages' => ['count' => 1, 'sold' => '450000.00']])
        ->and($metrics($this->addMember($this->ws, WorkspaceRole::Agent))['packages'])->toBe(['count' => 1, 'sold' => null]);

    // Devolver una parte baja la cifra; devolverlo todo, la quita. En otra moneda no se suma.
    $this->actingAs($this->owner)->postJson("{$this->base}/package-purchases/{$p->publicId()}/refund", ['amount' => 405000])->assertOk();
    expect($metrics()['packages'])->toBe(['count' => 1, 'sold' => '45000.00']);
    bookingIn($this->ws, fn () => PaymentLink::query()->where('package_purchase_id', $p->id)->update(['currency' => 'USD']));
    expect($metrics())->toBe($before)->and($free->refresh()->payment_link_id)->toBeNull();
    $this->travel(31)->days();
    expect($metrics())->not->toHaveKey('packages');
});

it('la historia de la persona cuenta sus paquetes', function () {
    packageManual($this, ['alreadyUsed' => 9]);
    packageBook($this);
    $rows = collect($this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/contacts/{$this->ana->publicId()}/timeline?groups[]=servicios")->assertOk()->json('data'))->keyBy('event');
    expect($rows['package.purchased']['summary'])->toMatchArray(['package' => '10 clases de yoga', 'sessions' => 10, 'total' => '450000.00'])
        ->and($rows['package.used']['summary'])->toMatchArray(['package' => '10 clases de yoga', 'sessions_left' => 0])
        ->and($rows['package.finished']['summary'])->toMatchArray(['package' => '10 clases de yoga'])->not->toHaveKey('sessions');
});

it('la historia dice una sola vez cuánto pagó por enlace y con qué, en palabras', function () {
    packageBought($this);
    $rows = collect($this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/contacts/{$this->ana->publicId()}/timeline?groups[]=servicios")->assertOk()->json('data'))->keyBy('event');
    expect($rows['payment_link.paid']['summary'])->toMatchArray(['total' => '450000.00', 'payment' => 'PSE'])->not->toHaveKey('charge');
});

it('la API pública lista los paquetes y los comprados, y la cita dice cuál usó', function () {
    $off = packageFor($this, ['name' => '4 clases', 'sessions' => 4, 'price' => '180000', 'active' => false, 'valid_days' => null]);
    $p = packageBought($this);
    $a = packageAppointment($this, packageBook($this));
    packageLink($this, null, $this->luis);
    $headers = apiHeaders(apiToken($this->ws, ['appointments:read'])[0]);
    $get = fn (string $path) => $this->getJson('/api/v1/'.$path, $headers);

    $packages = $get('booking-packages')->assertOk()->assertJsonPath('next_cursor', null)->json('data');
    expect(array_column($packages, 'state', 'id'))->toEqual([$off->publicId() => 'paused', $this->package->publicId() => 'on_sale'])
        ->and(collect($packages)->firstWhere('id', $this->package->publicId()))->toMatchArray(['name' => '10 clases de yoga', 'service_ids' => [$this->service->publicId()], 'sessions' => 10, 'price' => '450000.00',
            'currency' => 'COP', 'price_per_session' => '45000.00', 'valid_days' => 90, 'sold' => 1, 'in_use' => 1]);
    $get('booking-packages?state=paused')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $off->publicId());
    $get('booking-packages?state=x')->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed');

    // Los que no se han pagado, solo si se piden.
    $row = $get('package-purchases')->assertOk()->assertJsonCount(1, 'data')->json('data.0');
    expect($row)->toMatchArray(['id' => $p->publicId(), 'contact_id' => $this->ana->publicId(), 'package_id' => $this->package->publicId(), 'status' => 'active', 'sessions_total' => 10, 'sessions_used' => 1, 'sessions_left' => 9,
        'sessions_lost' => 0, 'price' => '450000.00', 'service_ids' => [$this->service->publicId()], 'manual' => false, 'counts_as_sale' => true, 'refunded_amount' => null])->and($row)->not->toHaveKeys(['note', 'contact']);
    $get('package-purchases?status=pending')->assertOk()->assertJsonPath('data.0.contact_id', $this->luis->publicId())->assertJsonPath('data.0.sessions_left', 0);
    foreach (['contact_id='.$this->luis->publicId(), 'package_id='.$off->publicId(), 'contact_id=nada', 'updated_since='.now()->addDay()->toIso8601ZuluString()] as $none) {
        $get('package-purchases?'.$none)->assertOk()->assertJsonCount(0, 'data');
    }
    $get('package-purchases/'.$p->publicId())->assertOk()->assertJsonPath('data', $row);
    $get('package-purchases/pku_01HZZZZZZZZZZZZZZZZZZZZZZZ')->assertNotFound()->assertJsonPath('error.code', 'not_found');

    $get('appointments')->assertOk()->assertJsonPath('data.0.package_purchase_id', $p->publicId())->assertJsonMissingPath('data.0.package');
    $get('appointments/'.$a->publicId())->assertOk()->assertJsonPath('data.package', ['purchase_id' => $p->publicId(), 'name' => '10 clases de yoga', 'session' => 1, 'sessions_total' => 10, 'sessions_left' => 9,
        'expires_at' => $p->expires_at->toIso8601String(), 'returned' => false]);

    // De a página y con el permiso de las citas.
    $other = packageManual($this, [], null, $this->luis);
    $first = $get('package-purchases?limit=1')->assertOk()->assertJsonPath('data.0.id', $other->publicId())->json('next_cursor');
    $get('package-purchases?limit=1&cursor='.$first)->assertOk()->assertJsonPath('data.0.id', $p->publicId())->assertJsonPath('next_cursor', null);
    $this->app['auth']->forgetGuards();
    foreach (['booking-packages', 'package-purchases', 'package-purchases/'.$p->publicId()] as $path) {
        $this->getJson('/api/v1/'.$path, apiHeaders(apiToken($this->ws, ['payments:read'])[0]))->assertForbidden();
    }
});

it('los webhooks avisan de los paquetes, sin datos de la persona', function () {
    expect(WebhookEvents::isValidPattern('package.*'))->toBeTrue()->and(WebhookEvents::isValidPattern('package.used'))->toBeTrue()->and(WebhookEvents::isValidPattern('package.changed'))->toBeFalse();
    Http::fake(['hooks.ejemplo.test/*' => Http::response('ok', 200)]);
    $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/webhooks", ['name' => 'CRM', 'url' => 'https://hooks.ejemplo.test/igr', 'events' => ['package.*'], 'include_pii' => false])->assertCreated();
    $p = packageManual($this, ['alreadyUsed' => 9]);
    packageBook($this);
    $sent = Http::recorded(fn ($r) => str_contains($r->url(), 'hooks.ejemplo.test'))->map(fn (array $pair) => (array) json_decode($pair[0]->body(), true))->keyBy('event');
    expect($sent->keys()->all())->toEqualCanonicalizing(['package.purchased', 'package.used', 'package.finished'])
        ->and($sent['package.purchased']['contact_id'])->toBe($this->ana->publicId())
        ->and($sent['package.purchased']['data'])->toMatchArray(['purchase_id' => $p->publicId(), 'package_name' => '10 clases de yoga', 'sessions' => 10, 'amount' => '450000.00', 'currency' => 'COP', 'manual' => true])
        ->and($sent['package.used']['data'])->toMatchArray(['sessions_left' => 0])->and(json_encode($sent->all()))->not->toContain('ana@example.com');
});

it('una automatización de paquetes manda en sus mensajes lo que le queda hoy', function () {
    $p = packageManual($this);
    packageBook($this);
    $state = fn (string $trigger, string $id) => bookingIn($this->ws, fn () => TemplateContext::build(new RunState(
        $this->ws, new Flow, (new FlowRun)->forceFill(['workspace_id' => $this->ws->id, 'context' => ['trigger' => $trigger, 'props' => ['purchase_id' => $id, 'sessions_left' => 10]]]), Graph::fromArray(['nodes' => [], 'edges' => []]), $this->ana, 1, null, CarbonImmutable::now())));
    expect($state('package.expiring', $p->publicId())['paquete'])->toBe(['nombre' => '10 clases de yoga', 'sesiones' => '10', 'quedan' => '9', 'vence' => '4 de abril'])
        ->and($state('appointment.booked', $p->publicId()))->not->toHaveKey('paquete');
});

it('la tarjeta de una persona y la ficha de su cita traen las cifras hechas', function () {
    $card = fn ($contact) => $this->actingAs($this->owner)->getJson("{$this->base}/packages/for/{$contact->publicId()}")->assertOk();
    $card($this->luis)->assertJsonPath('data', [])->assertJsonPath('has_packages', true);
    packageManual($this, ['alreadyUsed' => 3]);
    $a = packageAppointment($this, packageBook($this));
    $url = "{$this->base}/appointments/{$a->publicId()}";
    $this->actingAs($this->owner)->getJson($url)->assertOk()->assertJsonPath('payment_status', 'package')->assertJsonPath('payment', null)->assertJsonPath('balance', null)
        ->assertJsonPath('package.session', 4)->assertJsonPath('package.total', 10)->assertJsonPath('package.available', 6)->assertJsonPath('package.returned', false);

    // Si la cancela el negocio, la sesión vuelve y ya no tiene número.
    $this->postJson("{$url}/cancel")->assertOk();
    $this->getJson($url)->assertOk()->assertJsonPath('package.session', null)->assertJsonPath('package.available', 7)->assertJsonPath('package.returned', true);

    // Sin nada que vender, la tarjeta de quien no tiene ninguno no sale; quien ya compró conserva la suya.
    bookingIn($this->ws, fn () => $this->package->forceFill(['archived_at' => now()])->save());
    $card($this->luis)->assertJsonPath('has_packages', false);
    $card($this->ana)->assertJsonPath('has_packages', false)->assertJsonCount(1, 'data');
});
