<?php

use Illuminate\Cache\RateLimiter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;

/*
 * 0.67.0 (auditoría F1, B3 y B13): las sesiones de los visitantes nunca van al Redis de colas (noeviction: una lluvia
 * de visitas anónimas lo llenaba y detenía colas e ingesta) y los contadores de los límites de tasa no viven en la
 * caché LRU (un atacante los borraba llenándola de claves).
 */

/**
 * @return array<string, string>
 */
function infraEnvDefaults(): array
{
    $file = dirname(base_path()).'/infra/release/env.json';
    if (! is_file($file)) {
        test()->markTestSkipped('Sin el monorepo (infra/release/env.json).');
    }

    return collect(json_decode((string) file_get_contents($file), true)['variables'])->pluck('default', 'name')->all();
}

it('en producción las sesiones van a su propia instancia de Redis y los límites al Redis de colas', function () {
    $env = infraEnvDefaults();

    expect($env['SESSION_DRIVER'])->toBe('redis')
        ->and($env)->not->toHaveKey('SESSION_CONNECTION')
        ->and($env['REDIS_SESSION_PORT'])->toBe('6381')
        ->and($env['REDIS_SESSION_PORT'])->not->toBe($env['REDIS_PORT'])
        ->and($env['REDIS_SESSION_PORT'])->not->toBe($env['REDIS_CACHE_PORT'])
        ->and($env['CACHE_LIMITER_STORE'])->toBe('limiter')
        ->and($env['CACHE_LIMITER_STORE'])->not->toBe($env['CACHE_STORE']);

    // La conexión de las sesiones por defecto es `sessions`, y el almacén de los límites empieza por el Redis de colas.
    $session = require base_path('config/session.php');
    expect($session['connection'])->toBe('sessions')
        ->and(config('cache.stores.limiter.stores'))->toBe(['limiter_redis', 'redis'])
        ->and(config('cache.stores.limiter_redis.connection'))->toBe('limiter')
        ->and(config('database.redis.limiter.port'))->toBe(config('database.redis.default.port'));
});

it('una visita anónima guarda su sesión en la instancia de sesiones, nunca en el Redis de colas', function () {
    config(['session.driver' => 'redis', 'session.connection' => 'sessions']);

    $this->get('/sanctum/csrf-cookie')->assertNoContent();

    $id = app('session')->driver()->getId();
    $key = config('cache.prefix').$id;
    try {
        expect(Redis::connection('sessions')->exists($key))->toBe(1)
            ->and(Redis::connection('default')->exists($key))->toBe(0);
    } finally {
        Redis::connection('sessions')->del($key);
    }
});

it('los contadores de los límites van al Redis de colas y siguen en la caché si ese no responde', function () {
    config(['cache.limiter' => 'limiter']);
    app()->forgetInstance(RateLimiter::class);
    $key = 'igr-limiter-test-'.bin2hex(random_bytes(4));
    $stored = config('cache.prefix').$key;

    try {
        app(RateLimiter::class)->hit($key, 60);
        expect(Redis::connection('limiter')->exists($stored))->toBe(1)
            ->and(Redis::connection('cache')->exists($stored))->toBe(0)
            ->and(Redis::connection('limiter')->ttl($stored))->toBeGreaterThan(0);

        // El Redis de colas no responde (o está lleno): el límite sigue contando en la caché, sin errores.
        config(['database.redis.limiter.port' => 1]);
        app()->forgetInstance('redis');
        Redis::clearResolvedInstance('redis');
        Cache::forgetDriver(['limiter', 'limiter_redis', 'redis']);
        app()->forgetInstance(RateLimiter::class);
        app(RateLimiter::class)->hit($key, 60);
        app(RateLimiter::class)->hit($key, 60);
        expect((int) app(RateLimiter::class)->attempts($key))->toBe(2)
            ->and(Redis::connection('cache')->exists($stored))->toBe(1);
    } finally {
        config(['database.redis.limiter.port' => config('database.redis.default.port')]);
        app()->forgetInstance('redis');
        Redis::clearResolvedInstance('redis');
        Redis::connection('limiter')->del($stored, $stored.':timer');
        Redis::connection('cache')->del($stored, $stored.':timer');
        Cache::forgetDriver(['limiter', 'limiter_redis', 'redis']);
        app()->forgetInstance(RateLimiter::class);
    }
});

it('/health/ready revisa la instancia de las sesiones', function () {
    config(['session.driver' => 'redis', 'session.connection' => 'sessions']);
    $this->getJson('/health/ready')->assertOk()->assertJsonPath('checks.redis_sessions', true);
});

it('/health/ready responde 503 si la instancia de las sesiones no arrancó (el actualizador vuelve atrás)', function () {
    config(['session.driver' => 'redis', 'session.connection' => 'sessions', 'database.redis.sessions.port' => 1]);
    $this->getJson('/health/ready')->assertStatus(503)->assertJsonPath('checks.redis_sessions', false);
});
