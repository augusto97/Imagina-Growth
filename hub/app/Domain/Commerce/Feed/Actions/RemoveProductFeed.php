<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Feed\Actions;

use App\Domain\Commerce\Feed\FeedStore;
use App\Domain\Commerce\Models\Product;
use App\Domain\Commerce\Models\ProductFeed;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Quita el archivo de productos de una web (0.95.0): sus productos salen del catálogo y el agente deja de ofrecerlos. Durante una semana se puede
 * deshacer, y vuelven los mismos que estaban: los que ya no venían desde antes siguen fuera.
 */
final class RemoveProductFeed
{
    /** `products.status` de los que salieron con su archivo: así, al deshacer, no vuelven los que ya se habían quitado antes. */
    private const WITHDRAWN = 'withdrawn';

    public function __construct(private readonly RecordAuditLog $audit, private readonly ConnectProductFeed $drafts) {}

    public function handle(ProductFeed $feed, ?User $user = null): void
    {
        if ($feed->status !== ProductFeed::ACTIVE) {
            return;
        }
        $at = now();
        DB::transaction(function () use ($feed, $at): void {
            $this->products($feed)->whereNull('deleted_at')->update(['status' => self::WITHDRAWN, 'deleted_at' => $at, 'updated_at' => $at]);
            $feed->forceFill(['status' => ProductFeed::REMOVED, 'removed_at' => $at, 'task' => null, 'task_at' => null, 'question' => null])->save();
        });
        $this->audit->handle('product_feed.removed', $feed->site, ['host' => $feed->site?->host, 'products' => $feed->products], $feed->workspace_id, userId: $user?->id);
    }

    /** ¿Todavía se puede deshacer? Si después conectó otro, ya no. */
    public static function undoable(ProductFeed $feed): bool
    {
        return $feed->status === ProductFeed::REMOVED && $feed->removed_at !== null && $feed->removed_at->gt(now()->subDays(ProductFeed::UNDO_DAYS)) && $feed->site !== null && ProductFeed::activeFor($feed->site) === null;
    }

    public function undo(ProductFeed $feed, ?User $user = null): bool
    {
        if (! self::undoable($feed)) {
            return false;
        }
        DB::transaction(function () use ($feed): void {
            $this->products($feed)->where('status', self::WITHDRAWN)->update(['status' => 'publish', 'deleted_at' => null, 'updated_at' => now()]);
            $feed->forceFill(['status' => ProductFeed::ACTIVE, 'removed_at' => null, 'next_at' => $feed->source === 'url' ? now() : null])->save();
        });
        $this->audit->handle('product_feed.restored', $feed->site, ['host' => $feed->site?->host, 'products' => $feed->products], $feed->workspace_id, userId: $user?->id);

        return true;
    }

    /** Al quitar la web, sus productos también. */
    public function withSite(Site $site): void
    {
        $this->drafts->discard($site);
        $feed = ProductFeed::activeFor($site);
        if ($feed !== null) {
            $this->handle($feed);
        }
    }

    /** Pasó la semana: ya no se puede deshacer. Los productos quedan quitados, por lo que se conversó con ellos. */
    public function forget(ProductFeed $feed): void
    {
        FeedStore::forget($feed);
        $feed->delete();
    }

    /** @return Builder<Product> */
    private function products(ProductFeed $feed): Builder
    {
        return Product::withoutWorkspaceScope()->where('workspace_id', $feed->workspace_id)->where('site_id', $feed->site_id)->where('product_feed_id', $feed->id);
    }
}
