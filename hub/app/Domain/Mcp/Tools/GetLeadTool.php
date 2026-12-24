<?php

declare(strict_types=1);

namespace App\Domain\Mcp\Tools;

use App\Domain\Mcp\Leads\LeadCards;
use App\Domain\Mcp\Leads\McpLeads;
use App\Domain\Mcp\Support\McpContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Title('Ver un lead')]
#[Description('Todo lo de un lead: qué busca, lo que respondió en los formularios, sus notas, sus tareas, por qué etapas pasó y los enlaces a su ficha y a su chat. El correo y el teléfono salen tapados si la conexión no tiene el permiso de verlos.')]
#[IsReadOnly]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
final class GetLeadTool extends Tool
{
    protected string $name = 'get_lead';

    public function handle(Request $request): Response
    {
        if (($denied = McpContext::deny('leads:read')) !== null) {
            return $denied;
        }
        $who = McpLeads::viewer();

        return McpLeads::json(['currency' => McpContext::workspace()->currency, 'timezone' => McpLeads::timezone()] + LeadCards::detail($who, McpLeads::lead($who, $request->get('lead_id'))));
    }

    public function schema(JsonSchema $schema): array
    {
        return ['lead_id' => $schema->string()->description('El id del lead (ld_…), de list_leads.')->required()];
    }
}
