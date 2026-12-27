<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Feed\Source;

use App\Domain\Commerce\Feed\Catalog\FeedCatalog;
use App\Domain\Commerce\Feed\FeedProblem;
use App\Domain\Commerce\Feed\Reader\FeedItems;
use App\Domain\Commerce\Feed\Reader\PlainFile;
use HashContext;

/** Va guardando los productos de un archivo, o de varias páginas de uno, un renglón cada uno (0.95.0). Los topes son del total. */
final class ItemsFile
{
    private readonly string $path;

    /** @var resource */
    private $out;

    private readonly HashContext $hash;

    private ?string $format = null;

    private int $items = 0;

    private int $bytes = 0;

    /** @var array<string, true> los productos de las páginas anteriores: uno se puede mover de página mientras se lee */
    private array $seen = [];

    private bool $given = false;

    /** @param  string|null  $from  lo que ya se había leído de sus páginas: se sigue desde ahí */
    public function __construct(?string $from = null)
    {
        $this->path = ReadFeed::temporary();
        $this->out = fopen($this->path, 'wb') ?: throw new FeedProblem('unreadable');
        $this->hash = hash_init('sha256');
        if ($from !== null) {
            $this->resume($from);
        }
    }

    private function resume(string $from): void
    {
        $in = fopen($from, 'rb') ?: throw new FeedProblem('unreadable');
        $this->format = FeedItems::SHOPIFY; // el único que viene por páginas
        while (($line = fgets($in)) !== false) {
            $item = json_decode($line, true);
            $this->seen[(string) ($item['group'] ?? $item['id'] ?? '')] = true;
            $this->items++;
            $this->bytes += strlen($line);
            hash_update($this->hash, $line);
            fwrite($this->out, $line);
        }
        fclose($in);
    }

    /**
     * @param  bool  $more  es otra página del mismo: que venga vacía es que ya terminó
     * @return int cuántos productos nuevos trajo
     */
    public function add(string $file, bool $more = false): int
    {
        $plain = ReadFeed::temporary();
        $new = 0;
        $fresh = [];
        try {
            PlainFile::write($file, $plain, PlainFile::MAX_BYTES - $this->bytes);
            $this->bytes += (int) filesize($plain);
            $feed = FeedItems::open($plain);
            $this->format ??= $feed->format;
            foreach ($feed->each() as $item) {
                $key = $item['group'] ?? $item['id'] ?? '';
                if ($more && isset($this->seen[$key])) {
                    continue;
                }
                if (++$this->items > FeedItems::MAX_ITEMS) {
                    throw new FeedProblem('too_many', ['max' => FeedItems::MAX_ITEMS]);
                }
                $fresh[$key] = true;
                $line = FeedCatalog::line($item);
                hash_update($this->hash, $line);
                fwrite($this->out, $line);
                $new++;
            }
        } catch (FeedProblem $e) {
            if (! $more || $e->reason !== 'empty') {
                throw $e;
            }
        } finally {
            @unlink($plain);
        }
        if ($this->format === FeedItems::SHOPIFY) {
            $this->seen += $fresh;
        }

        return $new;
    }

    public function format(): string
    {
        return (string) $this->format;
    }

    public function reading(?string $etag, ?string $lastModified, ?int $nextPage = null): FeedReading
    {
        fclose($this->out);
        $this->given = true;

        return FeedReading::of($this->path, (string) $this->format, $this->items, hash_final($this->hash), $etag, $lastModified, $nextPage);
    }

    public function __destruct()
    {
        if (! $this->given) {
            fclose($this->out);
            @unlink($this->path);
        }
    }
}
