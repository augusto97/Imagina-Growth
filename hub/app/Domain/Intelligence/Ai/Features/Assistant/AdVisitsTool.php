<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Features\Assistant;

use App\Domain\Intelligence\Ai\Data\AiTool;
use App\Domain\Measurement\AdVisits\AdVisitsBrief;
use App\Domain\Measurement\Queries\AdVisitsReport;
use App\Domain\Workspaces\Models\Workspace;
use InvalidArgumentException;

/**
 * Las citas por anuncio para «Pregúntale a la IA» (0.94.0): «¿cuál anuncio me trae más personas que llegan?». Devuelve lo de «Del anuncio a la
 * venta» (`AdVisitsBrief`), ya calculado; la IA solo lo redacta. Un negocio sin agenda no la tiene.
 */
final class AdVisitsTool
{
    public const NAME = 'get_ad_visits';

    public static function for(Workspace $workspace): ?AiTool
    {
        if (! AdVisitsReport::applies($workspace)) {
            return null;
        }
        $date = fn (string $what): array => ['type' => 'string', 'description' => $what.', AAAA-MM-DD (en la zona del negocio).'];

        return new AiTool(self::NAME, 'Cuántas citas se agendaron entre dos fechas, cuántas personas llegaron, de qué anuncio vino cada una y cuánto costó cada persona que llegó. '
            .'Úsala cuando pregunten qué anuncio o campaña trae citas o personas, o cuánto cuesta cada una. «por_venir» todavía no llega a su fecha: no son personas que faltaron. '
            .'Con un costo en null, no lo digas: falta el gasto o son muy pocas.',
            ['type' => 'object', 'properties' => ['from' => $date('Primer día'), 'to' => $date('Último día incluido')], 'required' => ['from', 'to'], 'additionalProperties' => false],
            function (array $input) use ($workspace): array {
                try {
                    [$from, $to] = AdVisitsReport::days($workspace, is_string($input['from'] ?? null) ? $input['from'] : null, is_string($input['to'] ?? null) ? $input['to'] : null);
                } catch (InvalidArgumentException $e) {
                    throw new InvalidArgumentException('Las fechas van en formato AAAA-MM-DD y no pueden pasar de un año.', previous: $e);
                }
                $b = app(AdVisitsBrief::class)->of($workspace, $from, $to);
                $period = ['desde' => $from->toDateString(), 'hasta' => $to->subSecond()->toDateString()];

                return $b === null ? ['periodo' => $period, 'citas' => 0] : [
                    'periodo' => $period, 'moneda' => $b['currency'], 'frase' => $b['sentence'],
                    'citas' => $b['visits'], 'llegaron' => $b['arrived'], 'no_llegaron' => $b['missed'], 'por_venir' => $b['upcoming'], 'sin_marcar' => $b['unmarked'],
                    'de_anuncios' => ['citas' => $b['from_ads'], 'llegaron' => $b['arrived_from_ads'], 'gasto' => $b['spend'], 'costo_por_cita' => $b['cost_per_visit'], 'costo_por_persona' => $b['cost_per_arrival']],
                    'campanas' => array_map(fn (array $a): array => ['nombre' => $a['name'], 'red' => $a['platform'], 'gasto' => $a['spend'], 'citas' => $a['visits'], 'llegaron' => $a['arrived'], 'costo_por_persona' => $a['cost_per_arrival']], $b['ads']),
                ];
            });
    }
}
