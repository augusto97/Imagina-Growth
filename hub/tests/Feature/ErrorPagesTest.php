<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Vite;

/*
 * Páginas de error para quien no usa el panel (0.84.0, S18): el cliente de una tienda que abre un enlace cortado de una reseña, una
 * encuesta, un envío o un mensaje. En español, con qué hacer, sin la marca de la plataforma y sin depender de la base ni de Vite.
 */

it('un enlace público cortado explica qué pasó y qué hacer, en español y sin la marca de la plataforma', function (string $path): void {
    config(['app.name' => 'Marca Interna']);
    $html = (string) $this->get($path)->assertNotFound()->getContent();

    expect($html)->toContain('<html lang="es">')
        ->toContain('Este enlace no funciona')
        ->toContain('a quien te lo envió')
        ->not->toContain('Not Found')
        ->not->toContain('Marca Interna')
        ->not->toContain('Imagina');
})->with([
    'reseña' => ['/r/cortado'],
    'encuesta' => ['/r/nps/cortado'],
    'enlace de un mensaje' => ['/c/cortado'],
    'envío' => ['/envio/cortado'],
]);

it('cada error tiene su página, con salida, sin tocar la base ni los archivos del panel', function (int $status, string $title, ?string $action): void {
    Route::get('legal/_prueba', fn () => abort($status));
    // Sin base de datos y sin panel compilado: la página de error tiene que salir igual.
    DB::connection()->beforeExecuting(fn () => throw new RuntimeException('La página de error no puede consultar la base.'));
    Vite::useHotFile(storage_path('framework/testing/sin-hot'))->useBuildDirectory('no-existe');

    $html = (string) $this->get('/legal/_prueba?a=1')->assertStatus($status)->getContent();

    expect($html)->toContain($title)
        ->not->toContain('<script')
        ->not->toMatch('/Not Found|Server Error|Forbidden|Service Unavailable|Too Many Requests|Page Expired|Payload Too Large/');
    if ($action === null) {
        expect($html)->not->toContain('<a ');
    } else {
        expect($html)->toContain($action)->toContain('/legal/_prueba?a=1');
    }
})->with([
    [403, 'No puedes abrir esta página', null],
    [404, 'Este enlace no funciona', null],
    [410, 'Este enlace no funciona', null],
    [413, 'El archivo pesa demasiado', 'Volver a intentarlo'],
    [419, 'La página venció', 'Abrirla de nuevo'],
    [429, 'Demasiados intentos seguidos', 'Volver a intentarlo'],
    [500, 'Algo falló de nuestro lado', 'Volver a intentarlo'],
    [502, 'Algo falló de nuestro lado', 'Volver a intentarlo'],
    [503, 'Volvemos en unos minutos', 'Volver a intentarlo'],
]);

it('muestra el motivo que escribió el hub, pero nunca el detalle de una falla', function (): void {
    config(['app.debug' => false]);
    Route::get('legal/_motivo', fn () => abort(403, 'Este enlace ya se usó.'));
    Route::get('legal/_falla', fn () => throw new RuntimeException('SQLSTATE[HY000] usuario@tienda.com'));

    expect((string) $this->get('/legal/_motivo')->assertForbidden()->getContent())->toContain('Este enlace ya se usó.');
    expect((string) $this->get('/legal/_falla')->assertStatus(500)->getContent())
        ->toContain('Algo falló de nuestro lado')
        ->not->toContain('SQLSTATE')
        ->not->toContain('usuario@tienda.com');
});

it('si falló al enviar un formulario, el botón vuelve a esa página; a otro sitio no lleva', function (): void {
    Route::post('legal/_enviar', fn () => abort(413));

    $back = (string) $this->post('/legal/_enviar', [], ['Referer' => 'http://localhost/r/abc?paso=2'])->assertStatus(413)->getContent();
    expect($back)->toContain('Vuelve a intentarlo con uno más liviano.')->toContain('href="http://localhost/r/abc?paso=2"')->toContain('Volver a intentarlo');

    expect((string) $this->post('/legal/_enviar', [], ['Referer' => 'https://otro-sitio.com/trampa'])->getContent())->not->toContain('<a ')
        ->and((string) $this->post('/legal/_enviar')->getContent())->not->toContain('<a ');
});
