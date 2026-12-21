<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\Queue\FairRedisQueue;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Queue;

/**
 * Repaso del reparto justo de las colas (0.72.0, cada minuto): suelta los cupos de trabajos que se perdieron con el
 * servidor y hace entrar a los que esperan su turno. Con el reparto apagado (`IGR_QUEUE_FAIR=false`) entran todos.
 */
final class QueueSweepCommand extends Command
{
    protected $signature = 'igr:queue:sweep';

    protected $description = 'Hace entrar a la cola los trabajos que esperan el turno de su negocio';

    public function handle(): int
    {
        $moved = 0;
        foreach (self::queues() as $queue => $connection) {
            $driver = Queue::connection($connection);
            if ($driver instanceof FairRedisQueue) {
                $moved += $driver->sweep($queue);
            }
        }
        if ($moved > 0) {
            $this->line(__('Entraron :n trabajos que esperaban su turno.', ['n' => $moved]));
        }

        return self::SUCCESS;
    }

    /** @return array<string, string> cola → conexión que la atiende */
    private static function queues(): array
    {
        $queues = [];
        foreach ((array) config('horizon.defaults', []) as $supervisor) {
            foreach ((array) ($supervisor['queue'] ?? []) as $queue) {
                $queues[(string) $queue] = (string) ($supervisor['connection'] ?? 'redis');
            }
        }

        return $queues;
    }
}
