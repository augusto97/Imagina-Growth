<?php

declare(strict_types=1);

namespace App\Domain\Capture\Support;

use App\Domain\Capture\Models\LandingPage;
use App\Support\Images\ImageReencoder;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * El logo y la imagen principal de una página de captura, para el negocio que no tiene dónde alojarlos. Pasan por
 * `ImageReencoder` (validadas por contenido, reducidas y vueltas a codificar sin metadatos). Se guardan con un nombre al azar en el disco
 * `igr-capture.disk` (`capture/{espacio}/{página}/{nombre}`) y se sirven por `/p/{slug}/i/{nombre}` mientras la
 * página no esté archivada.
 */
final class LandingImages
{
    public const KINDS = ['logo', 'image'];

    public static function supported(): bool
    {
        return ImageReencoder::supported();
    }

    public function disk(): Filesystem
    {
        return Storage::disk((string) config('igr-capture.disk', 'local'));
    }

    public static function dir(LandingPage $page): string
    {
        return 'capture/'.$page->workspace_id.'/'.$page->id;
    }

    /**
     * @return string el nombre guardado (va en `content.logo_key` o `content.image_key`)
     *
     * @throws InvalidArgumentException con el mensaje para la persona
     */
    public function store(LandingPage $page, UploadedFile $file, string $kind): string
    {
        $cfg = (array) config('igr-capture.images');
        $image = ImageReencoder::reencode($file, (int) $cfg['max_kb'], (int) $cfg['max_pixels'], (int) ($kind === 'logo' ? $cfg['logo_max_side'] : $cfg['hero_max_side']), (int) $cfg['jpeg_quality']);
        $name = $kind.'-'.Str::lower(Str::random(24)).'.'.$image['ext'];
        if (! $this->disk()->put(self::dir($page).'/'.$name, $image['bytes'])) {
            throw new RuntimeException('No se pudo guardar la imagen de la página de captura.');
        }

        return $name;
    }

    public function delete(LandingPage $page, ?string $name): void
    {
        if ($name !== null && self::validName($name)) {
            $this->disk()->delete(self::dir($page).'/'.$name);
        }
    }

    public static function validName(string $name): bool
    {
        return preg_match('/^(logo|image)-[a-z0-9]{24}\.(jpg|png)$/', $name) === 1;
    }
}
