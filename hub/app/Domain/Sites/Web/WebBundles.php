<?php

declare(strict_types=1);

namespace App\Domain\Sites\Web;

/**
 * Los archivos del navegador para una web sin nuestro plugin (0.95.0, compilados desde tracker/ en `resources/web-bundles`): `igr-web.js`, el aviso de
 * cookies, los píxeles y los widgets que ahí funcionan. En WordPress los trae el plugin; aquí los sirve el hub en `/p/js/{versión}/{archivo}`, bajo
 * `/p` para que también salgan del dominio de la agencia. Siempre son los de esta versión del hub: no hay un plugin que se quede atrás.
 */
final class WebBundles
{
    /** Los que se pueden pedir. La plantilla de la línea (`LINE`) no: sin la configuración de una web no sirve. */
    public const FILE = 'igr-(?:web|pixels|banner|widgets|w-[a-z]+)\.js';

    public const LINE = 'igr-line.js';

    public const SCRIPT = 'igr-web.js';

    /** El runtime de widgets: arma la dirección de cada familia cambiando este nombre (`chunkUrl`). */
    public const RUNTIME = 'igr-widgets.js';

    public const PIXELS = 'igr-pixels.js';

    private static ?string $version = null;

    /** La ruta del archivo si es uno de los que se pueden pedir y existe; si no, null. */
    public static function path(string $file): ?string
    {
        $path = self::dir().'/'.$file;

        return preg_match('/^'.self::FILE.'$/', $file) === 1 && is_file($path) ? $path : null;
    }

    /** Cambia si cambia cualquiera de los archivos: el navegador y el CDN los guardan un año. */
    public static function version(): string
    {
        return self::$version ??= substr(md5(implode('', array_map(fn (string $f): string => (string) md5_file($f), glob(self::dir().'/*.js') ?: []))), 0, 12);
    }

    public static function url(string $origin, string $file): string
    {
        return $origin.'/p/js/'.self::version().'/'.$file;
    }

    /** Lo que hace la línea, sin la configuración de ninguna web. */
    public static function line(): string
    {
        return trim((string) @file_get_contents(self::dir().'/'.self::LINE));
    }

    private static function dir(): string
    {
        return resource_path('web-bundles');
    }
}
