<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Feed\Update;

use App\Domain\Commerce\Feed\Catalog\FeedAnswers;
use App\Domain\Commerce\Feed\Catalog\FeedCatalog;
use App\Domain\Commerce\Feed\Catalog\FeedLook;
use App\Domain\Commerce\Feed\FeedClock;
use App\Domain\Commerce\Feed\FeedProblem;
use App\Domain\Commerce\Feed\FeedStore;
use App\Domain\Commerce\Feed\Source\FeedReading;
use App\Domain\Commerce\Feed\Source\ReadFeed;
use App\Domain\Commerce\Feed\Support\FeedNotices;
use App\Domain\Commerce\Models\ProductFeed;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;

/**
 * Lo que se hace con un archivo de productos, en la cola (0.95.0, docs/diseno/en-cualquier-web.md §4): leerlo para mostrar la muestra, ponerlo en uso
 * y mantenerlo al día.
 *
 * Al día quiere decir que un archivo malo no hace daño: si no abre, está cortado o no trae productos, se queda el anterior; si trae menos de la mitad
 * o los precios cambiaron de golpe, se queda el anterior y se pregunta. De cuándo es el dato (`data_at`) solo se mueve cuando la tienda confirmó lo que
 * está en uso, porque de eso depende lo que el agente promete.
 */
final class UpdateProductFeed
{
    /** Las últimas que se muestran. */
    private const HISTORY = 10;

    /** Veces seguidas sin poder antes de avisar. */
    private const PATIENCE = 2;

    public function __construct(private readonly ReadFeed $read, private readonly SaveFeedProducts $save) {}

    /**
     * La muestra de un borrador: lo lee si hace falta y dice cómo quedarían sus productos.
     *
     * @return bool false si todavía le faltan páginas: hay que volver a llamarlo
     */
    public function look(ProductFeed $draft, Site $site, Workspace $workspace): bool
    {
        try {
            if (! FeedStore::has($draft)) {
                $reading = $draft->source === 'file' ? $this->uploaded($draft) : $this->bring($draft);
                if ($reading === null) {
                    return false;
                }
                FeedStore::keep($draft, $reading->path);
                FeedStore::read($draft);
                $draft->forceFill(['format' => $reading->format, 'file_hash' => $reading->hash, 'etag' => $reading->etag, 'last_modified' => $reading->lastModified, 'data_at' => now()]);
            }
            $catalog = $this->catalog(FeedStore::open($draft), $draft, $site, $workspace);
            FeedGone::check($draft);
            $draft->forceFill(['look' => FeedLook::of($catalog), 'products' => $catalog->products(), 'problem' => null, 'task' => null, 'task_at' => null])->save();
        } catch (FeedProblem $e) {
            FeedGone::check($draft);
            FeedStore::forget($draft);
            $draft->forceFill(['look' => null, 'problem' => self::problem($e), 'next_page' => null, 'task' => null, 'task_at' => null])->save();
        }

        return true;
    }

    /** «Usar estos productos»: el borrador queda en uso. Si ya había uno, sigue siendo el mismo con otro enlace, y conserva su historial. */
    public function start(ProductFeed $draft, Site $site, Workspace $workspace): void
    {
        $catalog = $this->catalog(FeedStore::open($draft), $draft, $site, $workspace);
        if ($catalog->question() !== null) {
            $draft->forceFill(['look' => FeedLook::of($catalog), 'task' => null, 'task_at' => null])->save();

            return;
        }
        $feed = ProductFeed::activeFor($site) ?? $draft;
        $changes = $this->save->prepare($feed->id, $site, $catalog);
        $this->save->save($changes, $feed, $draft, $site, self::currency($site, $workspace), function () use ($draft, $feed, $site, $catalog, $changes): void {
            if (! $feed->is($draft)) {
                $feed->forceFill($draft->only(['user_id', 'source', 'url', 'filename', 'format', 'answers', 'etag', 'last_modified', 'file_hash', 'data_at']));
                $draft->delete();
            }
            $feed->forceFill(['status' => ProductFeed::ACTIVE, 'look' => null, 'question' => null, 'next_at' => $feed->source === 'url' ? FeedClock::next($site->id, now()->toImmutable()) : null] + $this->fresh($catalog));
            $this->remember($feed, 'started', $changes);
        });
        FeedStore::move($draft, $feed);
        FeedStore::drop($feed, FeedStore::WAITING);
    }

    /**
     * La actualización de siempre, o la de «Actualizar ahora» (`$manual`: si falla, ya lo está viendo quien la pidió y no cuenta para el aviso).
     *
     * @return bool false si todavía le faltan páginas: hay que volver a llamarlo
     */
    public function refresh(ProductFeed $feed, Site $site, Workspace $workspace, bool $manual = false): bool
    {
        try {
            $reading = $this->bring($feed);
            if ($reading === null) {
                return false;
            }
            if ($reading->unchanged || $reading->hash === $feed->file_hash) {
                $this->same($feed, $site, $workspace);

                return true;
            }
            FeedStore::keep($feed, $reading->path, FeedStore::WAITING);
            $this->waiting($feed, $site, $workspace, ['format' => $reading->format, 'file_hash' => $reading->hash, 'etag' => $reading->etag, 'last_modified' => $reading->lastModified, 'data_at' => now()]);
        } catch (FeedProblem $e) {
            $this->failed($feed, $site, $workspace, $e, $manual);
        }

        return true;
    }

    /**
     * Revisa el que llegó y, si está bien, lo pone en uso. Con `$sure` el dueño ya dijo que sí.
     *
     * @param  array<string, mixed>  $source  de dónde salió, si acaba de llegar: así la próxima vez se pregunta si cambió. Uno que esperaba respuesta ya
     *                                        no lo trae, y la siguiente vez se vuelve a leer completo
     */
    public function waiting(ProductFeed $feed, Site $site, Workspace $workspace, array $source = [], bool $sure = false): void
    {
        $catalog = $this->catalog(FeedStore::open($feed, FeedStore::WAITING), $feed, $site, $workspace);
        if (($question = $catalog->question()) !== null) {
            $this->ask($feed, $site, $workspace, ['kind' => $question['key']] + array_diff_key($question, ['key' => 1]));

            return;
        }
        $changes = $this->save->prepare($feed->id, $site, $catalog);
        if (! $sure && ($changes->fewer() || $changes->jumped())) {
            $this->ask($feed, $site, $workspace, $changes->fewer()
                ? ['kind' => 'fewer', 'before' => $changes->before, 'after' => $changes->after]
                : ['kind' => 'prices', 'before' => $changes->prices['compared'], 'after' => $changes->prices['jumped'], 'examples' => $changes->prices['examples']]);

            return;
        }
        $source += ['etag' => null, 'last_modified' => null, 'file_hash' => null, 'data_at' => $feed->question['at'] ?? now()];
        $this->save->save($changes, $feed, $feed, $site, self::currency($site, $workspace), function () use ($feed, $site, $catalog, $changes, $source): void {
            $feed->forceFill($source + ['question' => null, 'next_at' => FeedClock::next($site->id, now()->toImmutable())] + $this->fresh($catalog));
            $this->remember($feed, $changes->any() ? 'updated' : 'same', $changes);
        });
        FeedStore::promote($feed);
    }

    /** Empezó o terminó una oferta: los precios cambian a su hora con lo que ya se leyó, sin pedirle nada a la tienda. */
    public function offers(ProductFeed $feed, Site $site, Workspace $workspace): void
    {
        if (! FeedStore::has($feed)) {
            $feed->forceFill(['offer_at' => null, 'task' => null, 'task_at' => null])->save();

            return;
        }
        $catalog = $this->catalog(FeedStore::open($feed), $feed, $site, $workspace);
        $changes = $this->save->prepare($feed->id, $site, $catalog);
        $this->save->save($changes, $feed, $feed, $site, self::currency($site, $workspace), function () use ($feed, $catalog, $changes): void {
            $feed->forceFill(['offer_at' => $catalog->offerAt()?->utc(), 'task' => null, 'task_at' => null]);
            $changes->any() ? $this->remember($feed, 'offers', $changes) : $feed->save();
        });
    }

    /** No se pudo: el catálogo queda como estaba. */
    public function failed(ProductFeed $feed, Site $site, Workspace $workspace, FeedProblem $e, bool $manual = false): void
    {
        FeedGone::check($feed);
        $failures = $feed->failures + ($manual ? 0 : 1);
        $tell = $failures >= self::PATIENCE && $feed->alerted_at === null;
        FeedStore::drop($feed, FeedStore::PART);
        $feed->forceFill(['next_page' => null, 'failures' => $failures, 'problem' => self::problem($e), 'next_at' => FeedClock::next($site->id, now()->toImmutable()), 'alerted_at' => $tell ? now() : $feed->alerted_at, 'task' => null, 'task_at' => null]);
        $this->remember($feed, 'failed', reason: $e->reason);
        if ($tell) {
            FeedNotices::failing($feed, $site, $workspace);
        }
    }

    /** El borrador se quedó sin quien lo leyera. */
    public function lost(ProductFeed $feed, Site $site, Workspace $workspace): void
    {
        if ($feed->status === ProductFeed::ACTIVE) {
            $this->failed($feed, $site, $workspace, new FeedProblem('stalled'));
        } else {
            $feed->forceFill(['problem' => $feed->look === null ? self::problem(new FeedProblem('stalled')) : null, 'task' => null, 'task_at' => null])->save();
        }
    }

    private function same(ProductFeed $feed, Site $site, Workspace $workspace): void
    {
        FeedGone::check($feed);
        $feed->forceFill(['data_at' => now(), 'next_at' => FeedClock::next($site->id, now()->toImmutable()), 'failures' => 0, 'problem' => null, 'alerted_at' => null, 'question' => null]);
        FeedStore::drop($feed, FeedStore::WAITING);
        if ($feed->offer_at !== null && $feed->offer_at->isPast()) {
            $this->offers($feed, $site, $workspace);

            return;
        }
        $feed->forceFill(['task' => null, 'task_at' => null]);
        $this->remember($feed, 'same');
    }

    /** @param  array<string, mixed>  $question */
    private function ask(ProductFeed $feed, Site $site, Workspace $workspace, array $question): void
    {
        FeedGone::check($feed);
        $was = $feed->question;
        $known = $was !== null && ($was['kind'] ?? null) === $question['kind'];
        $feed->forceFill([
            'question' => $question + ['answer' => $known ? ($was['answer'] ?? null) : null, 'asked_at' => $known ? ($was['asked_at'] ?? null) : now()->toIso8601String(), 'at' => now()->toIso8601String()],
            'next_at' => FeedClock::next($site->id, now()->toImmutable()), 'failures' => 0, 'problem' => null, 'alerted_at' => null, 'task' => null, 'task_at' => null,
        ]);
        $this->remember($feed, 'held', reason: (string) $question['kind']);
        if (! $known) {
            FeedNotices::question($feed, $site, $workspace);
        }
    }

    private function uploaded(ProductFeed $draft): FeedReading
    {
        $path = FeedStore::uploaded($draft);
        try {
            return $this->read->file($path);
        } finally {
            @unlink($path);
        }
    }

    /** Lo baja de su enlace, siguiendo donde iba. Null si todavía le faltan páginas: lo leído queda guardado para la próxima. */
    private function bring(ProductFeed $feed): ?FeedReading
    {
        $page = $feed->next_page ?? 1;
        $part = $page > 1 && FeedStore::has($feed, FeedStore::PART) ? FeedStore::open($feed, FeedStore::PART) : null;
        try {
            $reading = $this->read->link((string) $feed->url, $feed->etag, $feed->last_modified, $part, $part === null ? 1 : $page);
        } finally {
            $part === null ?: @unlink($part);
        }
        if ($reading->nextPage !== null) {
            FeedStore::keep($feed, $reading->path, FeedStore::PART);
            $feed->forceFill(['next_page' => $reading->nextPage, 'task_at' => now()])->save();

            return null;
        }
        FeedStore::drop($feed, FeedStore::PART);
        $feed->next_page = null;

        return $reading;
    }

    /** @param  string  $path  un archivo temporal: se borra apenas se abre */
    private function catalog(string $path, ProductFeed $feed, Site $site, Workspace $workspace): FeedCatalog
    {
        try {
            return FeedCatalog::open($path, $site, FeedAnswers::from($feed->answers), CarbonImmutable::now($workspace->timezone));
        } finally {
            @unlink($path); // en Linux se sigue leyendo mientras esté abierto
        }
    }

    /** @return array<string, mixed> lo que dice el archivo cuando sus productos quedan en uso */
    private function fresh(FeedCatalog $catalog): array
    {
        return ['products' => $catalog->products(), 'offer_at' => $catalog->offerAt()?->utc(), 'failures' => 0, 'problem' => null, 'alerted_at' => null, 'task' => null, 'task_at' => null];
    }

    private function remember(ProductFeed $feed, string $kind, ?FeedChanges $changes = null, ?string $reason = null): void
    {
        $entry = array_filter(['at' => now()->toIso8601String(), 'kind' => $kind, 'products' => $feed->products, 'reason' => $reason], fn (mixed $v): bool => $v !== null) + ($changes === null ? [] : $changes->counts);
        $feed->forceFill(['history' => array_slice([$entry, ...($feed->history ?? [])], 0, self::HISTORY), 'changed_at' => $changes?->any() === true ? now() : $feed->changed_at])->save();
    }

    /** @return array{reason: string, params: array<string, int|string|null>, at: string} */
    private static function problem(FeedProblem $e): array
    {
        return ['reason' => $e->reason, 'params' => $e->params, 'at' => now()->toIso8601String()];
    }

    private static function currency(Site $site, Workspace $workspace): string
    {
        return $site->currency ?: $workspace->currency;
    }
}
