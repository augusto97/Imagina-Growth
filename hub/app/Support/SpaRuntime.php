<?php

declare(strict_types=1);

namespace App\Support;

use App\Domain\Platform\Branding\BrandResolver;
use App\Domain\Platform\Branding\ResolvedBrand;
use Illuminate\Support\Facades\Auth;

/**
 * Configuración de la SPA que depende del servidor y no del build (docs/despliegue.md §3):
 * el paquete de versión se compila una vez para todas las instalaciones, así que la clave y
 * el host públicos de Reverb llegan en el HTML como `window.igrRuntime` (la versión, solo con sesión). Solo valores
 * públicos: la clave de la app de Reverb no es un secreto (el secreto es REVERB_APP_SECRET).
 * También la marca (Plataforma → Marca y la marca blanca de la agencia): el título, el favicon y
 * los colores van en el HTML para que el panel no parpadee con los de fábrica.
 */
final class SpaRuntime
{
    /**
     * La versión exacta va solo con sesión (0.67.0, auditoría de seguridad A18): a un visitante sin cuenta no le sirve y a
     * quien busca fallas le dice cuáles probar.
     *
     * @return array{version: string|null, reverb: array{key: string, host: string, port: int, scheme: string}|null, registration: bool, brand: array<string, mixed>}
     */
    public static function config(?ResolvedBrand $brand = null): array
    {
        $key = (string) config('broadcasting.connections.reverb.key', '');
        $reverb = null;
        if (config('broadcasting.default') === 'reverb' && $key !== '') {
            $scheme = (string) config('broadcasting.connections.reverb.public.scheme', 'https');
            $reverb = [
                'key' => $key,
                'host' => (string) config('broadcasting.connections.reverb.public.host', ''),
                'port' => (int) config('broadcasting.connections.reverb.public.port', $scheme === 'https' ? 443 : 80),
                'scheme' => $scheme === 'http' ? 'http' : 'https',
            ];
        }

        return [
            'version' => Auth::guard('web')->check() ? AppVersion::current() : null,
            'reverb' => $reverb,
            'registration' => Registration::isOpen(),
            'brand' => ($brand ?? self::brand())->runtime(),
        ];
    }

    /** La marca de esta página: la de la plataforma o, encima, la de la agencia (su dominio o su espacio de trabajo). */
    public static function brand(): ResolvedBrand
    {
        return app(BrandResolver::class)->forRequest(request());
    }

    /**
     * Las fuentes del texto que se piden junto con el CSS (el subconjunto latino de cada fuente variable del build): sin
     * esto el navegador las descubre cuando React pinta el primer texto y el texto cambia de forma al llegar
     * (docs/rendimiento.md §4). Sin build (pruebas) o con `npm run dev` no hay nada que precargar.
     *
     * @return list<string> URL de cada archivo
     */
    public static function fontPreloads(?string $manifest = null): array
    {
        $manifest ??= public_path('build/manifest.json');
        if (is_file(public_path('hot')) || ! is_file($manifest)) {
            return [];
        }
        $entries = json_decode((string) file_get_contents($manifest), true);
        $urls = [];
        foreach (is_array($entries) ? $entries : [] as $source => $entry) {
            if (is_string($source) && preg_match('#/files/[a-z0-9-]+-latin-(?:wght|opsz)-normal\.woff2$#', $source) === 1 && is_string($entry['file'] ?? null)) {
                $urls[] = asset('build/'.$entry['file']);
            }
        }

        return $urls;
    }
}
