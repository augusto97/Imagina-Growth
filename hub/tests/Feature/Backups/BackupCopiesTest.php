<?php

use App\Domain\Backups\Support\BackupState;
use Illuminate\Support\Facades\Hash;

/*
 * «Volver a una copia» (0.97.0, docs/despliegue.md §6.2): el panel dice qué copias hay y da el comando; restaurar lo hace
 * growth-restore en el servidor (infra/tests/restore/run.sh y infra/tests/install/e2e-restore.sh).
 */

beforeEach(function () {
    $this->stateDir = sys_get_temp_dir().'/growth-copies-'.bin2hex(random_bytes(6));
    mkdir($this->stateDir);
    config(['growth.state_path' => $this->stateDir]);
    $this->admin = $this->userWith2fa(['is_platform_admin' => true, 'password' => Hash::make('clave-admin-2026')]);
    $this->put = fn (string $file, array $data) => file_put_contents("{$this->stateDir}/{$file}.json", json_encode($data));
    $this->show = fn () => $this->actingAs($this->admin)->getJson('/api/platform/backups')->assertOk();
});

afterEach(fn () => exec('rm -rf '.escapeshellarg($this->stateDir)));

it('muestra las copias del destino, y solo las que tienen el nombre de una copia', function () {
    expect(($this->show)()->json('copies'))->toBeNull();
    ($this->put)('backup-copies', ['version' => 1, 'updated_at' => '2026-12-28T04:00:00Z', 'error' => null, 'copies' => [
        ['stamp' => '20261228T031500Z', 'at' => '2026-12-28T03:15:00Z', 'size_bytes' => 1048576, 'keys' => true, 'events' => 'full-20261228-034500.zip'],
        ['stamp' => '20261227T031500Z', 'size_bytes' => null, 'keys' => false, 'events' => null],
        ['stamp' => '20261226T031500Z; rm -rf /', 'size_bytes' => 1, 'keys' => true, 'events' => null],
        ['stamp' => "20261226T031500Z\n", 'size_bytes' => 1, 'keys' => true, 'events' => null],
        'otra cosa',
    ]]);

    expect(($this->show)()->json('copies'))->toBe([
        'updated_at' => '2026-12-28T04:00:00Z',
        'items' => [
            ['stamp' => '20261228T031500Z', 'at' => '2026-12-28T03:15:00+00:00', 'size_bytes' => 1048576, 'keys' => true, 'events' => true],
            ['stamp' => '20261227T031500Z', 'at' => '2026-12-27T03:15:00+00:00', 'size_bytes' => null, 'keys' => false, 'events' => false],
        ],
        'error' => null,
    ]);
});

it('si el destino no contesta, lo dice sin perder la lista que había', function () {
    ($this->put)('backup-copies', ['version' => 1, 'updated_at' => null, 'copies' => null, 'error' => ['code' => 'drive_reauth', 'message' => 'x', 'at' => '2026-12-28T04:00:00Z']]);

    expect(($this->show)()->json('copies'))->toBe(['updated_at' => null, 'items' => null, 'error' => ['code' => 'drive_reauth', 'message' => 'x', 'at' => '2026-12-28T04:00:00Z']]);
});

it('avisa mientras una restauración no se cierre', function () {
    expect(($this->show)()->json('restored'))->toBeNull();
    ($this->put)('backup-restore', ['version' => 1, 'state' => 'restored', 'stamp' => '20261228T031500Z', 'at' => '2026-12-28T15:00:00Z']);
    expect(($this->show)()->json('restored'))->toBe(['stamp' => '20261228T031500Z', 'at' => '2026-12-28T15:00:00Z']);
    foreach (['closed', 'undone'] as $state) {
        ($this->put)('backup-restore', ['version' => 1, 'state' => $state, 'stamp' => '20261228T031500Z', 'at' => '2026-12-28T15:00:00Z']);
        expect(($this->show)()->json('restored'))->toBeNull();
    }
});

it('pide la lista al servidor, con un destino guardado y sin otro pedido en curso', function () {
    $this->actingAs($this->admin)->postJson('/api/platform/backups/copies')->assertStatus(422)->assertJsonPath('error', 'not_configured');
    ($this->put)('backup-status', ['version' => 1, 'configured' => true, 'managed' => true]);
    $this->actingAs($this->admin)->postJson('/api/platform/backups/copies')->assertStatus(202)->assertJsonPath('pending.action', 'list_copies');
    $request = json_decode((string) file_get_contents("{$this->stateDir}/".BackupState::REQUEST), true);
    expect($request)->toMatchArray(['action' => 'list_copies', 'requested_by' => $this->admin->publicId()])
        ->and(array_keys($request))->toBe(['id', 'action', 'requested_by', 'requested_at']);
    $this->actingAs($this->admin)->postJson('/api/platform/backups/copies')->assertStatus(409);
});

it('nadie más puede ver las copias ni pedirlas', function () {
    $user = $this->userWith2fa(['is_platform_admin' => false]);
    $this->actingAs($user)->postJson('/api/platform/backups/copies')->assertForbidden();
});
