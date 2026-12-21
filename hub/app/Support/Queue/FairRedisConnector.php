<?php

declare(strict_types=1);

namespace App\Support\Queue;

use Illuminate\Queue\Connectors\RedisConnector;
use Illuminate\Support\Arr;

/** El conector de las colas con reparto justo entre negocios (`FairRedisQueue`): driver `redis-fair` en config/queue.php. */
final class FairRedisConnector extends RedisConnector
{
    /**
     * @param  array<string, mixed>  $config
     */
    #[\Override]
    public function connect(array $config): FairRedisQueue
    {
        return new FairRedisQueue(
            $this->redis,
            (string) $config['queue'],
            Arr::get($config, 'connection', $this->connection),
            (int) Arr::get($config, 'retry_after', 60),
            Arr::get($config, 'block_for'),
            (bool) Arr::get($config, 'after_commit', false),
            (int) Arr::get($config, 'migration_batch_size', -1),
        );
    }
}
