<?php

use Laravel\Reverb\ConfigApplicationProvider;

/*
 * 0.67.0 (auditoría F8, B9 y A15): la clave de Reverb es pública (va en el panel). Sin techo, miles de conexiones
 * ociosas llenaban la memoria del proceso y se caía el tiempo real de la bandeja. Ahora hay tope de conexiones, de
 * canales por conexión y de mensajes por conexión (y se corta a quien inunda).
 */

/**
 * La configuración de Reverb tal como la leería el servidor con estas variables.
 *
 * @param  array<string, string>  $env
 * @return array<string, mixed>
 */
function infraReverbApp(array $env = []): array
{
    $keys = ['REVERB_ALLOWED_ORIGINS', 'REVERB_APP_MAX_CONNECTIONS', 'REVERB_APP_MAX_CHANNELS_PER_CONNECTION', 'REVERB_APP_RATE_LIMITING_ENABLED', 'REVERB_APP_RATE_LIMIT_MAX_ATTEMPTS', 'REVERB_APP_RATE_LIMIT_DECAY_SECONDS', 'REVERB_APP_RATE_LIMIT_TERMINATE'];
    $before = [];
    foreach ($keys as $k) {
        $before[$k] = [getenv($k), $_ENV[$k] ?? null, $_SERVER[$k] ?? null];
        putenv($k);
        unset($_ENV[$k], $_SERVER[$k]);
    }
    foreach ($env as $k => $v) {
        putenv("{$k}={$v}");
        $_ENV[$k] = $v;
        $_SERVER[$k] = $v;
    }
    try {
        return (require base_path('config/reverb.php'))['apps']['apps'][0];
    } finally {
        foreach ($before as $k => [$getenv, $env, $server]) {
            putenv($getenv === false ? $k : "{$k}={$getenv}");
            if ($env === null) {
                unset($_ENV[$k]);
            } else {
                $_ENV[$k] = $env;
            }
            if ($server === null) {
                unset($_SERVER[$k]);
            } else {
                $_SERVER[$k] = $server;
            }
        }
    }
}

it('Reverb tiene tope de conexiones, de canales y de mensajes por conexión sin configurar nada', function () {
    $app = infraReverbApp();

    expect($app['max_connections'])->toBe(5000)
        ->and($app['max_channels_per_connection'])->toBe(100)
        ->and($app['rate_limiting'])->toBe(['enabled' => true, 'max_attempts' => 300, 'decay_seconds' => 60, 'terminate_on_limit' => true])
        ->and($app['allowed_origins'])->toBe(['*']);

    // Una variable vacía en el .env no deja a Reverb sin conexiones ni sin tope.
    $empty = infraReverbApp(['REVERB_APP_MAX_CONNECTIONS' => '', 'REVERB_APP_MAX_CHANNELS_PER_CONNECTION' => '', 'REVERB_ALLOWED_ORIGINS' => '']);
    expect($empty['max_connections'])->toBe(5000)
        ->and($empty['max_channels_per_connection'])->toBe(100)
        ->and($empty['allowed_origins'])->toBe(['*']);
});

it('los topes y los orígenes se ajustan desde el .env', function () {
    $app = infraReverbApp([
        'REVERB_ALLOWED_ORIGINS' => 'growth.imagina.cloud, panel.agencia.com',
        'REVERB_APP_MAX_CONNECTIONS' => '12000',
        'REVERB_APP_RATE_LIMIT_TERMINATE' => 'false',
    ]);

    expect($app['allowed_origins'])->toBe(['growth.imagina.cloud', 'panel.agencia.com'])
        ->and($app['max_connections'])->toBe(12000)
        ->and($app['rate_limiting']['terminate_on_limit'])->toBeFalse();
});

it('el servidor de Reverb recibe esos topes', function () {
    config(['reverb.apps.apps.0' => ['key' => 'clave-publica', 'secret' => 's', 'app_id' => '1'] + infraReverbApp()]);
    $application = (new ConfigApplicationProvider(collect(config('reverb.apps.apps'))))->findByKey('clave-publica');

    expect($application->hasMaxConnectionLimit())->toBeTrue()
        ->and($application->maxConnections())->toBe(5000)
        ->and($application->maxChannelsPerConnection())->toBe(100)
        ->and($application->usesRateLimiting())->toBeTrue()
        ->and($application->rateLimiting())->toMatchArray(['max_attempts' => 300, 'terminate_on_limit' => true]);
});
