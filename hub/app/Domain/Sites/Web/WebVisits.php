<?php

declare(strict_types=1);

namespace App\Domain\Sites\Web;

use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Support\SiteCapabilities;
use App\Support\Net\BotSignals;
use Illuminate\Http\Request;

/**
 * Alguien abrió una página con la línea de código (0.95.0): lo dicen las dos cosas que pide el navegador, sus widgets (`PublicWidgetsController`) y la
 * visita (`BrowserIngestController`). Con los widgets basta: en una web que espera el permiso de las cookies, la visita sale después o nunca. Desde una
 * de sus direcciones, la línea funciona (`SeeWebLine`); desde otra, se pregunta si es suya (`WebAddresses`). No guarda nada de quien la abrió.
 */
final class WebVisits
{
    public function __construct(private readonly SeeWebLine $see, private readonly WebAddresses $addresses) {}

    public function from(Request $request, Site $site): void
    {
        $origin = (string) $request->header('Origin');
        $host = parse_url($origin, PHP_URL_HOST);
        if (! is_string($host) || $site->install !== SiteCapabilities::SCRIPT || ! $site->answers() || BotSignals::automated($request)) {
            return;
        }
        if (in_array(strtolower($host), array_map('strtolower', $site->domains ?? []), true)) {
            $this->see->handle($site);
        } else {
            $this->addresses->note($site, $origin);
        }
    }
}
