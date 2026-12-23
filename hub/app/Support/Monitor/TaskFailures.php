<?php

declare(strict_types=1);

namespace App\Support\Monitor;

use Carbon\CarbonImmutable;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Las tareas programadas que fallan vuelta tras vuelta (0.84.0, docs/despliegue.md §6): cuál, en qué negocio y desde cuándo.
 *
 * - **Entera:** el programador dice si falló (`ScheduledTaskFailed`) o salió bien, y ahí se olvida.
 * - **En un negocio:** `KeepGoing` sigue con los demás y lo anota aquí. Cada comando es una vuelta: al terminar, los negocios que
 *   esta vez no fallaron se olvidan. Así «vuelta tras vuelta» es de verdad seguidas y no la suma de tropiezos sueltos. Lo que
 *   pasa en una petición o en una cola no es una vuelta y no se cuenta.
 *
 * Todo esto es para avisar: si no se puede escribir (la base caída), la tarea sigue como si nada.
 */
final class TaskFailures
{
    public const TABLE = 'platform_task_failures';

    /** Lo que nadie volvió a tocar en este tiempo ya no se sabe: se olvida. */
    private const FORGET_DAYS = 4;

    /** El comando que está dando la vuelta en este proceso. */
    private static ?string $command = null;

    /** @var array<string, array<string, true>> tarea → los negocios que fallaron en esta vuelta */
    private static array $turn = [];

    /** Empieza un comando propio. Uno llamado desde otro es parte de la misma vuelta. */
    public static function begin(string $command): void
    {
        if (self::$command === null && preg_match('/^(igr|growth):/', $command) === 1) {
            self::$command = $command;
            self::$turn = [];
        }
    }

    /** Un negocio falló dentro de una tarea que sigue con los demás: cuenta una vez por vuelta. */
    public static function item(string $task, string $workspaceId, Throwable $e): void
    {
        if (self::$command === null || isset(self::$turn[$task][$workspaceId])) {
            return;
        }
        self::$turn[$task][$workspaceId] = true;
        self::add($task, $workspaceId, self::$command, $e);
    }

    /** Esta tarea trabajó negocio por negocio en esta vuelta (aunque ninguno haya fallado). */
    public static function ran(string $task): void
    {
        self::$turn[$task] ??= [];
    }

    /** Terminó el comando: los negocios que no fallaron en esta vuelta ya están bien. */
    public static function settle(string $command): void
    {
        if (self::$command !== $command) {
            return;
        }
        $turn = self::$turn;
        self::$command = null;
        self::$turn = [];
        foreach ($turn as $task => $failed) {
            self::quietly(fn () => DB::table(self::TABLE)->where('task', $task)->where('workspace_id', '!=', '')->whereNotIn('workspace_id', array_map(strval(...), array_keys($failed)))->delete());
        }
    }

    public static function failed(ScheduledTaskFailed $event): void
    {
        $task = self::name($event->task);
        if ($task !== null) {
            self::add($task, '', $task, $event->exception);
        }
    }

    public static function finished(ScheduledTaskFinished $event): void
    {
        $task = self::name($event->task);
        if ($task !== null && (int) $event->task->exitCode === 0) {
            self::quietly(fn () => DB::table(self::TABLE)->where('task', $task)->where('workspace_id', '')->delete());
        }
    }

    /**
     * Las que fallan vuelta tras vuelta, la más antigua primero: tres seguidas en diez minutos o más, o dos si corre pocas veces
     * al día.
     *
     * @return Collection<int, \stdClass>
     */
    public function repeated(): Collection
    {
        return DB::table(self::TABLE)->where('last_at', '>', now()->subDays(self::FORGET_DAYS))
            ->where(fn ($q) => $q->where(fn ($w) => $w->where('failures', '>=', 3)->whereRaw('last_at >= since + INTERVAL 10 MINUTE'))
                ->orWhere(fn ($w) => $w->where('failures', '>=', 2)->whereRaw('last_at >= since + INTERVAL 6 HOUR')))
            ->orderBy('since')->orderBy('id')->limit(50)->get();
    }

    /** Qué hace la tarea, en palabras: la descripción de su comando. Se guarda con la falla: el panel no carga los comandos. */
    private static function label(string $command): string
    {
        $known = app(Kernel::class)->all()[$command] ?? null;

        return $known !== null && $known->getDescription() !== '' ? $known->getDescription() : $command;
    }

    private static function add(string $task, string $workspaceId, string $command, Throwable $e): void
    {
        self::quietly(function () use ($task, $workspaceId, $command, $e): void {
            $now = CarbonImmutable::now();
            $row = ['last_at' => $now, 'label' => mb_substr(self::label($command), 0, 160), 'error' => mb_substr(class_basename($e).' · '.basename($e->getFile()).':'.$e->getLine(), 0, 160)];
            $where = ['task' => mb_substr($task, 0, 64), 'workspace_id' => $workspaceId];
            DB::table(self::TABLE)->where($where)->where('last_at', '<', $now->subDays(self::FORGET_DAYS))->delete();
            if (DB::table(self::TABLE)->insertOrIgnore($where + $row + ['since' => $now]) === 0) {
                DB::table(self::TABLE)->where($where)->increment('failures', 1, $row);
            }
        });
    }

    /** `igr:campaigns:tick` de la orden que corre el programador; null, las que no son un comando propio. */
    private static function name(Event $event): ?string
    {
        return preg_match('/\b((?:igr|growth):[a-z0-9:-]+)/', (string) $event->command, $m) === 1 ? $m[1] : null;
    }

    private static function quietly(callable $do): void
    {
        try {
            $do();
        } catch (Throwable) {
            // Sin base de datos no hay dónde anotarlo; de eso avisa `PlatformAlerts`.
        }
    }
}
