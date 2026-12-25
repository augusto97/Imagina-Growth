<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Feed\Source;

use App\Domain\Commerce\Feed\FeedProblem;
use App\Domain\Commerce\Feed\Reader\FeedItems;
use Illuminate\Support\Sleep;

/**
 * Lee un archivo de productos completo, desde su enlace o subido (0.95.0). O está todo o es un problema: nunca queda la mitad.
 *
 * Las colecciones de Shopify vienen por páginas; se siguen hasta que una no trae nada nuevo. Una tienda grande tiene cientos: se leen por tramos
 * (`$slice`), y entre uno y otro la cola atiende a los demás negocios. Lo leído vuelve en `$from` con la página que sigue.
 */
final class ReadFeed
{
    /** Segundos para una descarga, con lo que se espera a una tienda que pide ir más despacio. */
    private const BUDGET = 600;

    private const MAX_PAGES = 5000;

    /** @param  float  $slice  segundos leyendo páginas antes de dejar pasar a otro */
    public function __construct(private readonly FeedDownload $download, private readonly float $slice = 60) {}

    /**
     * @param  string|null  $from  lo que ya se leyó de sus páginas
     * @param  int  $page  la página que sigue
     *
     * @throws FeedProblem
     */
    public function link(string $url, ?string $etag = null, ?string $lastModified = null, ?string $from = null, int $page = 1): FeedReading
    {
        $began = microtime(true);
        $file = self::temporary();
        $items = new ItemsFile($from);
        try {
            if ($page === 1) {
                $got = $this->download->to($file, $url, $began + self::BUDGET, $etag, $lastModified);
                if ($got['same']) {
                    return FeedReading::unchanged();
                }
                $items->add($file);
                if ($items->format() !== FeedItems::SHOPIFY) {
                    return $items->reading($got['etag'], $got['modified']);
                }
                $page = 2;
            } else {
                $page = $this->page($items, $file, $url, $page);
            }
            while ($page !== null) {
                if (microtime(true) - $began >= $this->slice) {
                    return $items->reading(null, null, $page);
                }
                Sleep::for(150)->milliseconds(); // sin cargar la tienda
                $page = $this->page($items, $file, $url, $page);
            }

            // Que la primera página no haya cambiado no dice nada de las demás: siempre se vuelve a leer.
            return $items->reading(null, null);
        } finally {
            @unlink($file);
        }
    }

    /** @return int|null la que sigue, o null si esa ya no trajo nada nuevo */
    private function page(ItemsFile $items, string $file, string $url, int $page): ?int
    {
        $this->download->to($file, FeedUrl::page($url, $page), microtime(true) + self::BUDGET);

        return $items->add($file, more: true) === 0 || $page >= self::MAX_PAGES ? null : $page + 1;
    }

    /** @throws FeedProblem */
    public function file(string $path): FeedReading
    {
        $items = new ItemsFile;
        $items->add($path);

        return $items->reading(null, null);
    }

    public static function temporary(): string
    {
        return tempnam(sys_get_temp_dir(), 'productos') ?: throw new FeedProblem('unreadable');
    }
}
