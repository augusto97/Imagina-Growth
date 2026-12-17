<?php

declare(strict_types=1);

namespace App\Domain\Onsite\Http\Public;

use App\Domain\Onsite\Preview\WidgetBundles;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * GET /onsite-preview/{archivo}: los paquetes de widgets del plugin para la vista previa del editor (W1, 0.30.0). Son los
 * mismos archivos públicos que el plugin pone en cada tienda; los carga un `iframe` con origen opaco, por eso van con
 * `Cross-Origin-Resource-Policy: cross-origin`. Con `?v=` (la versión del runtime) se guardan un año.
 */
final class WidgetBundleController
{
    public function __invoke(Request $request, string $file): BinaryFileResponse
    {
        $path = WidgetBundles::path($file);
        abort_if($path === null, 404);

        return response()->file($path, [
            'Content-Type' => 'text/javascript; charset=utf-8',
            'Cache-Control' => $request->query('v') === WidgetBundles::version() ? 'public, max-age=31536000, immutable' : 'public, max-age=300',
            'Cross-Origin-Resource-Policy' => 'cross-origin',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** GET /onsite-preview/igr-preview.js: el guion del hub que prepara la vista previa antes del runtime (0.67.0, F24). */
    public function boot(Request $request): BinaryFileResponse
    {
        abort_unless(is_file(WidgetBundles::bootPath()), 404);

        return response()->file(WidgetBundles::bootPath(), [
            'Content-Type' => 'text/javascript; charset=utf-8',
            'Cache-Control' => $request->query('v') === WidgetBundles::bootVersion() ? 'public, max-age=31536000, immutable' : 'public, max-age=300',
            'Cross-Origin-Resource-Policy' => 'cross-origin',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
