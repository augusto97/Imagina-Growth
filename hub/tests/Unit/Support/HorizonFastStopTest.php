<?php

use App\Support\Queue\HorizonFastStop;
use Illuminate\Events\Dispatcher;
use Laravel\Horizon\Events\SupervisorLooped;
use Laravel\Horizon\Supervisor;

/*
 * Al reiniciar, Horizon sale enseguida y los trabajos en curso terminan solos (0.84.0, docs/despliegue.md §1): así una
 * actualización no detiene los chats hasta que termine una importación. Solo si systemd no corta lo que quede.
 */

beforeEach(function () {
    $this->unit = tempnam(sys_get_temp_dir(), 'unit');
    config(['horizon.fast_termination' => false, 'growth.horizon_unit' => $this->unit]);
    $this->write = fn (string $mode) => file_put_contents($this->unit, "[Service]\nType=exec\nKillMode={$mode}\nTimeoutStopSec=30\n");
    $this->events = new Dispatcher; // solo lo nuestro: sin los demás oyentes de Horizon
    $this->loop = fn () => $this->events->dispatch(new SupervisorLooped(Mockery::mock(Supervisor::class)));
});

afterEach(function () {
    putenv(HorizonFastStop::FLAG);
    @unlink($this->unit);
});

it('sin la unidad de systemd que lo pide, Horizon espera a sus trabajos como siempre', function () {
    ($this->write)('process');
    HorizonFastStop::boot($this->events);
    ($this->loop)();

    expect(config('horizon.fast_termination'))->toBeFalse();
});

it('arrancado por growth-horizon.service, sale sin esperar', function () {
    putenv(HorizonFastStop::FLAG.'=1');
    ($this->write)('process');
    HorizonFastStop::boot($this->events);

    expect(config('horizon.fast_termination'))->toBeTrue();
    ($this->loop)();
    expect(config('horizon.fast_termination'))->toBeTrue();
});

it('si la actualización vuelve atrás y la unidad corta lo que queda, espera a que terminen', function () {
    putenv(HorizonFastStop::FLAG.'=1');
    ($this->write)('process');
    HorizonFastStop::boot($this->events);
    ($this->write)('mixed');
    ($this->loop)();
    expect(config('horizon.fast_termination'))->toBeFalse();

    // Sin poder leer la unidad, manda la que lo arrancó.
    unlink($this->unit);
    ($this->loop)();
    expect(config('horizon.fast_termination'))->toBeTrue();
});

it('la unidad del repositorio lleva las dos cosas juntas', function () {
    $unit = dirname(base_path()).'/infra/systemd/growth-horizon.service';
    if (! is_file($unit)) {
        $this->markTestSkipped('Sin el monorepo.');
    }
    $text = (string) file_get_contents($unit);

    expect($text)->toContain("\nKillMode=process\n")
        ->and($text)->toContain("\nEnvironment=".HorizonFastStop::FLAG."=1\n")
        ->and(HorizonFastStop::unitKeepsWorkers($unit))->toBeTrue();
});
