<?php

declare(strict_types=1);

namespace App\Domain\Mcp\Tools;

use App\Domain\Mcp\Support\McpContext;
use App\Domain\Measurement\AdVisits\AdVisitsBrief;
use App\Domain\Measurement\Queries\AdVisitsReport;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use InvalidArgumentException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Title('Ver las citas por anuncio')]
#[Description('Citas que se agendaron en un periodo, cuántas personas llegaron (arrived), de qué campaña de anuncios vino cada una y cuánto costó cada persona que llegó. «upcoming» todavía no llega a su fecha y «unmarked» ya pasó sin que nadie dijera si la persona llegó. Un costo en null: falta el gasto de esos días o son menos de tres. Sin fechas, los últimos 30 días.')]
#[IsReadOnly]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
final class GetAdVisitsTool extends Tool
{
    protected string $name = 'get_ad_visits';

    public function handle(Request $request, AdVisitsBrief $visits): Response
    {
        if (($denied = McpContext::deny('analytics:read')) !== null) {
            return $denied;
        }
        $data = $request->validate(['from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d']]);
        $workspace = McpContext::workspace();
        try {
            [$from, $to] = AdVisitsReport::days($workspace, $data['from'] ?? null, $data['to'] ?? null);
        } catch (InvalidArgumentException $e) {
            return Response::error($e->getMessage());
        }

        return Response::json(['bookings' => AdVisitsReport::applies($workspace)] + ($visits->of($workspace, $from, $to)
            ?? ['from' => $from->toDateString(), 'to' => $to->subSecond()->toDateString(), 'visits' => 0]));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'from' => $schema->string()->description('Primer día en que se agendó, AAAA-MM-DD.'),
            'to' => $schema->string()->description('Último día incluido, AAAA-MM-DD.'),
        ];
    }
}
