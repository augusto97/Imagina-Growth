<?php

declare(strict_types=1);

namespace App\Domain\Mcp\Tools;

use App\Domain\Api\Http\V1\Presenters;
use App\Domain\Mcp\Support\McpContext;
use App\Domain\Segments\Models\Segment;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Title('Ver los grupos de clientes')]
#[Description('Lista los grupos de clientes del negocio (segmentos), con cuántas personas tienen y lo que han comprado. Sirve para elegir a quién va una campaña.')]
#[IsReadOnly]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
final class ListSegmentsTool extends Tool
{
    protected string $name = 'list_segments';

    public function handle(Request $request): Response
    {
        if (($denied = McpContext::deny('segments:read')) !== null) {
            return $denied;
        }
        $limit = max(1, min(200, (int) ($request->get('limit') ?? 100)));
        $search = is_string($request->get('search')) ? trim((string) $request->get('search')) : '';
        $page = McpContext::page($request);
        $query = Segment::query();
        if ($search !== '') {
            $query->where('name', 'like', '%'.addcslashes($search, '%_\\').'%');
        }

        $total = (clone $query)->count();
        $rows = $query->orderByDesc('member_count')->orderBy('id')->forPage($page, $limit)->get();

        return Response::json(['segments' => $rows->map(fn (Segment $s) => Presenters::segment($s))->values()->all()] + McpContext::paging($rows, $total, $page, $limit));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'search' => $schema->string()->description('Parte del nombre del segmento.'),
            'limit' => $schema->integer()->description('Segmentos por página (1 a 200; 100 por defecto).'),
            'page' => $schema->integer()->description('Página, desde 1. Si la respuesta trae next_page, hay más.'),
        ];
    }
}
