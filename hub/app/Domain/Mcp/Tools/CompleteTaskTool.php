<?php

declare(strict_types=1);

namespace App\Domain\Mcp\Tools;

use App\Domain\Mcp\Leads\LeadCards;
use App\Domain\Mcp\Leads\McpLeads;
use App\Domain\Mcp\Support\McpContext;
use App\Domain\Services\Leads\Actions\SaveLeadTask;
use App\Domain\Services\Leads\Models\LeadTask;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Title('Completar una tarea')]
#[Description('Marca como hecha una tarea o una llamada con un lead, a nombre de quien conectó, y la quita de sus pendientes. Con done=false la vuelve a dejar pendiente. Un asesor solo completa las suyas.')]
#[IsReadOnly(false)]
#[IsDestructive]
#[IsOpenWorld(false)]
final class CompleteTaskTool extends Tool
{
    protected string $name = 'complete_task';

    public function handle(Request $request, SaveLeadTask $save): Response
    {
        if (($denied = McpContext::deny('leads:write')) !== null) {
            return $denied;
        }
        $data = $request->validate(['task_id' => ['required', 'string', 'max:40'], 'done' => ['nullable', 'boolean']]);
        $who = McpLeads::viewer();
        $task = LeadTask::findByPublicId(trim($data['task_id']));
        if ($task === null || ! $who->handles($task)) {
            McpLeads::fail('task_id', __('No encontramos esa tarea. Búscala con list_tasks y usa su id (ltk_…).'));
        }
        $status = ($data['done'] ?? true) ? 'done' : 'open';
        if ($task->status !== $status) {
            $save->change($who, $task, $status); // repetirlo no cambia quién la hizo ni cuándo
        }

        return McpLeads::json(['task' => LeadCards::tasks($who, [$task])[0]]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'task_id' => $schema->string()->description('El id de la tarea (ltk_…), de list_tasks o get_lead.')->required(),
            'done' => $schema->boolean()->description('Hecha (por defecto) o, con false, pendiente otra vez.'),
        ];
    }
}
