<?php

declare(strict_types=1);

namespace App\Domain\Onsite\Preview;

/**
 * Los paquetes de widgets del navegador (`igr-widgets.js` e `igr-w-*.js`, compilados desde tracker/widgets) que pinta la
 * vista previa del editor (W1, 0.30.0): los mismos que lleva el plugin, servidos por el hub en `/onsite-preview/{archivo}`.
 * En el paquete de la versión vienen en `resources/widget-bundles` (infra/release/build.sh los copia de
 * connector/assets); en desarrollo y en las pruebas se leen de `connector/assets`. `igr.widget_bundles` cambia la carpeta.
 */
final class WidgetBundles
{
    /** Solo el runtime y los paquetes por familia: nada más de la carpeta se sirve. */
    public const FILE = 'igr-(?:widgets|w-[a-z]+)\.js';

    public const RUNTIME = 'igr-widgets.js';

    /**
     * El guion que prepara la vista previa antes del runtime (0.67.0, F24): es del hub, no del plugin, y antes iba en línea
     * en resources/views/onsite/preview.blade.php. Un archivo aparte deja que el srcdoc, que hereda la CSP del panel, lo corra.
     */
    public const BOOT = 'igr-preview.js';

    private static ?string $version = null;

    public static function dir(): ?string
    {
        $configured = config('igr.widget_bundles');
        $candidates = is_string($configured) && $configured !== ''
            ? [$configured]
            : [resource_path('widget-bundles'), base_path('../connector/assets')];
        foreach ($candidates as $dir) {
            if (is_file($dir.'/'.self::RUNTIME)) {
                return $dir;
            }
        }

        return null;
    }

    public static function available(): bool
    {
        return self::dir() !== null;
    }

    /** La ruta del archivo si es uno de los paquetes y existe; si no, null. */
    public static function path(string $file): ?string
    {
        $dir = self::dir();
        if ($dir === null || preg_match('/^'.self::FILE.'$/', $file) !== 1) {
            return null;
        }
        $path = $dir.'/'.$file;

        return is_file($path) ? $path : null;
    }

    /** Cambia con cada compilación del runtime: la caché del navegador nunca sirve un paquete de otra versión. */
    public static function version(): string
    {
        if (self::$version === null) {
            $runtime = self::path(self::RUNTIME);
            self::$version = $runtime !== null ? substr((string) md5_file($runtime), 0, 12) : '0';
        }

        return self::$version;
    }

    /** URL absoluta del runtime; el runtime arma la de cada paquete cambiando su nombre (`chunkUrl`). */
    public static function runtimeUrl(): string
    {
        return url('/onsite-preview/'.self::RUNTIME).'?v='.self::version();
    }

    public static function bootPath(): string
    {
        return resource_path('onsite-preview/'.self::BOOT);
    }

    /** URL absoluta del guion de la vista previa, con su versión: cambia cuando cambia el archivo. */
    public static function bootUrl(): string
    {
        return url('/onsite-preview/'.self::BOOT).'?v='.self::bootVersion();
    }

    public static function bootVersion(): string
    {
        $hash = is_file(self::bootPath()) ? md5_file(self::bootPath()) : false;

        return $hash !== false ? substr($hash, 0, 12) : '0';
    }

    /** Para las pruebas: otra carpeta o archivo cambia la versión. */
    public static function forget(): void
    {
        self::$version = null;
    }
}
