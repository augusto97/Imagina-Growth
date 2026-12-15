<?php

declare(strict_types=1);

namespace App\Domain\Onsite\Support;

use App\Domain\Onsite\Models\OnsiteWidget;
use App\Domain\Sites\Models\Site;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use stdClass;
use Throwable;

/**
 * Caché de `GET /p/{key}/widgets.json` (R11): cada página del sitio lo pide, y armarlo consulta widgets, quiz,
 * encuesta y textos legales. Se guarda 5 minutos por sitio, tipo de página y ruta, con una versión por espacio de
 * trabajo que cambia al guardar o borrar un widget, un quiz, una encuesta o un texto legal (observadores en
 * `Onsite\ModuleServiceProvider`): un cambio se ve en la siguiente petición. Un widget programado
 * (`starts_at`/`ends_at`) puede tardar hasta 5 minutos en aparecer o irse, lo mismo que la caché del CDN.
 * Si la caché no responde, se arma en el momento.
 */
final class WidgetsCache
{
    public const TTL = 300;

    public static function bump(string $workspaceId): void
    {
        if ($workspaceId === '') {
            return;
        }
        try {
            Cache::forever(self::versionKey($workspaceId), (string) Str::ulid());
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * @param  Closure(): array<string, mixed>  $build
     * @return array<string, mixed>
     */
    public static function remember(Site $site, ?string $pageType, ?string $path, Closure $build): array
    {
        // La versión del plugin del sitio va en la clave: al actualizarlo, el chat de la web (0.1.6) aparece en el momento.
        try {
            $pathKey = self::pathKey($site, $path);
        } catch (Throwable) {
            return $build();
        }
        $key = fn (): string => 'ws:'.$site->workspace_id.':widgets:'.self::version($site->workspace_id).':'.$site->id.':'
            .sha1(($pageType ?? '').'|'.$pathKey.'|'.((string) $site->getAttribute('plugin_version')));
        try {
            $hit = Cache::get($key());
        } catch (Throwable) {
            return $build();
        }
        // 0.59.0: se guarda como texto JSON. Guardado como arreglo de PHP, el objeto vacío de `targeting.utm` (stdClass)
        // volvía de Redis como `__PHP_Incomplete_Class` (`cache.serializable_classes` es false) y el navegador, al buscar
        // esa «utm», no mostraba ningún widget flotante (ni el chat ni el botón de WhatsApp) mientras duraba la caché.
        $cached = is_string($hit) ? json_decode($hit) : null;
        if ($cached instanceof stdClass) {
            /** @var array<string, mixed> $payload */
            $payload = (array) $cached;

            return $payload;
        }
        $value = $build();
        try {
            // La versión se vuelve a leer: armar la respuesta puede crear los textos legales por defecto (y renovarla).
            Cache::put($key(), json_encode($value, JSON_THROW_ON_ERROR), self::TTL);
        } catch (Throwable) {
            // Sin caché, la próxima petición la arma otra vez.
        }

        return $value;
    }

    /**
     * La parte de la ruta en la clave (0.42.0, auditoría de seguridad): la respuesta solo cambia con la ruta a través de
     * las reglas de página de los widgets del sitio (`targeting.pages.include|exclude`, PublicWidgetConfig::matchesPage).
     * La clave es qué reglas cumple la ruta, no la ruta: mil rutas inventadas que no tocan ninguna regla comparten una
     * sola entrada, en lugar de llenar la caché y consultar la base en cada una.
     */
    public static function pathKey(Site $site, ?string $path): string
    {
        if ($path === null || $path === '') {
            return 'none';
        }
        $patterns = self::patterns($site);
        if ($patterns === []) {
            return 'any';
        }

        return 'm:'.implode('', array_map(fn (string $p): string => PublicWidgetConfig::pathMatches($p, $path) ? '1' : '0', $patterns));
    }

    /**
     * Las reglas de página de los widgets activos del sitio (y de todos los sitios), ordenadas y sin repetir; en caché
     * con la misma versión que la respuesta.
     *
     * @return list<string>
     */
    public static function patterns(Site $site): array
    {
        $key = 'ws:'.$site->workspace_id.':widgets:'.self::version($site->workspace_id).':'.$site->id.':patterns';
        $hit = Cache::get($key);
        if (is_array($hit)) {
            return array_values(array_filter($hit, 'is_string'));
        }
        $patterns = [];
        OnsiteWidget::query()->withoutGlobalScopes()
            ->where('workspace_id', $site->workspace_id)
            ->where('status', 'active')
            ->where(fn ($q) => $q->whereNull('site_id')->orWhere('site_id', $site->id))
            ->limit(200)->pluck('targeting')
            ->each(function (mixed $targeting) use (&$patterns): void {
                $targeting = is_string($targeting) ? json_decode($targeting, true) : $targeting;
                $pages = is_array($targeting) && is_array($targeting['pages'] ?? null) ? $targeting['pages'] : [];
                foreach (['include', 'exclude'] as $side) {
                    foreach ((array) ($pages[$side] ?? []) as $pattern) {
                        if (is_string($pattern) && $pattern !== '') {
                            $patterns[$pattern] = true;
                        }
                    }
                }
            });
        $patterns = array_keys($patterns);
        sort($patterns);
        Cache::put($key, $patterns, self::TTL);

        return $patterns;
    }

    private static function version(string $workspaceId): string
    {
        $version = Cache::get(self::versionKey($workspaceId));

        return is_string($version) ? $version : '0';
    }

    private static function versionKey(string $workspaceId): string
    {
        return 'ws:'.$workspaceId.':widgets:version';
    }
}
