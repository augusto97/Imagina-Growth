<?php

use App\Domain\Billing\Platform\InstallationDoctor;
use App\Support\Monitor\ServerLoad;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;

/*
 * El servidor da abasto o se queda corto (0.72.0, docs/rendimiento.md §9.6): una muestra por minuto, sumada por hora, y
 * el aviso de Plataforma → Instalación dice qué ampliar.
 */

/** Un servidor con lo que diga la prueba. */
function serverLoad(array $now): ServerLoad
{
    return new class($now) extends ServerLoad
    {
        public function __construct(public array $now) {}

        protected function read(): ?array
        {
            return $this->now + ['load' => 1.0, 'cores' => 4, 'free_pct' => 40, 'memory_mb' => 8000, 'ai_waiting' => false];
        }
    };
}

function capacityCheck(): ?object
{
    return collect(app(InstallationDoctor::class)->run())->first(fn ($c) => $c->key === 'services.capacity');
}

beforeEach(fn () => Cache::flush());

it('sin una hora de muestras no dice nada; con ella, que da abasto y su pico', function () {
    $this->travelTo('2026-12-21 10:00:00');
    $this->app->instance(ServerLoad::class, $load = serverLoad([]));
    $load->sample();
    expect($load->lastDay())->toBeNull()->and(capacityCheck())->toBeNull();

    for ($i = 0; $i < 70; $i++) {
        $this->travel(1)->minutes();
        $load->now['load'] = $i === 5 ? 3.0 : 1.0;
        $load->sample();
    }
    expect($load->lastDay())->toMatchArray(['minutes' => 71, 'busy' => 0, 'load_pct' => 75, 'memory_pct' => 60, 'cores' => 4]);
    expect(capacityCheck()->status)->toBe('ok')->and(capacityCheck()->title)->toContain('75 %');
});

it('al límite media hora avisa qué ampliar, y se quita al día siguiente', function () {
    $this->travelTo('2026-12-21 10:00:00');
    $this->app->instance(ServerLoad::class, $load = serverLoad(['load' => 6.5, 'ai_waiting' => true]));
    for ($i = 0; $i < 31; $i++) {
        $load->sample();
        $this->travel(1)->minutes();
    }
    $load->now = ['load' => 0.5, 'free_pct' => 5];
    for ($i = 0; $i < 29; $i++) {
        $load->sample();
        $this->travel(1)->minutes();
    }
    $check = capacityCheck();
    expect($check->status)->toBe('warning')
        ->and(implode(' ', $check->items))->toContain('más núcleos')->toContain('Respuestas de la IA')->not->toContain('Memoria casi llena');

    $load->now = [];
    $this->travelTo('2026-12-22 12:00:00');
    for ($i = 0; $i < 60; $i++) {
        $load->sample();
        $this->travel(1)->minutes();
    }
    expect(capacityCheck()->status)->toBe('ok');
});

it('growth:monitor toma la muestra del servidor de verdad', function () {
    $this->useIngestInfrastructure();
    Queue::connection('redis')->clear('ai:live');
    $this->artisan('growth:monitor');
    $hour = Cache::get('igr:server-load:'.now('UTC')->format('YmdH'));
    expect($hour['minutes'])->toBe(1)->and($hour['cores'])->toBeGreaterThan(0)->and($hour['memory_mb'])->toBeGreaterThan(500)->and($hour['waiting'])->toBe(0);
});
