<?php

use App\Support\Pii\BlindIndex;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

/*
 * La prueba semanal de las copias (growth-backup-verify, docs/despliegue.md §6) abre un dato cifrado con
 * `growth-env check-data`, que corre como root y sin Laravel. Aquí se revisa contra lo que de verdad escribe la app: si
 * cambia el formato de `Crypt` o de `BlindIndex`, esta prueba lo dice antes que una copia sana aparezca como ilegible (0.84.0).
 */

beforeEach(function () {
    $this->tool = dirname(base_path()).'/infra/bin/growth-env';
    if (! is_file($this->tool)) {
        $this->markTestSkipped('Sin el monorepo (infra/bin/growth-env).');
    }
    $this->appKey = 'base64:'.base64_encode(random_bytes(32));
    $this->indexKey = 'base64:'.base64_encode(random_bytes(32));
    Crypt::swap(new Encrypter(base64_decode(substr($this->appKey, 7)), 'AES-256-CBC'));
    config(['igr.blind_index_key' => $this->indexKey]);
    BlindIndex::flush();
    $this->wsId = strtolower((string) Str::ulid());
    /** @var Closure(array<string, string>, list<list<string>>): array{0: string, 1: int, 2: string} */
    $this->check = function (array $env, array $rows): array {
        $file = tempnam(sys_get_temp_dir(), 'env');
        file_put_contents($file, implode("\n", array_map(fn (string $k, string $v): string => "{$k}={$v}", array_keys($env), $env))."\n");
        $process = new Process([PHP_BINARY, $this->tool, 'check-data', $file]);
        $process->setInput(implode("\n", array_map(fn (array $r): string => implode("\t", $r), $rows))."\n");
        $process->run();
        unlink($file);

        return [$process->getOutput(), (int) $process->getExitCode(), $process->getErrorOutput()];
    };
    $this->env = fn (array $over = []): array => [...['APP_KEY' => $this->appKey, 'IGR_BLIND_INDEX_KEY' => $this->indexKey], ...$over];
    $this->rows = [
        ['email', $this->wsId, Crypt::encryptString('Ana.Núñez@Cliente.test'), BlindIndex::email($this->wsId, 'Ana.Núñez@Cliente.test')],
        ['phone', $this->wsId, Crypt::encryptString('+573001234567'), BlindIndex::phone($this->wsId, '+573001234567')],
    ];
});

afterEach(fn () => BlindIndex::flush());

it('con las llaves de la app abre el dato y encuentra su índice, sin mostrar nada', function () {
    [$out, $code, $err] = ($this->check)(($this->env)(), $this->rows);

    expect($out)->toBe('ok')->and($code)->toBe(0)->and($err)->toBe('');
});

it('un secreto guardado con encrypt() también sirve cuando no hay contactos', function () {
    [$out, $code] = ($this->check)(($this->env)(), [['secret', '', Crypt::encrypt('JBSWY3DPEHPK3PXP'), 'NULL']]);

    expect($out)->toBe('ok')->and($code)->toBe(0);
});

it('con la llave de antes (APP_PREVIOUS_KEYS) también abre', function () {
    [$out] = ($this->check)(($this->env)(['APP_KEY' => 'base64:'.base64_encode(random_bytes(32)), 'APP_PREVIOUS_KEYS' => $this->appKey]), $this->rows);

    expect($out)->toBe('ok');
});

it('dice cuál llave no corresponde', function () {
    $other = 'base64:'.base64_encode(random_bytes(32));

    expect(($this->check)(($this->env)(['APP_KEY' => $other]), $this->rows))->toBe(['app_key', 5, ''])
        ->and(($this->check)(($this->env)(['APP_KEY' => '']), $this->rows)[0])->toBe('app_key')
        ->and(($this->check)(($this->env)(['IGR_BLIND_INDEX_KEY' => $other]), $this->rows))->toBe(['blind_index', 5, '']);
});

it('una fila rara no da una falsa alarma y sin filas no afirma nada', function () {
    $odd = ['email', $this->wsId, 'esto-no-es-un-dato-cifrado', 'x'];

    expect(($this->check)(($this->env)(), [$odd, ...$this->rows])[0])->toBe('ok')
        ->and(($this->check)(($this->env)(), [])[0])->toBe('empty');
});
