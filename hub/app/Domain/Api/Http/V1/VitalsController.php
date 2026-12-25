<?php

declare(strict_types=1);

namespace App\Domain\Api\Http\V1;

use App\Domain\Api\Actions\ResolveApiContact;
use App\Domain\Api\Support\ApiError;
use App\Domain\Sites\Support\SiteCapabilities;
use App\Ingest\Http\EnvelopeChecker;
use App\Ingest\Http\IngestResult;
use App\Ingest\IngestStream;
use App\Ingest\Schema\SchemaRegistry;
use App\Support\Tenancy\CurrentWorkspace;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Métricas web reales de Imagina Turbo (ecosistema): LCP, INP y CLS por página. Entran como
 * evento `page.vitals` a ClickHouse para cruzarlas con la conversión. Solo funciona cuando el
 * contrato de eventos incluye `page.vitals`; mientras tanto responde 501.
 */
#[Group('Ecosistema', weight: 12)]
final class VitalsController
{
    public function __construct(private readonly CurrentWorkspace $current) {}

    /**
     * Enviar métricas web de una página
     *
     * `page` (URL), `lcp_ms`, `inp_ms`, `cls` y opcionales `ttfb_ms`, `device`, `samples` y `site_id`
     * (si falta, el sitio con el dominio de esa página). Necesita un sitio conectado.
     * Requiere `events:write`.
     */
    public function store(Request $request, SchemaRegistry $schemas, EnvelopeChecker $checker, IngestStream $stream): JsonResponse
    {
        if (! $schemas->isKnownEvent('page.vitals')) {
            return ApiError::make(501, 'vitals_not_enabled', __('El evento page.vitals aún no está en el contrato de eventos.'));
        }
        $data = $request->validate([
            'page' => ['required', 'string', 'max:2048'],
            'lcp_ms' => ['required', 'integer', 'min:0', 'max:120000'],
            'inp_ms' => ['required', 'integer', 'min:0', 'max:120000'],
            'cls' => ['required', 'numeric', 'min:0', 'max:100'],
            'ttfb_ms' => ['sometimes', 'integer', 'min:0', 'max:120000'],
            'device' => ['sometimes', 'in:mobile,tablet,desktop'],
            'samples' => ['sometimes', 'integer', 'min:1'],
            'site_id' => ['sometimes', 'string', 'max:40'],
        ]);
        // Sin `site_id`, el sitio de esa página (0.80.0): con varios, antes todas iban al primero.
        $site = isset($data['site_id']) ? ResolveApiContact::site((string) $data['site_id']) : (ResolveApiContact::siteOf((string) $data['page']) ?? ResolveApiContact::site(null));
        if ($site === null) {
            return ApiError::make(422, 'no_site', __('Las métricas son de una página web: conecta el sitio primero, o envía un site_id válido.'));
        }
        unset($data['site_id']);
        $envelope = json_decode((string) json_encode([
            'schema_version' => 5,
            'event_id' => (string) Str::uuid7(),
            'event' => 'page.vitals',
            'occurred_at' => now()->format(DATE_RFC3339_EXTENDED),
            'source' => ['type' => 'server', 'platform' => SiteCapabilities::source($site), 'site_id' => $site->publicId(), 'sdk' => 'hub/api-v1'],
            'identity' => (object) [],
            'properties' => $data,
        ]));
        $result = new IngestResult;
        $accepted = $checker->check([$envelope], $site, $result, 'server');
        $stream->push($site, (int) $this->current->get()->ch_id, $accepted);

        return $result->accepted > 0
            ? new JsonResponse(['accepted' => 1], 202)
            : ApiError::make(422, 'validation_failed', __('Las métricas no pasaron la validación del contrato.'));
    }
}
