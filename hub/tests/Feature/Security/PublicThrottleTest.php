<?php

use App\Http\Middleware\ThrottleByNetwork;
use Illuminate\Support\Facades\Route;

/*
 * 0.67.0, auditoría B5 y B19: `throttle:N,M` cuenta por ruta y por red (IPv6 por su /64), no con un contador por IP
 * compartido entre todas las rutas; y todo /p/* tiene un techo por red antes de buscar el sitio.
 */

beforeEach(function () {
    Route::get('internal/_prueba/a', fn () => 'a')->middleware('throttle:2,1');
    Route::get('internal/_prueba/b', fn () => 'b')->middleware('throttle:2,1');
});

it('el alias throttle es el del hub', function () {
    $this->get('/internal/_prueba/a')->assertOk();
    expect(app('router')->getMiddleware()['throttle'])->toBe(ThrottleByNetwork::class);
});

it('dos rutas con throttle sin prefijo no comparten el contador', function () {
    $this->get('/internal/_prueba/a')->assertOk();
    $this->get('/internal/_prueba/a')->assertOk();
    $this->getJson('/internal/_prueba/a')->assertStatus(429)->assertHeader('Retry-After')
        ->assertJsonPath('message', 'Demasiados intentos. Espera un momento e inténtalo de nuevo.');
    // La otra ruta, desde la misma IP, sigue libre.
    $this->get('/internal/_prueba/b')->assertOk();
});

it('una IPv6 cuenta por su /64 y una IPv4 detrás de CGNAT no bloquea otra red', function () {
    $this->call('GET', '/internal/_prueba/a', [], [], [], ['REMOTE_ADDR' => '2001:db8:5:6::1'])->assertOk();
    $this->call('GET', '/internal/_prueba/a', [], [], [], ['REMOTE_ADDR' => '2001:db8:5:6::2'])->assertOk();
    $this->call('GET', '/internal/_prueba/a', [], [], [], ['REMOTE_ADDR' => '2001:db8:5:6:ffff::3'])->assertStatus(429);
    $this->call('GET', '/internal/_prueba/a', [], [], [], ['REMOTE_ADDR' => '181.50.4.4'])->assertOk();
});

it('/p/* tiene un techo por red que también cuenta las claves inventadas', function () {
    config(['igr-public.per_network_per_minute' => 3]);
    $fake = 'pk_'.str_repeat('b', 32);
    for ($i = 0; $i < 3; $i++) {
        $this->call('GET', "/p/{$fake}/visitor.json", [], [], [], ['REMOTE_ADDR' => '181.50.5.5'])->assertNotFound();
    }
    $this->call('GET', "/p/{$fake}/visitor.json", [], [], [], ['REMOTE_ADDR' => '181.50.5.5'])->assertStatus(429)->assertHeader('Retry-After');
    // Otra red y las rutas que no son /p/* siguen libres.
    $this->call('GET', "/p/{$fake}/visitor.json", [], [], [], ['REMOTE_ADDR' => '181.50.5.6'])->assertNotFound();
    $this->call('GET', '/internal/_prueba/b', [], [], [], ['REMOTE_ADDR' => '181.50.5.5'])->assertOk();
});
