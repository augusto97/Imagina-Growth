<?php

declare(strict_types=1);

namespace App\Domain\Mcp\Tools;

use App\Domain\Mcp\Leads\LeadCards;
use App\Domain\Mcp\Leads\McpLeads;
use App\Domain\Mcp\Support\McpContext;
use App\Domain\Services\Leads\Actions\SaveLeadTask;
use App\Domain\Services\Leads\Models\LeadTask;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Title('Crear una tarea')]
#[Description('Deja una tarea o una llamada pendiente con un lead para un día y una hora. Sale en «Hoy» del panel a quien la tiene: quien lleva el lead o, si no lo lleva nadie, quien conectó. El cliente no recibe nada. La respuesta dice la fecha en palabras.')]
#[IsReadOnly(false)]
#[IsDestructive]
#[IsOpenWorld(false)]
final class CreateTaskTool extends Tool
{
    protected string $name = 'create_task';

    public function handle(Request $request, SaveLeadTask $save): Response
    {
        if (($denied = McpContext::deny('leads:write')) !== null) {
            return $denied;
        }
        $who = McpLeads::viewer();
        $lead = McpLeads::lead($who, $request->get('lead_id'));
        $data = $request->validate([
            'title' => ['required', 'string', 'max:'.SaveLeadTask::TITLE_MAX],
            'due_at' => ['required', 'string', 'max:40'],
            'kind' => ['nullable', Rule::in(LeadTask::KINDS)],
            'note' => ['nullable', 'string', 'max:'.SaveLeadTask::NOTE_MAX],
            'owner' => ['nullable', 'string', 'max:120'],
        ]);
        $owner = filled($data['owner'] ?? null) ? McpLeads::member($who, $data['owner']) : null;
        if ($owner !== null && ! $who->seesAll && $owner->id !== $who->userId) {
            McpLeads::fail('owner', __('Solo un dueño, administrador o mercadeo puede asignar tareas a otra persona.'));
        }
        $task = $save->create($who, $lead, $data['title'], McpLeads::when($data['due_at'], 'due_at')->utc(), $data['kind'] ?? 'task', $data['note'] ?? null, $owner);

        return McpLeads::json(['task' => LeadCards::tasks($who, [$task])[0]]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'lead_id' => $schema->string()->description('El id del lead (ld_…), de list_leads.')->required(),
            'title' => $schema->string()->max(SaveLeadTask::TITLE_MAX)->description('Qué hay que hacer, en una línea.')->required(),
            'due_at' => $schema->string()->description('Para cuándo: AAAA-MM-DD (a las 9 a. m. del negocio) o con hora, 2026-12-28T15:00. list_leads y list_tasks dicen qué día es hoy en el negocio.')->required(),
            'kind' => $schema->string()->enum(LeadTask::KINDS)->description('Una tarea (task, por defecto) o una llamada (call).'),
            'note' => $schema->string()->max(SaveLeadTask::NOTE_MAX)->description('Más detalle para quien la hace.'),
            'owner' => $schema->string()->description('Quién la hace, si no es quien lleva el lead: me, su nombre o su id (usr_…).'),
        ];
    }
}
