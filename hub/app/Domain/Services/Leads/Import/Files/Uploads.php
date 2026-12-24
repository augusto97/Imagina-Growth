<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Import\Files;

use App\Domain\Services\Leads\Models\LeadImport;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;

/** Los archivos grandes tal como se subieron, cifrados por pedazos mientras la cola los lee (0.92.0). Leídos, se borran. */
final class Uploads
{
    private const PIECE = 1024 * 1024;

    /** @param  'deals'|'people'  $kind */
    public static function keep(LeadImport $import, string $kind, UploadedFile $file): void
    {
        $in = fopen($file->getPathname(), 'rb');
        $out = tmpfile();
        if ($in === false || $out === false) {
            throw new \RuntimeException('No se pudo guardar el archivo subido.');
        }
        while (($piece = fread($in, self::PIECE)) !== false && $piece !== '') {
            fwrite($out, Crypt::encryptString($piece)."\n");
        }
        rewind($out);
        self::disk()->writeStream(self::path($import, $kind), $out);
        fclose($in);
        fclose($out);
    }

    public static function has(LeadImport $import, string $kind): bool
    {
        return self::disk()->exists(self::path($import, $kind));
    }

    /** Lo deja en un archivo temporal que borra quien lo pidió. */
    public static function open(LeadImport $import, string $kind): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'embudo');
        $in = self::disk()->readStream(self::path($import, $kind));
        $out = fopen($path, 'wb');
        if ($in === null || $out === false) {
            throw new \RuntimeException('No se encontró el archivo subido.');
        }
        while (($line = fgets($in)) !== false) {
            fwrite($out, Crypt::decryptString(rtrim($line, "\n")));
        }
        fclose($in);
        fclose($out);

        return $path;
    }

    public static function forget(LeadImport $import): void
    {
        self::disk()->delete([self::path($import, 'deals'), self::path($import, 'people')]);
    }

    private static function path(LeadImport $import, string $kind): string
    {
        return $import->folder()."/subido-{$kind}.enc";
    }

    private static function disk(): Filesystem
    {
        return Storage::disk('local');
    }
}
