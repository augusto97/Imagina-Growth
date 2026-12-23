<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;

/**
 * Una tarea programada que trabaja dentro de cada negocio no se detiene por uno que falla (0.84.0, `KeepGoing`): sin eso, un
 * dato dañado en un cliente dejaba sin campañas, sin vencimientos o sin recordatorios a todos los que venían detrás, en cada
 * vuelta. Las que solo encolan un trabajo por negocio no lo necesitan: cada trabajo falla solo.
 */
it('las tareas programadas que recorren los negocios siguen con los demás si uno falla', function () {
    $commands = app(Kernel::class)->all();
    $scheduled = collect(app(Schedule::class)->events())
        ->map(fn (Event $e): string => preg_match("/artisan'? '?([a-z:-]+)/", (string) $e->command, $m) === 1 ? $m[1] : '')
        ->filter(fn (string $name): bool => str_starts_with($name, 'igr:'))->unique()->values();
    expect($scheduled->count())->toBeGreaterThan(50);

    $stops = $scheduled->filter(function (string $name) use ($commands): bool {
        $source = (string) file_get_contents((string) (new ReflectionClass($commands[$name]))->getFileName());

        return preg_match('/foreach \(|->each\(|::each\(|chunkById|lazyById/', $source) === 1
            && str_contains($source, '$current->run(')
            && ! str_contains($source, 'KeepGoing::') && ! str_contains($source, 'try {');
    })->values()->all();

    expect($stops)->toBe([]);
});
