<?php

declare(strict_types=1);

namespace App\Domain\Onsite\Support;

use App\Domain\Onsite\Models\OnsiteWidget;
use App\Support\Images\ImageReencoder;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * La imagen de un popup o formulario subida desde el editor (0.34.0, revisión de módulos W11), para el negocio que no
 * tiene un enlace a mano. Pasa por `ImageReencoder` (sin metadatos, hasta `igr-capture.images.hero_max_side`), se guarda
 * con un nombre al azar en el disco `igr-capture.disk` (`onsite/{espacio}/{widget}/{nombre}`) y se sirve por
 * `/p/wi/{wg_…}/{nombre}` mientras el widget exista (también archivado: su copia usa la misma URL). La URL va en `design.image_url` como cualquier
 * otra, así el plugin no cambia. Al subir una, se borran las que ya no usa ninguna variante y tienen más de
 * `UNUSED_HOURS` (las recién subidas de un borrador sin guardar se respetan). El quiz también sube la foto de cada opción
 * (0.34.0, W12; `WidgetSchema::UPLOAD_KINDS`).
 */
final class WidgetImages
{
    /** El nombre de un archivo: 32 letras y números al azar. */
    public const NAME = '[a-z0-9]{32}\.(?:jpg|png)';

    public const UNUSED_HOURS = 24;

    public function disk(): Filesystem
    {
        return Storage::disk((string) config('igr-capture.disk', 'local'));
    }

    public static function dir(OnsiteWidget $widget): string
    {
        return 'onsite/'.$widget->workspace_id.'/'.$widget->id;
    }

    public static function url(OnsiteWidget $widget, string $name): string
    {
        return url('/p/wi/'.$widget->publicId().'/'.$name);
    }

    /** ¿Es una imagen subida al hub? (la valida `WidgetValidator` aunque el hub no tenga https, como en las pruebas). */
    public static function isOwnUrl(string $url): bool
    {
        return preg_match('#^'.preg_quote(rtrim(url('/'), '/'), '#').'/p/wi/wg_[0-9A-Za-z]{26}/'.self::NAME.'$#', $url) === 1;
    }

    /**
     * Las imágenes que usa el widget: la del diseño de cada variante y, en el quiz, la de cada opción (0.34.0, W12).
     *
     * @return list<string>
     */
    public static function usedUrls(OnsiteWidget $widget): array
    {
        $urls = [];
        foreach ((array) ($widget->variants ?? []) as $variant) {
            $urls[] = is_array($variant) ? ($variant['design']['image_url'] ?? null) : null;
        }
        if ($widget->kind === 'quiz') {
            foreach ((array) ($widget->quiz->questions ?? []) as $question) {
                foreach ((array) (is_array($question) ? ($question['options'] ?? []) : []) as $option) {
                    $urls[] = is_array($option) ? ($option['image'] ?? null) : null;
                }
            }
        }

        return array_values(array_filter($urls, 'is_string'));
    }

    public static function validName(string $name): bool
    {
        return preg_match('#^'.self::NAME.'$#', $name) === 1;
    }

    /**
     * @return string la URL pública de la imagen
     *
     * @throws InvalidArgumentException con el mensaje para la persona
     */
    public function store(OnsiteWidget $widget, UploadedFile $file): string
    {
        $cfg = (array) config('igr-capture.images');
        $image = ImageReencoder::reencode($file, (int) $cfg['max_kb'], (int) $cfg['max_pixels'], (int) $cfg['hero_max_side'], (int) $cfg['jpeg_quality']);
        $name = Str::lower(Str::random(32)).'.'.$image['ext'];
        if (! $this->disk()->put(self::dir($widget).'/'.$name, $image['bytes'])) {
            throw new RuntimeException('No se pudo guardar la imagen del widget.');
        }
        $this->prune($widget, $name);

        return self::url($widget, $name);
    }

    /** Borra las imágenes del widget que ni sus variantes ni las opciones de su quiz usan y tienen más de `UNUSED_HOURS`. */
    public function prune(OnsiteWidget $widget, ?string $keep = null): int
    {
        $used = [];
        foreach (self::usedUrls($widget) as $url) {
            $used[basename($url)] = true;
        }
        $limit = now()->subHours(self::UNUSED_HOURS)->getTimestamp();
        $removed = 0;
        foreach ($this->disk()->files(self::dir($widget)) as $path) {
            $name = basename($path);
            if ($name === $keep || isset($used[$name]) || ! self::validName($name) || $this->disk()->lastModified($path) > $limit) {
                continue;
            }
            $this->disk()->delete($path);
            $removed++;
        }

        return $removed;
    }
}
