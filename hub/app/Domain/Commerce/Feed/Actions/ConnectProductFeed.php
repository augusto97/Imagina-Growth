<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Feed\Actions;

use App\Domain\Commerce\Feed\FeedStore;
use App\Domain\Commerce\Feed\Jobs\ProductFeedJob;
use App\Domain\Commerce\Feed\Support\FeedTask;
use App\Domain\Commerce\Models\ProductFeed;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/** El enlace o el archivo de donde salen los productos de una web (0.95.0). Queda como borrador, con su muestra: el catálogo no cambia hasta usarlo. */
final class ConnectProductFeed
{
    public function link(Site $site, string $url, ?User $user = null): ProductFeed
    {
        return $this->draft($site, ['source' => 'url', 'url' => trim($url)], $user);
    }

    public function file(Site $site, UploadedFile $file, ?User $user = null): ProductFeed
    {
        return $this->draft($site, ['source' => 'file', 'filename' => mb_substr($file->getClientOriginalName(), 0, 255)], $user, $file);
    }

    /** Quien estaba mirando otro empieza de nuevo. */
    public function discard(Site $site): void
    {
        foreach (ProductFeed::query()->withoutGlobalScopes()->where('workspace_id', $site->workspace_id)->where('site_id', $site->id)->where('status', ProductFeed::DRAFT)->get() as $draft) {
            FeedStore::forget($draft);
            $draft->delete();
        }
    }

    /** @param  array<string, string>  $source */
    private function draft(Site $site, array $source, ?User $user, ?UploadedFile $file = null): ProductFeed
    {
        $draft = DB::transaction(function () use ($site, $source, $user): ProductFeed {
            Site::query()->withoutGlobalScopes()->whereKey($site->id)->lockForUpdate()->value('id');
            $this->discard($site);

            return ProductFeed::query()->withoutGlobalScopes()->create($source + ['workspace_id' => $site->workspace_id, 'site_id' => $site->id, 'user_id' => $user?->id, 'status' => ProductFeed::DRAFT]);
        });
        if ($file !== null) {
            FeedStore::receive($draft, $file);
        }
        FeedTask::take($draft, 'reading', ProductFeedJob::LOOK);

        return $draft;
    }
}
