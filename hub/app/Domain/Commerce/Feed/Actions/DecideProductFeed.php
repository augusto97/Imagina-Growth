<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Feed\Actions;

use App\Domain\Commerce\Feed\Catalog\FeedAnswers;
use App\Domain\Commerce\Feed\FeedStore;
use App\Domain\Commerce\Feed\Jobs\ProductFeedJob;
use App\Domain\Commerce\Feed\Support\FeedTask;
use App\Domain\Commerce\Models\ProductFeed;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\User;

/** Lo que el dueño contesta sobre su archivo de productos (0.95.0): la moneda, cómo leer un precio, y si está bien un cambio grande. */
final class DecideProductFeed
{
    public function __construct(private readonly RecordAuditLog $audit) {}

    /** «Sí, quítalos» o «Sí, son los precios nuevos». */
    public function yes(ProductFeed $feed, ?User $user = null): bool
    {
        if (! self::asks($feed) || ! FeedStore::has($feed, FeedStore::WAITING) || ! FeedTask::take($feed, 'saving', ProductFeedJob::ACCEPT)) {
            return false;
        }
        $this->audit->handle('product_feed.change_accepted', $feed->site, ['host' => $feed->site?->host] + self::facts($feed), $feed->workspace_id, userId: $user?->id);

        return true;
    }

    /** «No, deja los que estaban»: queda anotado y no se vuelve a preguntar por lo mismo. */
    public function no(ProductFeed $feed, ?User $user = null): bool
    {
        if (! self::asks($feed)) {
            return false;
        }
        $feed->forceFill(['question' => ['answer' => 'no'] + (array) $feed->question])->save();
        $this->audit->handle('product_feed.change_refused', $feed->site, ['host' => $feed->site?->host] + self::facts($feed), $feed->workspace_id, userId: $user?->id);

        return true;
    }

    /**
     * Se pregunta una vez y se guarda: sirve para la muestra y para un archivo en uso que cambió.
     *
     * @param  array<string, string>  $answers  `currency` o `decimal`
     */
    public function answer(ProductFeed $feed, array $answers, ?User $user = null): bool
    {
        $said = array_filter(get_object_vars(FeedAnswers::from($answers)));
        if ($said === [] || $feed->task !== null) {
            return false;
        }
        $feed->forceFill(['answers' => $said + (array) $feed->answers])->save();
        $draft = $feed->status === ProductFeed::DRAFT;
        if (! $draft && ! FeedStore::has($feed, FeedStore::WAITING)) {
            return false;
        }
        $this->audit->handle('product_feed.answered', $feed->site, ['host' => $feed->site?->host] + $said, $feed->workspace_id, userId: $user?->id);

        return FeedTask::take($feed, $draft ? 'reading' : 'refreshing', $draft ? ProductFeedJob::LOOK : ProductFeedJob::CHECK);
    }

    private static function asks(ProductFeed $feed): bool
    {
        return $feed->status === ProductFeed::ACTIVE && in_array($feed->question['kind'] ?? null, ['fewer', 'prices'], true);
    }

    /** @return array<string, mixed> */
    private static function facts(ProductFeed $feed): array
    {
        return array_intersect_key((array) $feed->question, ['kind' => 1, 'before' => 1, 'after' => 1]);
    }
}
