<?php

use App\Domain\Loyalty\Models\LoyaltyReward;
use App\Domain\Sites\Actions\SendSiteCommand;
use App\Domain\Sites\Jobs\RefreshSiteConfig;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;

require_once __DIR__.'/../Loyalty/LoyaltyFixtures.php';

/*
 * Lo que el dueño cambia en el panel llega a la tienda en minutos (0.78.0, `igr:sites:push-config`): el hub sabe qué
 * configuración leyó el plugin y, si hoy le respondería otra, le avisa una vez con `config.refresh`.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    [$this->site, $this->secret] = $this->connectedSite($this->ws);
    $this->site->forceFill(['plugin_version' => '0.1.25'])->save();
    loyaltyFakeSite();
});

function configRefreshes(): int
{
    return Http::recorded()->filter(fn ($pair) => ($pair[0]->data()['command'] ?? null) === 'config.refresh')->count();
}

it('avisa a la tienda una sola vez cuando un ajuste cambia, y nada si ya lo tiene', function () {
    $read = fn () => $this->signedJson('GET', '/v1/s/config', $this->site->fresh(), $this->secret)->assertOk();
    $read();
    $this->artisan('igr:sites:push-config')->assertSuccessful();
    expect(configRefreshes())->toBe(0);

    // El dueño activa los puntos: la tienda se entera en la siguiente pasada, y solo una vez.
    $program = loyaltyProgram($this->ws);
    $this->artisan('igr:sites:push-config')->assertSuccessful();
    $this->artisan('igr:sites:push-config')->assertSuccessful();
    expect(configRefreshes())->toBe(1);
    expect($read()->json('onsite.loyalty'))->toBeTrue();
    $this->artisan('igr:sites:push-config')->assertSuccessful();
    expect(configRefreshes())->toBe(1);

    // La primera recompensa enciende el canje en el checkout; pausar el programa lo apaga todo.
    loyaltyReward($this->ws, $program);
    $this->artisan('igr:sites:push-config');
    expect(configRefreshes())->toBe(2);
    $read();
    app(CurrentWorkspace::class)->run($this->ws, fn () => LoyaltyReward::query()->update(['status' => 'archived']));
    $this->artisan('igr:sites:push-config');
    expect(configRefreshes())->toBe(3);
});

it('a un plugin que no conoce el comando no le manda nada, y un rechazo no se repite', function () {
    $this->site->forceFill(['plugin_version' => '0.1.24'])->save();
    loyaltyProgram($this->ws);
    $this->artisan('igr:sites:push-config')->assertSuccessful();
    expect(configRefreshes())->toBe(0);
});

it('un comando desconocido no se reintenta; una tienda que falla o que no pudo leer al hub, sí', function () {
    $run = fn () => app(CurrentWorkspace::class)->run($this->ws, fn () => (new RefreshSiteConfig($this->ws->id, $this->site->id))->handle(app(SendSiteCommand::class)));
    Http::swap(new Factory);
    Http::fakeSequence('tienda.co/*')
        ->push(['ok' => false, 'error' => ['code' => 'unknown_command']], 400)
        ->push(['ok' => false, 'error' => ['code' => 'internal']], 500)
        ->push(['ok' => true, 'data' => ['refreshed' => false]])
        ->push(['ok' => true, 'data' => ['refreshed' => true]]);
    $run();
    expect($run)->toThrow(RuntimeException::class)->and($run)->toThrow(RuntimeException::class);
    $run();
    expect(configRefreshes())->toBe(4);
});
