<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Support;

use App\Domain\Workspaces\Models\Workspace;
use App\Support\Images\ImageReencoder;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * El logo y la portada de la página de reservas (0.59.0). Pasan por `ImageReencoder` (validadas por contenido,
 * reducidas y vueltas a codificar sin metadatos), con los mismos límites de las páginas de captura
 * (`igr-capture.images`). Se guardan con un nombre al azar en `bookings/{espacio}/{nombre}` y se sirven por
 * `/p/{clave}/reservar/i/{nombre}` solo si siguen en los ajustes de la agenda.
 */
final class BookingImages
{
    public const KINDS = ['logo', 'cover'];

    public static function supported(): bool
    {
        return ImageReencoder::supported();
    }

    public function disk(): Filesystem
    {
        return Storage::disk((string) config('igr-capture.disk', 'local'));
    }

    public static function dir(Workspace $workspace): string
    {
        return 'bookings/'.$workspace->id;
    }

    /**
     * @return string el nombre guardado (va en `settings.bookings.logo` o `.cover`)
     *
     * @throws InvalidArgumentException con el mensaje para la persona
     */
    public function store(Workspace $workspace, UploadedFile $file, string $kind): string
    {
        $cfg = (array) config('igr-capture.images');
        $image = ImageReencoder::reencode($file, (int) $cfg['max_kb'], (int) $cfg['max_pixels'], (int) ($kind === 'logo' ? $cfg['logo_max_side'] : $cfg['hero_max_side']), (int) $cfg['jpeg_quality']);
        $name = $kind.'-'.Str::lower(Str::random(24)).'.'.$image['ext'];
        if (! $this->disk()->put(self::dir($workspace).'/'.$name, $image['bytes'])) {
            throw new RuntimeException('No se pudo guardar la imagen de la página de reservas.');
        }

        return $name;
    }

    public function delete(Workspace $workspace, ?string $name): void
    {
        if ($name !== null && self::validName($name)) {
            $this->disk()->delete(self::dir($workspace).'/'.$name);
        }
    }

    public static function validName(string $name): bool
    {
        return preg_match('/^(logo|cover)-[a-z0-9]{24}\.(jpg|png)$/', $name) === 1;
    }

    /** La dirección pública de una imagen guardada en los ajustes, o null. */
    public static function url(Workspace $workspace, mixed $name, ?string $origin = null): ?string
    {
        if (! is_string($name) || ! self::validName($name)) {
            return null;
        }

        return ($origin ?? rtrim((string) config('app.url'), '/')).'/p/'.BookingSettings::publicKey($workspace).'/reservar/i/'.$name;
    }
}
