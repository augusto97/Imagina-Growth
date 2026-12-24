<?php

use App\Domain\HelpPage\Support\HelpSettings;
use App\Domain\Sites\Jobs\RefreshSiteConfig;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/HelpFixtures.php';

/*
 * Lo que el plugin necesita saber para poner la ayuda y el formulario en la tienda (0.91.0, docs/api-connector.md §5.1 `help`). Si algo está
 * apagado, `null`: los bloques no pintan un enlace que no abre nada.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    hlpSetup($this);
    [$this->site, $this->secret] = $this->connectedSite($this->ws);
    $this->site->forceFill(['plugin_version' => '0.1.32'])->save();
    $this->k = hlpKnowledge($this);
    $this->read = fn (): ?array => $this->signedJson('GET', '/v1/s/config', $this->site->fresh(), $this->secret)->assertOk()->json('help');
});

it('sin publicar nada, el plugin no pinta nada', function () {
    expect(($this->read)())->toBe(['page' => null, 'form' => null]);
});

it('con la página publicada le dice su título y los temas que tienen algo', function () {
    hlpOn($this);
    // Prendida y sin nada elegido: el bloque llevaría a una página vacía.
    expect(($this->read)()['page'])->toBeNull();
    hlpShow($this, $this->k->size, $this->k->ship, $this->k->care);
    expect(($this->read)())->toBe(['page' => ['title' => 'Ayuda de Velas del Sur', 'topics' => [['key' => 'envios', 'name' => 'Envíos'], ['key' => 'cambios', 'name' => 'Cambios y devoluciones']]], 'form' => null]);
    HelpSettings::save($this->ws, ['title' => 'Todo claro', 'topics' => [['key' => 'cambios', 'name' => 'Tallas']]]);
    expect(($this->read)()['page'])->toBe(['title' => 'Todo claro', 'topics' => [['key' => 'cambios', 'name' => 'Tallas']]]);
    HelpSettings::save($this->ws, ['on' => false]);
    expect(($this->read)()['page'])->toBeNull();
});

it('con el formulario prendido le dice cómo se llama en ese país', function () {
    $form = fn (array $values) => $this->ws->forceFill(['settings' => array_replace_recursive((array) $this->ws->refresh()->settings, ['cases' => ['form' => $values]])])->save();
    $form(['on' => true]);
    expect(($this->read)())->toBe(['page' => null, 'form' => ['name' => 'Peticiones, quejas y reclamos']]);
    $form(['title' => 'Cuéntanos qué pasó']);
    expect(($this->read)()['form'])->toBe(['name' => 'Cuéntanos qué pasó']);
    $form(['on' => false]);
    expect(($this->read)()['form'])->toBeNull();
});

it('al publicarla la tienda se entera sola en la siguiente pasada, y una vez', function () {
    $told = fn (): int => Queue::pushed(RefreshSiteConfig::class)->count();
    hlpShow($this, $this->k->ship);
    ($this->read)();
    $this->artisan('igr:sites:push-config')->assertSuccessful();
    expect($told())->toBe(0);
    hlpOn($this);
    $this->artisan('igr:sites:push-config')->assertSuccessful();
    $this->artisan('igr:sites:push-config')->assertSuccessful();
    expect($told())->toBe(1);
});
