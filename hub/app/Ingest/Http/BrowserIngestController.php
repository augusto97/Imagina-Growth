<?php

declare(strict_types=1);

namespace App\Ingest\Http;

use App\Domain\Sites\Web\WebVisits;
use App\Ingest\IngestStream;
use App\Support\Net\BotSignals;
use App\Support\Net\ClientIp;
use App\Support\Net\PublicLimit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * POST /v1/b — eventos del tracker (api-connector.md §4.2). Clave pública del
 * sitio + Origin contra sites.domains. Cuerpo text/plain con JSON.
 *
 * 0.67.0 (auditoría B4, B5 y B19): el tope por red (`ClientIp`, IPv6 por /64) se cuenta antes de buscar el sitio, así
 * que una clave inventada o un Origin falso también gastan intentos; después, el tope por sitio. Los eventos van al
 * stream del navegador (`IngestStream::push(browser: true)`), que nunca recorta los firmados del servidor; si ese
 * stream ya tiene demasiado pendiente, la respuesta es 429 con `Retry-After` y no se agrega nada (no se borra nada).
 */
final class BrowserIngestController
{
    public function __construct(
        private readonly SiteResolver $sites,
        private readonly EnvelopeChecker $checker,
        private readonly IngestStream $stream,
        private readonly WebVisits $visits,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $origin = $request->header('Origin');
        $network = ClientIp::key($request);
        $wait = PublicLimit::attempt([['igr-b-net:'.$network, (int) config('igr-public.ingest.per_network_per_minute', 600), 60]]);
        if ($wait !== null) {
            return PublicLimit::response($wait, [], $this->cors($origin));
        }
        $raw = $request->getContent();
        if (strlen($raw) > (int) config('igr.ingest.browser_batch_max_bytes')) {
            return response()->json(['error' => 'too_large'], 413);
        }
        $payload = json_decode($raw);
        if (! is_object($payload) || ! isset($payload->k, $payload->events) || ! is_string($payload->k) || ! is_array($payload->events)) {
            return response()->json(['error' => 'bad_request'], 400);
        }
        $resolved = $this->sites->byPublicKey($payload->k);
        if ($resolved === null) {
            return response()->json(['error' => 'unknown_site'], 401);
        }
        [$site, $wsChId] = $resolved;
        if (! $site->answers()) {
            return response()->json(['error' => 'site_disconnected'], 403);
        }
        if (! $this->originAllowed($origin, $site->domains ?? [])) {
            $this->visits->from($request, $site); // Con la línea de código, se pregunta si esa dirección también es suya (0.95.0).

            return response()->json(['error' => 'origin'], 403);
        }
        if (count($payload->events) > (int) config('igr.ingest.browser_batch_max_events')) {
            return response()->json(['error' => 'too_many_events'], 413);
        }

        $wait = PublicLimit::attempt([['igr-b-site:'.$site->id, (int) config('igr-public.ingest.per_site_per_minute', 20000), 60]]);
        if ($wait !== null) {
            return PublicLimit::response($wait, [], $this->cors($origin));
        }
        if ($this->stream->backlogged($wsChId, true)) {
            return PublicLimit::response(30, [], $this->cors($origin));
        }

        $result = new IngestResult;
        $accepted = $this->checker->check(array_values($payload->events), $site, $result, 'browser');
        // Un robot evidente (sin user agent, curl, un navegador sin pantalla, un rastreador) recibe la misma respuesta, pero
        // sus eventos no entran: no inflan la analítica ni los eventos que se cobran (0.67.0, B16).
        if (! BotSignals::automated($request)) {
            // La IP y el user agent viajan al worker solo para derivar geo y dispositivo; nunca se guardan.
            $this->stream->push($site, $wsChId, $accepted, ['ip' => (string) $request->ip(), 'ua' => (string) $request->userAgent()], true);
            // Una visita de verdad desde una de las direcciones de la web: la línea de código funciona (0.95.0).
            if ($accepted !== []) {
                $this->visits->from($request, $site);
            }
        }

        return $result->toResponse()->withHeaders($this->cors($origin));
    }

    public function preflight(Request $request): Response
    {
        return response('', 204)->withHeaders($this->cors($request->header('Origin')) + ['Access-Control-Max-Age' => '86400']);
    }

    /** @param list<string> $domains */
    private function originAllowed(?string $origin, array $domains): bool
    {
        if ($origin === null || $origin === '') {
            return false;
        }
        $host = parse_url($origin, PHP_URL_HOST);
        if (! is_string($host)) {
            return false;
        }

        return in_array(strtolower($host), array_map('strtolower', $domains), true);
    }

    /** @return array<string, string> */
    private function cors(?string $origin): array
    {
        return [
            'Access-Control-Allow-Origin' => $origin ?: '*',
            'Access-Control-Allow-Methods' => 'POST, OPTIONS',
            'Access-Control-Allow-Headers' => 'Content-Type',
            'Vary' => 'Origin',
        ];
    }
}
