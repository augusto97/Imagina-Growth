<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Feed\Http;

use App\Domain\Commerce\Feed\Actions\RemoveProductFeed;
use App\Domain\Commerce\Feed\Catalog\FeedMoney;
use App\Domain\Commerce\Feed\Source\FeedUrl;
use App\Domain\Commerce\Feed\Support\FeedAge;
use App\Domain\Commerce\Feed\Support\FeedProblemText;
use App\Domain\Commerce\Models\ProductFeed;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Support\SiteCapabilities;
use App\Domain\Strategies\Support\StrategyContext;
use App\Domain\Workspaces\Models\Workspace;

/** «Tus productos» de una web para el panel (0.95.0): el archivo en uso, el que alguien está mirando y el que se quitó y todavía se puede deshacer. */
final class ProductFeedView
{
    /** @return array<string, mixed> */
    public static function for(Site $site, Workspace $workspace): array
    {
        $feed = ProductFeed::activeFor($site);
        $draft = ProductFeed::draftFor($site);
        $removed = $feed !== null ? null : ProductFeed::query()->withoutGlobalScopes()->where('workspace_id', $site->workspace_id)->where('site_id', $site->id)->where('status', ProductFeed::REMOVED)->latest('removed_at')->first();

        return [
            'platform' => $site->platform,
            'suggested_url' => $site->platform === 'shopify' ? FeedUrl::shopify($site) : null,
            // A quien vende servicios no se le habla de productos hasta que los pida.
            'shop' => SiteCapabilities::sells($site) || ! StrategyContext::for($workspace)->speaksServices(),
            'currency' => $site->currency ?: $workspace->currency,
            'feed' => $feed === null ? null : self::source($feed, $site) + [
                'products' => $feed->products,
                'data_at' => $feed->data_at?->toIso8601String(),
                'changed_at' => $feed->changed_at?->toIso8601String(),
                'next_at' => $feed->next_at?->toIso8601String(),
                'stale' => FeedAge::of($feed->data_at) === FeedAge::STALE,
                'question' => self::question($feed->question),
                'history' => array_map(fn (array $entry): array => $entry['kind'] === 'failed' ? ['problem' => FeedProblemText::of((string) ($entry['reason'] ?? ''))['title']] + $entry : $entry, $feed->history ?? []),
            ],
            'draft' => $draft === null ? null : self::source($draft, $site) + [
                'look' => $draft->look === null ? null : ['question' => self::question($draft->look['question'] ?? null)] + $draft->look,
            ],
            'removed' => $removed === null || ! RemoveProductFeed::undoable($removed) ? null : [
                'products' => $removed->products,
                'until' => $removed->removed_at?->copy()->addDays(ProductFeed::UNDO_DAYS)->toIso8601String(),
            ],
        ];
    }

    /** @return array<string, mixed> */
    private static function source(ProductFeed $feed, Site $site): array
    {
        $problem = $feed->problem;

        return [
            'id' => $feed->publicId(),
            'source' => $feed->source,
            'link' => $feed->url === null ? null : FeedUrl::short($feed->url),
            'filename' => $feed->filename,
            'format' => $feed->format,
            'task' => $feed->task,
            'problem' => $problem === null ? null : ['reason' => $problem['reason'], 'at' => $problem['at']] + FeedProblemText::of($problem['reason'], $problem['params'], $site->platform),
        ];
    }

    /**
     * Lo que solo el dueño sabe, con lo que hace falta para contestarlo sin adivinar: un precio que se puede leer de dos formas va con las dos.
     *
     * @param  array<string, mixed>|null  $question
     * @return array<string, mixed>|null
     */
    private static function question(?array $question): ?array
    {
        $kind = $question['kind'] ?? $question['key'] ?? null;
        if ($question === null || $kind === null) {
            return null;
        }
        if (in_array($kind, ['fewer', 'prices'], true)) {
            return ['kind' => $kind, 'before' => (int) $question['before'], 'after' => (int) $question['after'], 'examples' => $question['examples'] ?? [], 'answered' => ($question['answer'] ?? null) === 'no'];
        }
        $asks = ['kind' => $kind, 'name' => $question['name'] ?? '', 'raw' => $question['raw'] ?? ''];
        if ($kind !== 'decimal') {
            return $asks;
        }
        $currency = (string) ($question['currency'] ?? '');
        $read = FeedMoney::read($asks['raw']);

        return $asks + ['options' => array_map(fn (string $decimal): array => ['value' => $decimal, 'price' => $read->amount($decimal, $currency), 'currency' => $currency], ($question['sign'] ?? '.') === '.' ? [',', '.'] : ['.', ','])];
    }
}
