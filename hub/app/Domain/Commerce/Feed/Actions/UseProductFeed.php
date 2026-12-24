<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Feed\Actions;

use App\Domain\Commerce\Feed\Jobs\ProductFeedJob;
use App\Domain\Commerce\Feed\Support\FeedTask;
use App\Domain\Commerce\Models\ProductFeed;
use App\Domain\Workspaces\Actions\RecordAuditLog;

/** «Usar estos productos» (0.95.0): la muestra estaba bien y no falta nada por contestar. */
final class UseProductFeed
{
    public function __construct(private readonly RecordAuditLog $audit) {}

    public function handle(ProductFeed $draft): bool
    {
        if ($draft->status !== ProductFeed::DRAFT || $draft->look === null || $draft->problem !== null || ($draft->look['question'] ?? null) !== null || ! FeedTask::take($draft, 'saving', ProductFeedJob::START)) {
            return false;
        }
        $this->audit->handle('product_feed.used', $draft->site, ['host' => $draft->site?->host, 'products' => $draft->look['products'] ?? null, 'source' => $draft->source], $draft->workspace_id);

        return true;
    }
}
