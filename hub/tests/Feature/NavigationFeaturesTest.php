<?php

use App\Domain\Billing\Plans\PlanResolver;
use App\Domain\Sites\Models\Site;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * U2 (docs/auditoria-2026-11.md): /api/me dice qué módulos del plan están activos y qué tipo de negocio es cada
 * espacio de trabajo, para que el menú oculte lo que no aplica.
 */

beforeEach(function () {
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner, 'Pinturas La 14');
});

function meWorkspace(object $test, string $id): array
{
    $ws = collect($test->actingAs($test->owner->fresh())->getJson('/api/me')->assertOk()->json('workspaces'))->firstWhere('id', $id);
    expect($ws)->not->toBeNull();

    return $ws;
}

it('sin plan ni sitios: todos los módulos y el tipo de negocio sin datos', function () {
    $ws = meWorkspace($this, $this->ws->publicId());

    expect($ws['modules'])->toContain('loyalty', 'inbox', 'services', 'bookings', 'quotes')
        ->and($ws['capabilities'])->toBe(['store' => null, 'services' => null, 'can' => null, 'orders' => null]);
});

it('con el plan de tienda de inicio solo salen sus módulos', function () {
    DB::table('accounts')->where('id', $this->ws->account_id)->update(['plan_id' => 'tienda_inicio']);
    app(PlanResolver::class)->refresh($this->ws);

    $ws = meWorkspace($this, $this->ws->publicId());

    expect($ws['modules'])->toEqualCanonicalizing(['onsite', 'reviews', 'ai']);
});

it('una tienda WooCommerce es tienda y no servicios; un WordPress sin tienda es servicios', function () {
    $this->connectedSite($this->ws, 'tienda.co');
    expect(meWorkspace($this, $this->ws->publicId())['capabilities'])->toMatchArray(['store' => true, 'services' => false, 'orders' => true]);

    $other = $this->workspaceFor($this->owner, 'Consultorio Ruiz');
    [$site] = $this->connectedSite($other, 'consultorio.co');
    app(CurrentWorkspace::class)->run($other, fn () => Site::query()->whereKey($site->id)->update(['platform' => 'wordpress']));

    expect(meWorkspace($this, $other->publicId())['capabilities'])->toMatchArray(['store' => false, 'services' => true, 'orders' => false])
        // El otro espacio de trabajo no se contagia.
        ->and(meWorkspace($this, $this->ws->publicId())['capabilities'])->toMatchArray(['store' => true, 'services' => false, 'orders' => true]);
});

it('una tienda con leads sigue siendo tienda (embudo, 0.41.0); una de una industria de servicios también muestra servicios', function () {
    $this->connectedSite($this->ws, 'tienda.co');
    DB::table('leads')->insert([
        'id' => (string) Str::ulid(), 'workspace_id' => $this->ws->id, 'contact_id' => (string) Str::ulid(),
        'origin' => 'form', 'stage' => 'new', 'created_at' => now(), 'updated_at' => now(),
    ]);
    expect(meWorkspace($this, $this->ws->publicId())['capabilities'])->toMatchArray(['store' => true, 'services' => false, 'orders' => true]);

    // Sin tienda, los leads sí dicen que vende servicios.
    $agency = $this->workspaceFor($this->owner, 'Consultores');
    DB::table('leads')->insert([
        'id' => (string) Str::ulid(), 'workspace_id' => $agency->id, 'contact_id' => (string) Str::ulid(),
        'origin' => 'form', 'stage' => 'new', 'created_at' => now(), 'updated_at' => now(),
    ]);
    expect(meWorkspace($this, $agency->publicId())['capabilities'])->toBe(['store' => null, 'services' => true, 'can' => null, 'orders' => null]);

    $spa = $this->workspaceFor($this->owner, 'Spa Bienestar');
    $spa->forceFill(['industry' => 'salud_bienestar'])->save();
    $this->connectedSite($spa, 'spa.co');
    expect(meWorkspace($this, $spa->publicId())['capabilities'])->toMatchArray(['store' => true, 'services' => true, 'orders' => true]);
});

it('un sitio desconectado no cuenta', function () {
    [$site] = $this->connectedSite($this->ws, 'tienda.co');
    app(CurrentWorkspace::class)->run($this->ws, fn () => Site::query()->whereKey($site->id)->update(['status' => Site::STATUS_DISCONNECTED]));

    expect(meWorkspace($this, $this->ws->publicId())['capabilities'])->toBe(['store' => null, 'services' => null, 'can' => null, 'orders' => null]);
});

/*
 * Rediseño v2 §3 (docs/diseno/rediseno-v2.md): señales baratas para los «bloqueos que enseñan» del panel.
 */
it('dice si la web y los canales están conectados', function () {
    config(['igr-connections.google.client_id' => '']);
    expect(meWorkspace($this, $this->ws->publicId())['connections'])->toBe(['site' => 'none', 'channels' => [], 'payments' => false, 'charges' => false, 'sheets' => false, 'cases' => false]);

    [$site] = $this->connectedSite($this->ws, 'tienda.co');
    // 0.90.0: con los datos de Google en la plataforma, las listas ofrecen «Guardar en una hoja».
    config(['igr-connections.google.client_id' => 'demo.apps.googleusercontent.com', 'igr-connections.google.client_secret' => 'secreto']);
    DB::table('channel_accounts')->insert([
        ['id' => (string) Str::ulid(), 'workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'Ventas', 'status' => 'active', 'is_default' => true, 'created_at' => now(), 'updated_at' => now()],
        ['id' => (string) Str::ulid(), 'workspace_id' => $this->ws->id, 'channel' => 'email', 'provider' => 'ses', 'display_name' => 'Correo', 'status' => 'disconnected', 'is_default' => false, 'created_at' => now(), 'updated_at' => now()],
    ]);
    expect(meWorkspace($this, $this->ws->publicId())['connections'])->toBe(['site' => 'connected', 'channels' => ['whatsapp'], 'payments' => false, 'charges' => false, 'sheets' => true, 'cases' => false]);

    // Un sitio que se desconectó conserva sus datos: la web cuenta como conectada alguna vez.
    app(CurrentWorkspace::class)->run($this->ws, fn () => Site::query()->whereKey($site->id)->update(['status' => Site::STATUS_DISCONNECTED]));
    expect(meWorkspace($this, $this->ws->publicId())['connections']['site'])->toBe('disconnected');

    // Otro espacio de trabajo con la conexión empezada y sin terminar; el primero no se contagia.
    $other = $this->workspaceFor($this->owner, 'Consultorio Ruiz');
    [$pending] = $this->connectedSite($other, 'consultorio.co');
    app(CurrentWorkspace::class)->run($other, fn () => Site::query()->whereKey($pending->id)->update(['status' => 'pending', 'connected_at' => null]));
    expect(meWorkspace($this, $other->publicId())['connections'])->toBe(['site' => 'pending', 'channels' => [], 'payments' => false, 'charges' => false, 'sheets' => true, 'cases' => false])
        ->and(meWorkspace($this, $this->ws->publicId())['connections']['channels'])->toBe(['whatsapp']);
});

it('un WhatsApp desconectado con conversaciones deja abrir la bandeja; sin ellas, no', function () {
    $account = (string) Str::ulid();
    DB::table('channel_accounts')->insert([
        'id' => $account, 'workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'Ventas',
        'status' => 'disconnected', 'is_default' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);
    expect(meWorkspace($this, $this->ws->publicId())['connections']['channels'])->toBe([]);

    // Su historial sigue: cuenta como canal (la bandeja avisa que hay que reconectarlo para responder).
    DB::table('conversations')->insert([
        'id' => (string) Str::ulid(), 'workspace_id' => $this->ws->id, 'contact_id' => (string) Str::ulid(), 'channel_account_id' => $account,
        'status' => 'closed', 'created_at' => now(), 'updated_at' => now(),
    ]);
    expect(meWorkspace($this, $this->ws->publicId())['connections']['channels'])->toBe(['whatsapp']);
});

it('nombra el plan más barato que incluye cada módulo que falta', function () {
    DB::table('accounts')->where('id', $this->ws->account_id)->update(['plan_id' => 'tienda_inicio']);
    app(PlanResolver::class)->refresh($this->ws);

    $ws = meWorkspace($this, $this->ws->publicId());

    expect($ws['upgrade_plans'])->toMatchArray(['loyalty' => 'Crecimiento', 'inbox' => 'Crecimiento', 'mcp' => 'Pro'])
        ->and($ws['upgrade_plans'])->not->toHaveKey('onsite');

    // Con todos los módulos, nada que mejorar (un objeto vacío, no una lista).
    DB::table('accounts')->where('id', $this->ws->account_id)->update(['plan_id' => null]);
    app(PlanResolver::class)->refresh($this->ws);
    $raw = (string) $this->actingAs($this->owner->fresh())->getJson('/api/me')->assertOk()->getContent();
    expect($raw)->toContain('"upgrade_plans":{}');
});

it('dice el tipo de negocio: lo elegido en el asistente, la vertical o lo que dicen los sitios', function () {
    // Sin ninguna señal: null (el menú muestra todo).
    expect(meWorkspace($this, $this->ws->publicId())['business_type'])->toBeNull();

    // Una tienda WooCommerce conectada.
    $this->connectedSite($this->ws, 'tienda.co');
    expect(meWorkspace($this, $this->ws->publicId())['business_type'])->toBe('store');

    // La vertical guardada manda sobre los sitios (un consultorio que vende bonos con WooCommerce es de servicios).
    $this->ws->forceFill(['vertical' => 'health'])->save();
    expect(meWorkspace($this, $this->ws->publicId())['business_type'])->toBe('services');

    // Y lo elegido en el asistente manda sobre todo.
    DB::table('workspace_onboarding')->insert(['workspace_id' => $this->ws->id, 'business_type' => 'both', 'created_at' => now(), 'updated_at' => now()]);
    expect(meWorkspace($this, $this->ws->publicId())['business_type'])->toBe('both');
});
