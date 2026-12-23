<?php

declare(strict_types=1);

use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Route;

/*
 * Un error sin mensaje propio llega en palabras de la persona (0.84.0, P10): antes salían «Server Error», «No query results for
 * model [App\Domain\…]», «CSRF token mismatch.» y «The POST method is not supported for route…», en inglés y con nombres internos.
 */

beforeEach(function (): void {
    Route::middleware('api')->group(function (): void {
        Route::get('api/_prueba/roto', fn () => throw new RuntimeException('SQLSTATE[HY000] usuario@tienda.com'));
        Route::get('api/_prueba/vencida', fn () => throw new TokenMismatchException('CSRF token mismatch.'));
        Route::get('api/_prueba/propio', fn () => abort(409, 'Esa página ya no recibe leads.'));
        Route::get('api/_prueba/vacio', fn () => abort(404));
    });
});

it('el servidor nunca responde en inglés ni con nombres internos', function (): void {
    $user = $this->userWith2fa();
    $ws = $this->workspaceFor($user, 'Pinturas La 14');
    $this->actingAs($user);

    // 500: qué pasó y qué hacer, sin contar el detalle.
    $this->getJson('/api/_prueba/roto')->assertStatus(500)
        ->assertJsonPath('message', 'Algo falló de nuestro lado. Inténtalo de nuevo en un momento.');
    // 404 de algo que ya no existe, de una ruta que no existe y sin mensaje.
    $lost = 'No encontramos esto. Puede que alguien lo haya borrado o que el enlace ya no sirva.';
    $this->getJson("/api/w/{$ws->publicId()}/leads/ld_01J00000000000000000000000")->assertNotFound()->assertJsonPath('message', $lost);
    $this->getJson('/api/no-existe')->assertNotFound()->assertJsonPath('message', $lost);
    $this->getJson('/api/_prueba/vacio')->assertNotFound()->assertJsonPath('message', $lost);
    // 419 y 405.
    $this->getJson('/api/_prueba/vencida')->assertStatus(419)
        ->assertJsonPath('message', 'Tu sesión se renovó. Recarga la página e inténtalo de nuevo.');
    $this->postJson('/api/_prueba/roto')->assertStatus(405)
        ->assertJsonPath('message', 'Esta acción ya no está disponible así. Recarga la página e inténtalo de nuevo.');
});

it('respeta el mensaje que escribió el hub y no toca lo que leen los programas', function (): void {
    $this->actingAs($this->userWith2fa());
    $this->getJson('/api/_prueba/propio')->assertStatus(409)->assertJsonPath('message', 'Esa página ya no recibe leads.');

    // La API pública conserva su forma, y el plugin de WordPress sigue leyendo lo de siempre.
    $this->getJson('/api/v1/nada')->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
    expect($this->getJson('/v1/nada')->assertNotFound()->json('message'))->toContain('could not be found');
});
