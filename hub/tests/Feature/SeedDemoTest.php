<?php

use App\Domain\Campaigns\Audience\AudienceReach;
use App\Domain\Commerce\Models\Order;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Demo\DemoStoreConsents;
use App\Support\Demo\DemoStoreGenerator;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

it('genera la tienda demo por el pipeline y concilia al 100%', function () {
    $this->useIngestInfrastructure();

    $this->artisan('igr:seed-demo', ['--customers' => 60, '--orders' => 300, '--process' => true])
        ->expectsOutputToContain('Conciliación: coincide al 100%.')
        ->assertSuccessful();

    $ws = Workspace::query()->where('name', 'Pinturas Demo')->firstOrFail();
    app(CurrentWorkspace::class)->run($ws, function () {
        expect(Order::query()->count())->toBe(300)
            ->and(Order::query()->where('is_cod', true)->count())->toBeGreaterThan(20)
            ->and(Order::query()->distinct()->pluck('status')->sort()->values()->all())->toContain('completed', 'cancelled', 'failed')
            ->and(Contact::query()->count())->toBeGreaterThan(60)
            ->and(Contact::query()->where('orders_count', '>=', 2)->count())->toBeGreaterThan(5);
    });
    expect(DB::table('ingest_rejections')->count())->toBe(0)
        // Sin plan quedaría en el gratuito (S3): la demo lleva el plan Pro.
        ->and(DB::table('accounts')->where('id', $ws->account_id)->value('plan_id'))->toBe('tienda_pro');

    // Es determinista e idempotente: volver a correrlo no duplica nada.
    $this->artisan('igr:seed-demo', ['--customers' => 60, '--orders' => 300, '--process' => true])->assertSuccessful();
    expect(app(CurrentWorkspace::class)->run($ws, fn () => Order::query()->count()))->toBe(300);
});

it('la tienda demo trae los consentimientos del checkout de una parte de sus compradores, con su prueba (0.59.0)', function () {
    $this->useIngestInfrastructure();

    $this->artisan('igr:seed-demo', ['--customers' => 60, '--orders' => 300, '--months' => 3, '--browsing' => 'none', '--process' => true])
        ->expectsOutputToContain('Consentimientos del checkout:')
        ->assertSuccessful();

    $ws = Workspace::query()->where('name', 'Pinturas Demo')->firstOrFail();
    $consents = fn () => DB::table('contact_consents')->where('workspace_id', $ws->id);
    $buyers = DB::table('contacts')->where('workspace_id', $ws->id)->where('orders_count', '>', 0)->count();
    $email = $consents()->where('channel', 'email')->count();
    $whatsapp = $consents()->where('channel', 'whatsapp')->count();

    // Creíble: una parte, no todos; siempre por las casillas del checkout, de marketing y con la versión del texto.
    expect($email)->toBeGreaterThan((int) floor($buyers * 0.25))->toBeLessThan((int) ceil($buyers * 0.7))
        ->and($whatsapp)->toBeGreaterThan(0)->toBeLessThan($buyers)
        ->and($consents()->distinct()->pluck('source')->all())->toBe(['checkout'])
        ->and($consents()->where('purpose', 'marketing')->where('status', 'granted')->where('legal_text_version', DemoStoreConsents::TEXT_VERSION)->count())->toBe($email + $whatsapp)
        // Solo a compradores, y WhatsApp solo a quien dejó teléfono.
        ->and($consents()->whereNotIn('contact_id', DB::table('contacts')->where('workspace_id', $ws->id)->where('orders_count', '>', 0)->select('id'))->count())->toBe(0)
        ->and($consents()->where('channel', 'whatsapp')->whereIn('contact_id', DB::table('contacts')->where('workspace_id', $ws->id)->whereNull('phone_bidx')->select('id'))->count())->toBe(0);

    // La prueba, como la del sitio: el evento y el pedido de su compra más reciente, y la página del pago.
    $event = DB::table('consent_events')->where('workspace_id', $ws->id)->where('channel', 'email')->first();
    $evidence = json_decode((string) $event->evidence, true);
    $order = DB::table('orders')->where('workspace_id', $ws->id)->where('contact_id', $event->contact_id)->orderByDesc('created_at')->first();
    expect($event->action)->toBe('granted')
        ->and($evidence)->toMatchArray(['event' => 'order.created', 'order_id' => $order->external_id, 'page_url' => 'https://demo.tienda.co/finalizar-compra/'])
        ->and($evidence['event_id'])->toBeString()
        ->and(CarbonImmutable::parse($event->occurred_at)->equalTo(CarbonImmutable::parse($order->created_at)))->toBeTrue();

    // Una campaña a todos los contactos ya tiene a quién llegar.
    $reach = app(CurrentWorkspace::class)->run($ws, fn () => app(AudienceReach::class)->handle($ws, ['all_contacts' => true]));
    expect($reach['channels']['email']['consented'])->toBe($email)
        ->and($reach['channels']['whatsapp']['consented'])->toBe($whatsapp);

    // Repetirlo no crea otra prueba.
    $proofs = DB::table('consent_events')->where('workspace_id', $ws->id)->count();
    $this->artisan('igr:seed-demo', ['--customers' => 60, '--orders' => 300, '--months' => 3, '--browsing' => 'none', '--process' => true])->assertSuccessful();
    expect(DB::table('consent_events')->where('workspace_id', $ws->id)->count())->toBe($proofs)
        ->and($consents()->count())->toBe($email + $whatsapp);
});

it('no genera pedidos posteriores a la fecha de corte', function () {
    $until = CarbonImmutable::parse('2026-11-18 09:00:00', 'America/Bogota');
    $gen = new DemoStoreGenerator('st_01JD3QG7Y2V8K6N4M5P9R0S1T2', $until, 1, 3);
    foreach ($gen->events(20, 400) as $event) {
        if ($event['event'] === 'order.created') {
            expect(CarbonImmutable::parse($event['occurred_at'])->lessThanOrEqualTo($until))->toBeTrue();
        }
    }
});
