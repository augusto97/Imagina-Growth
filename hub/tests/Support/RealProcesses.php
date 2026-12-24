<?php

declare(strict_types=1);

namespace Tests\Support;

use Closure;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Symfony\Component\Uid\Ulid;
use Throwable;

/**
 * Carreras de verdad: varios procesos con su propia conexión a MariaDB y a Redis, a la vez. Una prueba normal corre dentro de una
 * transacción que nadie más ve; `shareWithProcesses` la confirma y `forgetShared` borra después todo lo que dejó.
 *
 * Uso: `rememberTables()` antes de crear nada, `shareWithProcesses()` con los datos listos, `atOnce([...])` las veces que haga falta y
 * `forgetShared()` en `afterEach`.
 */
trait RealProcesses
{
    /** @var list<string>|null las tablas que estaban vacías al empezar */
    private ?array $emptyTables = null;

    public function rememberTables(): void
    {
        if (! function_exists('pcntl_fork') || ! function_exists('posix_kill')) {
            $this->markTestSkipped('Sin pcntl no hay procesos.');
        }
        $this->emptyTables = array_values(array_diff($this->tables(), $this->tablesWithRows($this->tables())));
    }

    public function shareWithProcesses(): void
    {
        DB::commit();
    }

    /**
     * Corre cada función en su propio proceso, empezando todas en el mismo instante, y espera a que terminen.
     *
     * @param  array<array-key, Closure(): mixed>  $tasks
     * @param  int  $jitterMicros  hasta cuánto se demora cada una en empezar, al azar: cambia quién llega primero
     * @return array<array-key, mixed> lo que devolvió cada una, el error como texto (`error: …`) o null si el proceso murió
     */
    public function atOnce(array $tasks, int $jitterMicros = 0): array
    {
        // Nadie comparte un socket con otro proceso: cada quien abre los suyos.
        DB::disconnect();
        foreach (array_keys(app('redis')->connections() ?? []) as $name) {
            Redis::purge($name);
        }
        $dir = sys_get_temp_dir().'/igr-race-'.getmypid().'-'.bin2hex(random_bytes(4));
        mkdir($dir);
        $start = microtime(true) + 0.05 + 0.02 * count($tasks);
        $children = [];
        foreach ($tasks as $key => $task) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                try {
                    Ulid::generate(new DateTimeImmutable('@1')); // que no siga la cuenta del padre: dos procesos harían el mismo
                    mt_srand();
                    DB::connection()->getPdo();
                    while (microtime(true) < $start) {
                        usleep(50);
                    }
                    if ($jitterMicros > 0) {
                        usleep(random_int(0, $jitterMicros));
                    }
                    $result = $task();
                } catch (Throwable $e) {
                    $result = 'error: '.$e::class.' '.$e->getMessage();
                }
                file_put_contents($dir.'/'.$key, serialize($result));
                posix_kill(posix_getpid(), SIGKILL); // sin destructores ni cierres: la prueba es del padre
            }
            $children[$key] = $pid;
        }
        $results = [];
        foreach ($children as $key => $pid) {
            pcntl_waitpid($pid, $status);
            $results[$key] = is_file($dir.'/'.$key) ? unserialize((string) file_get_contents($dir.'/'.$key)) : null;
        }
        array_map('unlink', glob($dir.'/*') ?: []);
        rmdir($dir);

        return $results;
    }

    /** Borra todo lo que la prueba dejó confirmado. */
    public function forgetShared(): void
    {
        if ($this->emptyTables === null) {
            return;
        }
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        foreach ($this->tablesWithRows($this->emptyTables) as $table) {
            DB::table($table)->delete();
        }
        DB::statement('SET FOREIGN_KEY_CHECKS=1');
    }

    /** @return list<string> */
    private function tables(): array
    {
        return array_values(array_map(fn (object $r): string => (string) $r->name, DB::select("SELECT table_name AS name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE' ORDER BY table_name")));
    }

    /**
     * @param  list<string>  $tables
     * @return list<string>
     */
    private function tablesWithRows(array $tables): array
    {
        return array_values(array_map(fn (object $r): string => (string) $r->name,
            DB::select(implode(' UNION ALL ', array_map(fn (string $t): string => "(SELECT '{$t}' AS name FROM `{$t}` LIMIT 1)", $tables)))));
    }
}
