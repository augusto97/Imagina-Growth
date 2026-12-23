<?php

use App\Domain\Backups\Support\BackupHealth;
use Illuminate\Support\Facades\Hash;

/*
 * Las llaves de los datos en las copias (0.84.0, docs/despliegue.md §6): sin APP_KEY e IGR_BLIND_INDEX_KEY una copia se
 * restaura pero no se puede leer. Lo que hace el servidor se prueba en infra/tests/backup/run.sh; aquí, lo que dice el panel.
 */

beforeEach(function () {
    $this->stateDir = sys_get_temp_dir().'/growth-keys-'.bin2hex(random_bytes(6));
    mkdir($this->stateDir);
    config(['growth.state_path' => $this->stateDir]);
    $this->admin = $this->userWith2fa(['is_platform_admin' => true, 'password' => Hash::make('clave-admin-2026')]);
    $this->put = fn (string $file, array $data) => file_put_contents("{$this->stateDir}/{$file}.json", json_encode($data));
    $this->status = fn (array $over = []) => ($this->put)('backup-status', [...['version' => 1, 'configured' => true, 'managed' => true, 'encrypted' => true], ...$over]);
    $this->job = fn (string $job, ?string $keys, array $over = []) => ($this->put)("backup-job-{$job}", [...[
        'job' => $job, 'state' => 'succeeded', 'finished_at' => '2026-12-20T03:20:00Z', 'code' => null, 'message' => null,
        'keys' => $keys === null ? null : ['state' => $keys],
        'last_success' => ['finished_at' => '2026-12-20T03:20:00Z', 'name' => 'x', 'keys' => $keys === null ? null : ['state' => $keys]],
    ], ...$over]);
    $this->keys = fn () => $this->actingAs($this->admin)->getJson('/api/platform/backups')->assertOk()->json('keys');
});

afterEach(fn () => exec('rm -rf '.escapeshellarg($this->stateDir)));

it('sin copias configuradas no hay nada que decir de las llaves', function () {
    expect(($this->keys)())->toBeNull();
    ($this->status)(['configured' => false, 'encrypted' => null]);
    expect(($this->keys)())->toBeNull();
});

it('las llaves van con la copia: dice desde cuándo y cuándo se comprobó que se puede leer', function () {
    ($this->status)();
    ($this->job)('mariadb', 'saved');
    ($this->job)('verify', 'readable', ['last_success' => ['finished_at' => '2026-12-20T05:12:00Z', 'name' => 'x', 'keys' => ['state' => 'readable']]]);

    expect(($this->keys)())->toBe(['state' => 'saved', 'saved_at' => '2026-12-20T03:20:00Z', 'readable_at' => '2026-12-20T05:12:00Z', 'mismatch' => false]);
});

it('después de actualizar, y antes de la primera copia, van con la próxima', function () {
    // El destino del panel siempre va cifrado, aunque el estado sea de una versión que no lo decía.
    ($this->put)('backup-status', ['version' => 1, 'configured' => true, 'managed' => true, 'secrets' => ['encryption' => true]]);
    ($this->job)('mariadb', null);

    expect(($this->keys)())->toMatchArray(['state' => 'pending', 'saved_at' => null, 'readable_at' => null, 'mismatch' => false]);
});

it('un destino sin cifrar no las lleva, aunque una copia de antes sí', function () {
    ($this->status)(['managed' => false, 'manual_remote' => 'caja:growth', 'encrypted' => false]);
    ($this->job)('mariadb', 'saved');
    expect(($this->keys)()['state'])->toBe('not_encrypted');

    // Un estado viejo (sin «encrypted») y un destino a mano: lo dice la copia.
    ($this->put)('backup-status', ['version' => 1, 'configured' => true, 'managed' => false, 'manual_remote' => 'caja:growth']);
    ($this->job)('mariadb', 'not_encrypted');
    expect(($this->keys)()['state'])->toBe('not_encrypted');
});

it('al cambiar a un destino cifrado, las llaves van con la próxima copia', function () {
    ($this->status)(['last_request' => ['id' => 'bkp_x1y2z3', 'action' => 'configure', 'state' => 'succeeded', 'finished_at' => '2026-12-21T10:00:00Z']]);
    ($this->job)('mariadb', 'saved');

    expect(($this->keys)()['state'])->toBe('pending');
});

it('si no se pudieron guardar o no abren los datos, lo dice', function () {
    ($this->status)();
    ($this->job)('mariadb', 'failed', ['state' => 'failed', 'code' => 'keys_failed', 'last_success' => ['finished_at' => '2026-12-19T03:20:00Z', 'name' => 'x', 'keys' => ['state' => 'saved']]]);
    ($this->job)('verify', 'mismatch', ['state' => 'failed', 'code' => 'keys_mismatch', 'last_success' => ['finished_at' => '2026-12-13T05:10:00Z', 'name' => 'x', 'keys' => ['state' => 'readable']]]);

    expect(($this->keys)())->toBe(['state' => 'failed', 'saved_at' => '2026-12-19T03:20:00Z', 'readable_at' => '2026-12-13T05:10:00Z', 'mismatch' => true]);
});

it('mientras corre la siguiente copia sigue sabiendo que la última las trae', function () {
    ($this->status)();
    ($this->job)('mariadb', null, ['state' => 'running', 'finished_at' => null, 'last_success' => ['finished_at' => '2026-12-20T03:20:00Z', 'name' => 'x', 'keys' => ['state' => 'saved']]]);

    expect(($this->keys)()['state'])->toBe('saved')->and(app(BackupHealth::class)->keys()['saved_at'])->toBe('2026-12-20T03:20:00Z');
});
