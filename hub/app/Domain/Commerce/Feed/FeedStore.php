<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Feed;

use App\Domain\Commerce\Models\ProductFeed;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Lo leído de un archivo de productos, comprimido y en privado (0.95.0): sus productos, un renglón cada uno. Se guarda para no volver a pedírselo a la
 * tienda cuando el dueño contesta algo, cuando termina una oferta o cuando dice que sí a un cambio que esperaba (`WAITING`).
 */
final class FeedStore
{
    /** El que está en uso o el de la muestra. */
    public const CURRENT = 'productos';

    /** El que llegó y espera una respuesta: vienen muchos menos, los precios cambiaron de golpe. */
    public const WAITING = 'por-revisar';

    /** Las páginas que ya se leyeron de uno que se lee por partes. */
    public const PART = 'a-medias';

    private const UPLOAD = 'subido';

    public static function keep(ProductFeed $feed, string $path, string $as = self::CURRENT): void
    {
        $packed = tempnam(sys_get_temp_dir(), 'productos') ?: throw new RuntimeException('Sin espacio para guardar los productos.');
        try {
            self::copy(fopen($path, 'rb'), gzopen($packed, 'wb6'));
            $in = fopen($packed, 'rb');
            if ($in === false || ! self::disk()->writeStream(self::path($feed, $as), $in)) {
                throw new RuntimeException('No se pudieron guardar los productos.');
            }
        } finally {
            @unlink($packed);
        }
    }

    public static function has(ProductFeed $feed, string $as = self::CURRENT): bool
    {
        return self::disk()->exists(self::path($feed, $as));
    }

    /** Lo deja en un archivo temporal que borra quien lo pidió. */
    public static function open(ProductFeed $feed, string $as = self::CURRENT): string
    {
        $in = self::disk()->readStream(self::path($feed, $as));
        $packed = tempnam(sys_get_temp_dir(), 'productos');
        $plain = tempnam(sys_get_temp_dir(), 'productos');
        if ($in === null || $packed === false || $plain === false) {
            throw new FeedProblem('unreadable');
        }
        try {
            self::copy($in, fopen($packed, 'wb'));
            self::copy(gzopen($packed, 'rb'), fopen($plain, 'wb'));
        } finally {
            @unlink($packed);
        }

        return $plain;
    }

    /** Lo que esperaba respuesta pasa a ser lo que está en uso. */
    public static function promote(ProductFeed $feed): void
    {
        self::disk()->move(self::path($feed, self::WAITING), self::path($feed, self::CURRENT));
    }

    /** Lo de un borrador pasa al que está en uso. */
    public static function move(ProductFeed $from, ProductFeed $to): void
    {
        if ($from->is($to)) {
            return;
        }
        self::forget($to);
        self::disk()->move(self::path($from, self::CURRENT), self::path($to, self::CURRENT));
        self::forget($from);
    }

    public static function drop(ProductFeed $feed, string $as): void
    {
        self::disk()->delete(self::path($feed, $as));
    }

    public static function forget(ProductFeed $feed): void
    {
        self::disk()->delete([self::path($feed, self::CURRENT), self::path($feed, self::WAITING), self::path($feed, self::PART), self::upload($feed)]);
    }

    /** El archivo tal como lo subió la persona, mientras la cola lo lee. */
    public static function receive(ProductFeed $feed, UploadedFile $file): void
    {
        $in = fopen($file->getPathname(), 'rb');
        if ($in === false || ! self::disk()->writeStream(self::upload($feed), $in)) {
            throw new RuntimeException('No se pudo guardar el archivo subido.');
        }
    }

    /** El subido, en un archivo temporal que borra quien lo pidió. */
    public static function uploaded(ProductFeed $feed): string
    {
        $in = self::disk()->readStream(self::upload($feed));
        $path = tempnam(sys_get_temp_dir(), 'productos');
        if ($in === null || $path === false) {
            throw new FeedProblem('unreadable');
        }
        self::copy($in, fopen($path, 'wb'));

        return $path;
    }

    public static function read(ProductFeed $feed): void
    {
        self::disk()->delete(self::upload($feed));
    }

    /**
     * @param  resource|false  $in
     * @param  resource|false  $out
     */
    private static function copy($in, $out): void
    {
        if ($in === false || $out === false) {
            throw new RuntimeException('No se pudo copiar el archivo de productos.');
        }
        stream_copy_to_stream($in, $out);
        fclose($in);
        fclose($out);
    }

    private static function path(ProductFeed $feed, string $as): string
    {
        return "feeds/{$feed->workspace_id}/{$feed->id}/{$as}.jsonl.gz";
    }

    private static function upload(ProductFeed $feed): string
    {
        return "feeds/{$feed->workspace_id}/{$feed->id}/".self::UPLOAD;
    }

    private static function disk(): Filesystem
    {
        return Storage::disk('local');
    }
}
