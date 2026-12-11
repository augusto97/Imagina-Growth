<?php

declare(strict_types=1);

namespace App\Domain\Reviews\Actions;

use App\Domain\Intelligence\Ai\Features\Summaries\ShopperReviewSummary;
use App\Domain\Intelligence\Ai\Support\AiAvailability;
use App\Domain\Reviews\Models\ProductReviewSummary;
use App\Domain\Reviews\Models\Review;
use App\Domain\Reviews\Support\PublicReviewCache;
use App\Domain\Reviews\Support\ReviewSettings;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * «Lo que dicen los clientes» (0.34.0, revisión de módulos W10, modulos.md M15): escribe o renueva el resumen con IA
 * de cada producto con al menos `MIN_REVIEWS` reseñas publicadas con texto, solo si sus reseñas cambiaron desde la
 * última vez (`fingerprint`: cuántas publicadas y cuándo cambió la última), los de más reseñas primero y hasta
 * `MAX_PER_RUN` por vuelta. Borra los de productos que ya no llegan al mínimo. Con «Resumen con IA en la ficha»
 * apagado no escribe nada (lo guardado se queda, pero no se muestra); sin IA disponible (`AiAvailability`) solo borra.
 * Lo corre `igr:reviews:summaries` cada semana y al guardar los ajustes. La ficha lo lee sin llamar a la IA.
 * Con `$budgetSeconds` deja de pedir resúmenes nuevos al pasar ese tiempo (el trabajo de la cola cabe en su
 * `timeout`); `pending` dice cuántos productos quedaron sin intentar en esta vuelta.
 */
final class RefreshProductReviewSummaries
{
    public const MIN_REVIEWS = 3;

    public const MAX_PER_RUN = 40;

    public function __construct(
        private readonly ShopperReviewSummary $writer,
        private readonly AiAvailability $availability,
        private readonly CurrentWorkspace $current,
    ) {}

    /** @return array{written: int, removed: int, skipped: string|null, pending: int} */
    public function handle(Workspace $workspace, int $limit = self::MAX_PER_RUN, ?int $budgetSeconds = null): array
    {
        $deadline = $budgetSeconds !== null ? microtime(true) + $budgetSeconds : null;

        return $this->current->run($workspace, function () use ($workspace, $limit, $deadline): array {
            $published = fn (): Builder => Review::query()->where('status', 'published')->whereNotNull('external_product_id');
            $rows = $published()
                ->groupBy('site_id', 'external_product_id')
                ->selectRaw("site_id, external_product_id, COUNT(*) AS total, SUM(CASE WHEN body IS NOT NULL AND body <> '' THEN 1 ELSE 0 END) AS with_text, MAX(updated_at) AS last_change")
                ->get();
            $qualifying = [];
            foreach ($rows as $row) {
                if ((int) $row->getAttribute('with_text') >= self::MIN_REVIEWS) {
                    $key = $row->getAttribute('site_id').'|'.$row->getAttribute('external_product_id');
                    $qualifying[$key] = [
                        'site_id' => (string) $row->getAttribute('site_id'),
                        'product' => (string) $row->getAttribute('external_product_id'),
                        'total' => (int) $row->getAttribute('total'),
                        'fingerprint' => md5($row->getAttribute('total').'|'.$row->getAttribute('last_change')),
                    ];
                }
            }

            $existing = ProductReviewSummary::query()->get(['id', 'site_id', 'external_product_id', 'fingerprint'])
                ->keyBy(fn (ProductReviewSummary $s) => $s->site_id.'|'.$s->external_product_id);
            $touched = [];
            $removed = 0;
            foreach ($existing as $key => $summary) {
                if (! isset($qualifying[$key])) {
                    $summary->delete();
                    $touched[$summary->site_id] = true;
                    $removed++;
                }
            }

            $skipped = null;
            $written = 0;
            $pending = 0;
            if (! ReviewSettings::for($workspace)['storefront']['ai_summary']) {
                $skipped = 'off';
            } elseif ($this->availability->reason($workspace->id) !== null) {
                $skipped = 'ai';
            } else {
                $todo = array_filter($qualifying, fn (array $q, string $key) => ($existing->get($key)?->fingerprint) !== $q['fingerprint'], ARRAY_FILTER_USE_BOTH);
                uasort($todo, fn (array $a, array $b) => $b['total'] <=> $a['total']);
                $pending = count($todo);
                foreach (array_slice($todo, 0, max(0, $limit), true) as $q) {
                    if ($deadline !== null && microtime(true) >= $deadline) {
                        break;
                    }
                    $pending--;
                    $done = $this->write($workspace, $q);
                    if ($done) {
                        $written++;
                        $touched[$q['site_id']] = true;
                    } elseif ($this->availability->reason($workspace->id) !== null) {
                        $skipped = 'ai';
                        break;
                    }
                }
            }
            foreach (array_keys($touched) as $siteId) {
                PublicReviewCache::bump((string) $siteId);
            }

            return ['written' => $written, 'removed' => $removed, 'skipped' => $skipped, 'pending' => $skipped === null ? $pending : 0];
        });
    }

    /** @param  array{site_id: string, product: string, total: int, fingerprint: string}  $q */
    private function write(Workspace $workspace, array $q): bool
    {
        $base = fn (): Builder => Review::query()->where('status', 'published')->where('site_id', $q['site_id'])->where('external_product_id', $q['product']);
        $distribution = [];
        $sum = 0;
        foreach ($base()->selectRaw('rating, COUNT(*) AS c')->groupBy('rating')->pluck('c', 'rating') as $stars => $c) {
            $distribution[(string) $stars] = (int) $c;
            $sum += (int) $stars * (int) $c;
        }
        $count = array_sum($distribution);
        $average = $count > 0 ? round($sum / $count, 1) : null;
        $reviews = array_values($base()->where(fn (Builder $w) => $w->whereNotNull('body')->where('body', '!=', ''))
            ->orderByDesc('published_at')->orderByDesc('id')->limit(ShopperReviewSummary::REVIEWS_MAX)
            ->get(['rating', 'title', 'body'])
            ->map(fn (Review $r) => ['rating' => (int) $r->rating, 'title' => $r->title, 'body' => $r->body])->all());
        $out = $this->writer->write($workspace->id, $reviews, $count, $average, $distribution);
        if ($out === null) {
            return false;
        }
        $now = CarbonImmutable::now();
        DB::transaction(function () use ($q, $out, $count, $average, $now): void {
            $summary = ProductReviewSummary::query()->where('site_id', $q['site_id'])->where('external_product_id', $q['product'])->lockForUpdate()->first()
                ?? new ProductReviewSummary(['site_id' => $q['site_id'], 'external_product_id' => $q['product']]);
            $summary->fill([
                'summary' => $out['summary'],
                'positives' => $out['positives'],
                'negatives' => $out['negatives'],
                'reviews_count' => $count,
                'average' => $average,
                'fingerprint' => $q['fingerprint'],
                'generated_at' => $now,
            ])->save();
        });

        return true;
    }
}
