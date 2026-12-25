<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Feed\Support;

use App\Domain\Commerce\Feed\Jobs\ProductFeedJob;
use App\Domain\Commerce\Models\ProductFeed;

/** Un solo trabajo a la vez por archivo (0.95.0): lo aparta y lo manda a la cola. Si otro ya lo tiene, no hace nada. */
final class FeedTask
{
    /**
     * Minutos sin terminar para darlo por perdido. Uno que se cortó vuelve solo a los 32 (`retry_after` de redis-long): antes no se toca.
     */
    public const LOST = 45;

    /** @param  'reading'|'saving'|'refreshing'  $name  lo que muestra la pantalla mientras tanto */
    public static function take(ProductFeed $feed, string $name, string $do): bool
    {
        $taken = ProductFeed::query()->withoutGlobalScopes()->whereKey($feed->id)->whereNull('task')->update(['task' => $name, 'task_at' => now()]) === 1;
        if ($taken) {
            ProductFeedJob::dispatch($feed->workspace_id, $feed->id, $do)->afterCommit();
        }

        return $taken;
    }
}
