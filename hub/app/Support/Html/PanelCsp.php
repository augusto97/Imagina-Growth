<?php

declare(strict_types=1);

namespace App\Support\Html;

use App\Domain\Sheets\Support\SheetsPicker;
use App\Http\Middleware\FrameGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Laravel\Horizon\Horizon;

/**
 * La Content-Security-Policy del panel (0.67.0, seguridad F24 y E1): lo de FrameGuard más un `script-src` sin
 * `'unsafe-inline'` ni `'unsafe-eval'`. Corren los archivos del propio hub (el build de Vite y sus trozos, el service
 * worker, el guion y los paquetes de la vista previa de widgets), los guiones del HTML con el nonce de la petición
 * (app.blade.php), el SDK de Meta del registro de WhatsApp (embeddedSignup.ts) y, si la plataforma puso su clave, el guion de
 * Google para elegir una hoja (0.90.0, SheetsPicker). Un `<script>` o un `onerror` que llegue
 * en una plantilla, un nombre o un mensaje no corre. Los iframes `srcdoc` (vista previa de widgets) y el lienzo de
 * GrapesJS heredan esta política: lo que corre en ellos también tiene que ser un archivo del hub.
 *
 * Horizon trae Vue con las plantillas en el HTML y las compila con `Function`: solo en su ruta, que ve el equipo de la
 * plataforma, se agrega `'unsafe-eval'`. Con `vite` corriendo en desarrollo (public/hot) se agrega su origen.
 */
final class PanelCsp
{
    /** Siempre se pueden cargar guiones de aquí, además del hub. */
    public const SCRIPT_HOSTS = ['https://connect.facebook.net'];

    public static function header(Request $request, string $nonce): string
    {
        $sources = ["'self'", $request->getSchemeAndHttpHost(), "'nonce-{$nonce}'", ...self::SCRIPT_HOSTS, ...(SheetsPicker::offered($request) ? [SheetsPicker::SCRIPT_HOST] : []), ...self::configuredHosts(), ...self::viteDevServer()];
        if (self::isHorizon($request)) {
            $sources[] = "'unsafe-eval'";
        }

        return FrameGuard::CSP.'; script-src '.implode(' ', array_values(array_unique($sources)));
    }

    /**
     * Los orígenes de `igr.csp.script_hosts` que son un origen https limpio (con `*.` al principio si se quiere): nada de
     * comillas, `;` ni rutas que cambien la política.
     *
     * @return list<string>
     */
    public static function configuredHosts(): array
    {
        $hosts = [];
        foreach ((array) config('igr.csp.script_hosts', []) as $host) {
            $host = strtolower(rtrim(trim((string) $host), '/'));
            if (preg_match('#^https://(?:\*\.)?[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)+(?::\d{1,5})?$#', $host) === 1) {
                $hosts[] = $host;
            }
        }

        return $hosts;
    }

    public static function isHorizon(Request $request): bool
    {
        if (! class_exists(Horizon::class)) {
            return false;
        }
        $path = trim((string) config('horizon.path', 'horizon'), '/');

        return $path !== '' && $request->is($path, $path.'/*');
    }

    /** @return list<string> */
    private static function viteDevServer(): array
    {
        if (! Vite::isRunningHot()) {
            return [];
        }
        $url = trim((string) @file_get_contents(Vite::hotFile()));

        return preg_match('#^https?://(?:\[[0-9a-f:.]+\]|[a-z0-9.-]+)(?::\d{1,5})?#i', $url, $m) === 1 ? [$m[0]] : [];
    }
}
