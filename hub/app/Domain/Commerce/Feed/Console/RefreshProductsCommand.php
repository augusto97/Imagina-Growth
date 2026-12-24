<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Feed\Console;

use App\Domain\Commerce\Feed\Actions\RefreshProductFeed;
use App\Domain\Commerce\Feed\Actions\RemoveProductFeed;
use App\Domain\Commerce\Feed\FeedStore;
use App\Domain\Commerce\Feed\Jobs\ProductFeedJob;
use App\Domain\Commerce\Feed\Support\FeedTask;
use App\Domain\Commerce\Feed\Update\UpdateProductFeed;
use App\Domain\Commerce\Models\Product;
use App\Domain\Commerce\Models\ProductFeed;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Support\SiteCapabilities;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Console\KeepGoing;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

/**
 * `igr:products:refresh` (0.95.0): cada diez minutos pone en la cola los archivos de productos a los que les toca (dos veces al día cada web, a su hora),
 * los que tienen una oferta que empieza o termina, y recoge lo que se quedó a medias. No lee ninguno: de eso se encarga `ProductFeedJob`.
 */
final class RefreshProductsCommand extends Command
{
    /** Archivos por vuelta: después de una caída llegan juntos los de muchas horas, y la cola es de todos. */
    private const PER_RUN = 30;

    protected $signature = 'igr:products:refresh';

    protected $description = 'Actualiza los productos de las webs que los tienen en un archivo.';

    public function handle(RefreshProductFeed $refresh, UpdateProductFeed $update, RemoveProductFeed $remove, CurrentWorkspace $current): int
    {
        $context = fn (ProductFeed $feed): array => ['workspace' => $feed->workspace_id, 'feed' => $feed->id];

        KeepGoing::each('products.refresh', $this->feeds()->where('task_at', '<', now()->subMinutes(FeedTask::LOST))->whereNotNull('task')->get(), function (ProductFeed $feed) use ($update, $current): void {
            $workspace = Workspace::query()->findOrFail($feed->workspace_id);
            $feed->site === null ?: $current->run($workspace, fn () => $update->lost($feed, $feed->site, $workspace));
        }, $context);

        KeepGoing::each('products.refresh', $this->feeds()->whereNull('task')->where(fn (Builder $q) => $q
            ->where(fn (Builder $w) => $w->where('status', ProductFeed::REMOVED)->where('removed_at', '<', now()->subDays(ProductFeed::UNDO_DAYS)))
            ->orWhere(fn (Builder $w) => $w->where('status', ProductFeed::DRAFT)->where('updated_at', '<', now()->subDays(ProductFeed::UNDO_DAYS))))->get(), $remove->forget(...), $context);

        KeepGoing::each('products.refresh', $this->live()->whereHas('site', fn (Builder $q) => $q->withoutGlobalScopes()->where('platform', 'woocommerce')->where('install', SiteCapabilities::PLUGIN))->get(), $this->handOver(...), $context);

        $due = $this->live()->where('next_at', '<=', now())->orderBy('next_at')->limit(self::PER_RUN)->get();
        KeepGoing::each('products.refresh', $due, fn (ProductFeed $feed) => $refresh->handle($feed), $context);
        $offers = $this->live()->where('offer_at', '<=', now())->orderBy('offer_at')->limit(self::PER_RUN)->get();
        KeepGoing::each('products.refresh', $offers, fn (ProductFeed $feed) => FeedTask::take($feed, 'refreshing', ProductFeedJob::OFFERS), $context);
        $this->info("Archivos por actualizar: {$due->count()} · con ofertas que cambian: {$offers->count()}");

        return self::SUCCESS;
    }

    /** La web pasó a tener el plugin con WooCommerce: cuando sus productos ya llegaron por ahí, los del archivo sobran. */
    private function handOver(ProductFeed $feed): void
    {
        if (Product::withoutWorkspaceScope()->where('workspace_id', $feed->workspace_id)->where('site_id', $feed->site_id)->whereNull('product_feed_id')->whereNull('deleted_at')->exists()) {
            app(RemoveProductFeed::class)->handle($feed);
            FeedStore::forget($feed);
        }
    }

    /** @return Builder<ProductFeed> los que están en uso en una web que sigue conectada, de un negocio abierto */
    private function live(): Builder
    {
        return $this->feeds()->where('status', ProductFeed::ACTIVE)->whereNull('task')
            ->whereHas('site', fn (Builder $q) => $q->withoutGlobalScopes()->whereNull('removed_at')->where('status', '<>', Site::STATUS_DISCONNECTED));
    }

    /** @return Builder<ProductFeed> */
    private function feeds(): Builder
    {
        return ProductFeed::query()->withoutGlobalScopes()->with('site')->whereIn('workspace_id', Workspace::query()->select('id')->whereNull('closed_at'));
    }
}
