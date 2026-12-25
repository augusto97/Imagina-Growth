<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Feed\Actions;

use App\Domain\Commerce\Feed\Jobs\ProductFeedJob;
use App\Domain\Commerce\Feed\Support\FeedTask;
use App\Domain\Commerce\Models\ProductFeed;

/** Vuelve a mirar el archivo de la tienda (0.95.0): dos veces al día, o cuando alguien toca «Actualizar ahora». Uno que se subió no se actualiza solo. */
final class RefreshProductFeed
{
    public function handle(ProductFeed $feed, bool $manual = false): bool
    {
        return $feed->status === ProductFeed::ACTIVE && $feed->source === 'url' && FeedTask::take($feed, 'refreshing', $manual ? ProductFeedJob::REFRESH_NOW : ProductFeedJob::REFRESH);
    }
}
