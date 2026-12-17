<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
 * 0.67.0 (auditoría F9): el hub no cree el X-Forwarded-Host, ni siquiera si llega por el Caddy de la máquina. Caddy pasa
 * el Host tal cual; con el X-Forwarded-Host un visitante elegía la marca blanca, los enlaces y las URL firmadas de la
 * respuesta (y Cloudflare podía guardarla en caché así).
 */

it('el host de la petición es el de la conexión aunque llegue un X-Forwarded-Host', function () {
    Route::get('/internal/pruebas/host', fn (Request $request) => response()->json([
        'host' => $request->getHost(),
        'url' => url('/x'),
    ]));

    $res = $this->call('GET', 'http://growth.imagina.cloud/internal/pruebas/host', [], [], [], [
        'REMOTE_ADDR' => '127.0.0.1',
        'HTTP_X_FORWARDED_HOST' => 'agencia-verificada.com',
        'HTTP_X_FORWARDED_PROTO' => 'https',
        'HTTP_ACCEPT' => 'application/json',
    ])->assertOk()->json();

    expect($res)->toBe(['host' => 'growth.imagina.cloud', 'url' => 'https://growth.imagina.cloud/x']);
});
