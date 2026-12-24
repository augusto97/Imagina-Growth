<?php

use App\Domain\Sheets\Support\SheetCopy;
use App\Domain\Sheets\Support\SheetsError;
use App\Domain\Sheets\Testing\FakeSheets;
use App\Support\Tenancy\RedisKey;
use Illuminate\Support\Facades\Cache;

/*
 * La copia de la hoja que consulta el agente (0.90.0, docs/diseno/conexiones-abiertas.md §2.3): una lectura cada cinco minutos aunque
 * pregunten cien chats, y si Google no contesta, la de hace un rato diciendo de cuándo es.
 */

beforeEach(function () {
    $this->ws = $this->workspaceFor($this->userWith2fa(), 'Ferretería');
    $this->sheets = FakeSheets::install()->connect($this->ws->id);
    $this->file = $this->sheets->file('Precios', ['Lista' => [['Producto', 'Precio'], ['Cemento gris', '$ 32.000']]]);
    $this->copy = app(SheetCopy::class);
    $this->read = fn () => $this->copy->read($this->ws->id, $this->file, 0);
    $this->key = RedisKey::for($this->ws->id, 'sheet:'.sha1($this->file).':0');
});

it('cien chats a la vez leen la hoja una sola vez, y a los cinco minutos se vuelve a leer', function () {
    for ($i = 0; $i < 100; $i++) {
        ($this->read)();
    }
    expect($this->sheets->calls)->toBe([['rows', $this->file]]);

    $this->sheets->edit($this->file, 0, fn (array $rows) => [...$rows, ['Arena', '$ 90.000']]);
    expect(($this->read)()->rows)->toHaveCount(2);
    $this->travel(301)->seconds();
    expect(($this->read)()->rows)->toHaveCount(3)->and($this->sheets->calls)->toHaveCount(2);
});

it('«Leer ahora» la trae al momento y sirve para los demás', function () {
    ($this->read)();
    $this->sheets->edit($this->file, 0, fn (array $rows) => [...$rows, ['Arena', '$ 90.000']]);

    expect($this->copy->refresh($this->ws->id, $this->file, 0)->rows)->toHaveCount(3)->and(($this->read)()->rows)->toHaveCount(3)->and($this->sheets->calls)->toHaveCount(2);
});

it('si Google no contesta usa la de hace menos de una hora, sabe de cuándo es y no le insiste', function (string $reason) {
    ($this->read)();
    $this->travel(20)->minutes();
    $this->sheets->fail($reason, 50);

    expect(($this->read)()->minutes())->toBe(20)->and(($this->read)()->rows)->toHaveCount(2)->and($this->sheets->calls)->toHaveCount(2);
    // Al minuto vuelve a intentarlo.
    $this->travel(61)->seconds();
    ($this->read)();
    expect($this->sheets->calls)->toHaveCount(3);
})->with(['connection', 'rejected']);

it('pasada una hora ya no la usa: dice que Google no contesta', function () {
    ($this->read)();
    $this->travel(61)->minutes();
    $this->sheets->fail('connection', 5);

    expect($this->read)->toThrow(SheetsError::class, 'Google no contestó');
    // Y los demás chats no esperan: ya se sabe que no contesta.
    expect($this->read)->toThrow(SheetsError::class)->and($this->sheets->calls)->toHaveCount(2);
});

it('si la hoja ya no está o quitaron el permiso, la copia no sirve ni se guarda', function (string $reason) {
    ($this->read)();
    $this->travel(6)->minutes();
    $this->sheets->fail($reason);

    expect($this->read)->toThrow(fn (SheetsError $e) => expect($e->reason)->toBe($reason))->and(Cache::get($this->key))->toBeNull();
})->with(['auth', 'gone', 'tab', 'forbidden']);

it('si la lectura de otro chat se demora, usa la de antes; sin ninguna, lo dice', function () {
    $slow = new SheetCopy($this->sheets, 0);
    Cache::lock($this->key.':lock', 60)->get();
    expect(fn () => $slow->read($this->ws->id, $this->file, 0))->toThrow(SheetsError::class);
    Cache::lock($this->key.':lock')->forceRelease();

    ($this->read)();
    $this->travel(6)->minutes();
    Cache::lock($this->key.':lock', 60)->get();
    expect($slow->read($this->ws->id, $this->file, 0)->minutes())->toBe(6)->and($this->sheets->calls)->toHaveCount(1);
});

it('guarda la hoja cifrada: trae también lo que el negocio no deja decir', function () {
    $this->sheets->edit($this->file, 0, fn () => [['Producto', 'Costo'], ['Cemento gris', 'secreto-27000']]);
    ($this->read)();

    expect((string) Cache::get($this->key))->not->toBe('')->not->toContain('secreto')->not->toContain('Cemento');
});

it('una hoja con más de cinco mil filas o treinta columnas dice que quedó algo por fuera', function () {
    $big = $this->sheets->file('Grande', ['Todo' => [array_map(fn (int $i) => "Columna {$i}", range(1, 32)), ...array_map(fn (int $i) => ["Producto {$i}"], range(1, 5200))]]);
    $copy = $this->copy->read($this->ws->id, $big, 0);

    expect($copy->rows)->toHaveCount(5001)->and($copy->rows[0])->toHaveCount(30)->and($copy->cut)->toBeTrue()->and($copy->wide)->toBeTrue()
        ->and(($this->read)()->cut)->toBeFalse()->and(($this->read)()->wide)->toBeFalse();
});

it('una con exactamente cinco mil filas cabe entera', function () {
    $file = $this->sheets->file('Justa', ['Todo' => [['Producto'], ...array_map(fn (int $i) => ["Producto {$i}"], range(1, 5000))]]);

    expect($this->copy->read($this->ws->id, $file, 0)->cut)->toBeFalse();
});

it('nunca guarda más de 512 KB: si no cabe, quedan las primeras filas y se dice', function () {
    mt_srand(7);
    $words = fn (int $n) => implode(' ', array_map(fn () => bin2hex(pack('N', mt_rand())), range(1, $n)));
    $file = $this->sheets->file('Pesada', ['Todo' => [['Producto', 'Descripción'], ...array_map(fn (int $i) => ["Producto {$i}", $words(40)], range(1, 3000))]]);
    $copy = $this->copy->read($this->ws->id, $file, 0);

    expect($copy->cut)->toBeTrue()->and(count($copy->rows))->toBeGreaterThan(500)
        ->and(strlen((string) Cache::get(RedisKey::for($this->ws->id, 'sheet:'.sha1($file).':0'))))->toBeLessThanOrEqual(SheetCopy::MAX_BYTES);
});
