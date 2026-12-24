<?php

declare(strict_types=1);

namespace App\Domain\Mcp\Tools;

use App\Domain\Mcp\Leads\McpLeads;
use App\Domain\Mcp\Support\McpContext;
use App\Domain\Services\Leads\Actions\AddLeadNote;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Title('Anotar algo en un lead')]
#[Description('Guarda una nota del equipo en la historia de un lead, a nombre de quien conectó. El cliente no la ve ni recibe nada.')]
#[IsReadOnly(false)]
#[IsDestructive]
#[IsOpenWorld(false)]
final class AddLeadNoteTool extends Tool
{
    protected string $name = 'add_lead_note';

    public function handle(Request $request, AddLeadNote $add): Response
    {
        if (($denied = McpContext::deny('leads:write')) !== null) {
            return $denied;
        }
        $who = McpLeads::viewer();
        $lead = McpLeads::lead($who, $request->get('lead_id'));
        $data = $request->validate(['text' => ['required', 'string', 'max:'.AddLeadNote::MAX]]);
        $add->handle($who, $lead, $data['text']);

        return McpLeads::json(['saved' => true, 'lead_id' => $lead->publicId(), 'url' => McpLeads::leadUrl($lead)]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'lead_id' => $schema->string()->description('El id del lead (ld_…), de list_leads.')->required(),
            'text' => $schema->string()->max(AddLeadNote::MAX)->description('La nota, con las palabras de quien la pide.')->required(),
        ];
    }
}
