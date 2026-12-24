<?php

declare(strict_types=1);

namespace App\Domain\Sites\Http\Public;

use App\Domain\Onsite\Support\PublicSite;
use App\Domain\Sites\Support\SiteCapabilities;
use App\Domain\Sites\Web\WebBundles;
use App\Domain\Sites\Web\WebLineFile;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * La línea de código y lo que carga (0.95.0, docs/api-connector.md §8.5). Los pide la web de un cliente en cada visita: sin sesión ni cookies, iguales
 * para todos y hechos para guardarse en el navegador y en el CDN.
 */
final class WebLineController
{
    private const HEADERS = [
        'Content-Type' => 'text/javascript; charset=utf-8',
        'Cross-Origin-Resource-Policy' => 'cross-origin',
        'X-Content-Type-Options' => 'nosniff',
    ];

    /** Cinco minutos; durante media hora más se usa la copia mientras llega la nueva, y una semana si no respondemos. */
    private const LINE_CACHE = 'public, max-age=300, stale-while-revalidate=1800, stale-if-error=604800';

    /**
     * GET /p/{publicKey}/web.js. Una clave que no existe, una web desconectada o quitada y una que tiene el plugin reciben un archivo vacío, no un
     * error: el código se queda pegado en webs que ya no usan la app y su consola tiene que seguir limpia.
     */
    public function line(Request $request, string $publicKey, PublicSite $public, WebLineFile $file): Response
    {
        if (PublicSite::tooMany('web-line', $request, null, WebLineFile::PER_MINUTE, 0)) {
            return response('', 200, self::HEADERS + ['Cache-Control' => 'private, no-store']);
        }
        [$site, $workspace] = $public->resolve($publicKey) ?? [null, null];
        $js = $site !== null && $workspace !== null && $site->install === SiteCapabilities::SCRIPT ? $file->for($site, $workspace) : '';
        $response = response($js, 200, self::HEADERS + ['Cache-Control' => self::LINE_CACHE])->setEtag(md5($js));
        $response->isNotModified($request);

        return $response;
    }

    /** GET /p/js/{version}/{file}: un año en su versión; con la de antes, el archivo de hoy por cinco minutos. */
    public function bundle(string $version, string $file): BinaryFileResponse
    {
        $path = WebBundles::path($file);
        abort_if($path === null, 404);

        return response()->file($path, self::HEADERS + ['Cache-Control' => $version === WebBundles::version() ? 'public, max-age=31536000, immutable' : 'public, max-age=300']);
    }
}
