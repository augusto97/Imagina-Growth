<?php

declare(strict_types=1);

namespace App\Support\Queue;

use Illuminate\Queue\Jobs\RedisJob;
use Laravel\Horizon\Events\JobPending;
use Laravel\Horizon\Events\JobPushed;
use Laravel\Horizon\Events\JobsMigrated;
use Laravel\Horizon\JobPayload;
use Laravel\Horizon\RedisQueue;

/**
 * La cola de Redis de Horizon con reparto justo entre negocios (0.72.0, docs/rendimiento.md §9). Igual que la de siempre
 * (los mismos workers, el mismo panel) salvo en tres momentos:
 *
 * - **Entrar** (un trabajo nuevo o uno aplazado al que le llegó la hora): si el negocio ya tiene su cupo ocupado
 *   (`FairShare::window`), espera en una lista suya.
 * - **Terminar o aplazarse:** suelta el cupo y entra el siguiente de ese negocio, al final de la cola.
 * - **Vaciar y contar:** también los que esperan.
 *
 * Así cada negocio tiene como mucho su cupo delante de los demás, y uno solo sigue usando todos los procesos. Los
 * trabajos sin negocio no esperan turno. `igr:queue:sweep` (cada minuto) recupera un cupo que se haya perdido.
 */
final class FairRedisQueue extends RedisQueue
{
    /**
     * @param  mixed  $job
     * @param  string  $queue
     * @param  mixed  $data
     * @return array<string, mixed>
     */
    #[\Override]
    protected function createPayloadArray($job, $queue, $data = '')
    {
        $payload = parent::createPayloadArray($job, $queue, $data);
        $workspace = FairShare::workspaceOf($job);
        if ($workspace !== null) {
            $payload[FairShare::FIELD] = $workspace;
        }

        return $payload;
    }

    /**
     * @param  string  $payload
     * @param  \UnitEnum|string|null  $queue
     * @param  array<string, mixed>  $options
     * @return mixed
     */
    #[\Override]
    public function pushRaw($payload, $queue = null, array $options = [])
    {
        $prepared = (new JobPayload($payload))->prepare($this->lastPushed);
        $name = $this->getQueue($queue);
        $this->event($name, new JobPending($prepared->value));
        $this->script(FairLua::push(), 1, $this->getQueueRedisKey($queue), $prepared->value, $this->currentTime(), $this->window($name));
        $this->event($name, new JobPushed($prepared->value));

        return $prepared->id();
    }

    /**
     * @param  string  $from
     * @param  string  $to
     * @return array<int, string>
     */
    #[\Override]
    public function migrateExpiredJobs($from, $to)
    {
        $jobs = $this->script(FairLua::migrate(), 2, $from, $to, $this->currentTime(), $this->migrationBatchSize, $this->window($to));
        $jobs = is_array($jobs) ? $jobs : [];
        $this->event($to, new JobsMigrated($jobs));

        return $jobs;
    }

    /**
     * @param  string  $queue
     * @param  RedisJob  $job
     * @return void
     */
    #[\Override]
    public function deleteReserved($queue, $job)
    {
        parent::deleteReserved($queue, $job);
        $this->settle($queue, $job);
    }

    /**
     * @param  string  $queue
     * @param  RedisJob  $job
     * @param  int  $delay
     * @return void
     */
    #[\Override]
    public function deleteAndRelease($queue, $job, $delay)
    {
        parent::deleteAndRelease($queue, $job, $delay);
        // Aplazado: suelta el cupo mientras espera, y vuelve a pedirlo cuando le llegue la hora.
        $this->settle($queue, $job);
    }

    /**
     * @param  \UnitEnum|string|null  $queue
     * @return int
     */
    #[\Override]
    public function size($queue = null)
    {
        return (int) parent::size($queue) + $this->waitingSize($queue);
    }

    /**
     * Los que esperan el turno de su negocio.
     *
     * @param  \UnitEnum|string|null  $queue
     */
    public function waitingSize($queue = null): int
    {
        return (int) $this->script(FairLua::waiting(), 1, $this->getQueueRedisKey($queue));
    }

    /**
     * @param  \UnitEnum|string|null  $queue
     * @return int
     */
    #[\Override]
    public function clear($queue = null)
    {
        return (int) $this->script(FairLua::clear(), 1, $this->getQueueRedisKey($queue)) + (int) parent::clear($queue);
    }

    /** Recupera los cupos perdidos y hace entrar a los que esperan (`igr:queue:sweep`). Devuelve cuántos entraron. */
    public function sweep(string $queue): int
    {
        $now = $this->currentTime();
        $stale = $now - max(900, 2 * (int) $this->retryAfter);

        return (int) $this->script(FairLua::sweep(), 1, $this->getQueueRedisKey($queue), $now, $stale, $this->window($queue));
    }

    /**
     * @param  \UnitEnum|string|null  $queue
     */
    private function settle($queue, RedisJob $job): void
    {
        $payload = $job->payload();
        $workspace = $payload[FairShare::FIELD] ?? null;
        $id = $payload['id'] ?? null;
        if (! is_string($workspace) || ! is_string($id)) {
            return;
        }
        $this->script(FairLua::settle(), 1, $this->getQueueRedisKey($queue), $workspace, $id, $this->currentTime(), $this->window($this->getQueue($queue)));
    }

    private function script(string $script, int $keys, string|int|null ...$arguments): mixed
    {
        return $this->getConnection()->command('eval', [$script, $arguments, $keys]);
    }

    private function window(string $queue): int
    {
        return FairShare::window(str_replace('queues:', '', $queue));
    }
}
