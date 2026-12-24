<?php

declare(strict_types=1);

namespace App\Domain\Mcp\Tools;

use App\Domain\Mcp\Leads\LeadCards;
use App\Domain\Mcp\Leads\McpLeads;
use App\Domain\Mcp\Support\McpContext;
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

#[Title('Ver las tareas')]
#[Description('Lista las tareas y llamadas pendientes con los leads: qué hay que hacer, para cuándo, quién la tiene y con quién. Por defecto las pendientes, de la más vieja a la más nueva. Un asesor solo ve las suyas y las de los leads que lleva, si pide un lead.')]
#[IsReadOnly]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
final class ListTasksTool extends Tool
{
    protected string $name = 'list_tasks';

    public function handle(Request $request): Response
    {
        if (($denied = McpContext::deny('leads:read')) !== null) {
            return $denied;
        }
        $f = $request->validate([
            'status' => ['nullable', Rule::in(['open', 'done', 'all'])],
            'due' => ['nullable', Rule::in(['overdue', 'today', 'week', 'all'])],
            'kind' => ['nullable', Rule::in(LeadTask::KINDS)],
            'owner' => ['nullable', 'string', 'max:120'],
            'lead_id' => ['nullable', 'string', 'max:40'],
        ]);
        $who = McpLeads::viewer();
        $query = LeadTask::query();
        if (filled($f['lead_id'] ?? null)) {
            $query->where('lead_id', McpLeads::lead($who, $f['lead_id'])->id);
        } elseif (! $who->seesAll) {
            $query->where('owner_id', $who->userId ?? '-');
        }
        $status = $f['status'] ?? 'open';
        if ($status !== 'all') {
            $query->where('status', $status);
        }
        if (isset($f['kind'])) {
            $query->where('kind', $f['kind']);
        }
        if (filled($f['owner'] ?? null)) {
            $query->where('owner_id', strtolower(trim($f['owner'])) === 'none' ? null : McpLeads::member($who, $f['owner'])->id);
        }
        // Lo de hoy y lo de la semana traen también lo atrasado: igual hay que hacerlo.
        match ($f['due'] ?? 'all') {
            'overdue' => $query->where('status', 'open')->where('due_at', '<', now()),
            'today' => $query->where('due_at', '<=', McpLeads::now()->endOfDay()->utc()),
            'week' => $query->where('due_at', '<=', McpLeads::now()->addDays(6)->endOfDay()->utc()),
            default => null,
        };
        $page = McpContext::page($request);
        $limit = McpLeads::limit($request);
        $total = (clone $query)->count();
        $tasks = $query->when($status === 'done', fn ($q) => $q->orderByDesc('done_at'), fn ($q) => $q->orderByRaw("status = 'done'")->orderBy('due_at'))->orderBy('id')->forPage($page, $limit)->get();

        return McpLeads::json([
            'now' => McpLeads::iso(now()),
            'timezone' => McpLeads::timezone(),
            'tasks' => LeadCards::tasks($who, $tasks->all()),
            'paging' => McpContext::paging($tasks, $total, $page, $limit),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'status' => $schema->string()->enum(['open', 'done', 'all'])->description('Pendientes (open, por defecto), hechas o todas.'),
            'due' => $schema->string()->enum(['overdue', 'today', 'week', 'all'])->description('Atrasadas, para hoy o para los próximos 7 días (las dos últimas traen también las atrasadas).'),
            'kind' => $schema->string()->enum(LeadTask::KINDS)->description('Tareas (task) o llamadas (call).'),
            'owner' => $schema->string()->description('De quién: me (quien conectó), none (de nadie), su nombre o su id (usr_…).'),
            'lead_id' => $schema->string()->description('Solo las de un lead (ld_…).'),
            'limit' => $schema->integer()->description('Tareas por página (1 a 50; 20 por defecto).'),
            'page' => $schema->integer()->description('Página, desde 1. Si la respuesta trae next_page, hay más.'),
        ];
    }
}
