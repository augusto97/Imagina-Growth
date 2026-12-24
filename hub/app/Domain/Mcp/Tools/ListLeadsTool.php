<?php

declare(strict_types=1);

namespace App\Domain\Mcp\Tools;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Queries\ContactSearch;
use App\Domain\Mcp\Leads\LeadCards;
use App\Domain\Mcp\Leads\McpLeads;
use App\Domain\Mcp\Support\McpContext;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadPipeline;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Title('Ver los leads')]
#[Description('Lista los leads (posibles clientes) con su etapa, su valor, quién los lleva, el próximo paso y el enlace al panel: por defecto los abiertos, del más nuevo al más viejo. Los nuevos de hoy salen con created_since=today. Trae también los embudos con sus etapas y qué día es hoy en el negocio. Un asesor solo ve los que lleva.')]
#[IsReadOnly]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
final class ListLeadsTool extends Tool
{
    protected string $name = 'list_leads';

    public function handle(Request $request): Response
    {
        if (($denied = McpContext::deny('leads:read')) !== null) {
            return $denied;
        }
        $f = $request->validate([
            'status' => ['nullable', Rule::in(['open', 'won', 'lost', 'all'])],
            'stage' => ['nullable', 'string', 'max:80'],
            'funnel' => ['nullable', 'string', 'max:120'],
            'owner' => ['nullable', 'string', 'max:120'],
            'search' => ['nullable', 'string', 'max:120'],
            'temperature' => ['nullable', Rule::in(['cold', 'warm', 'hot'])],
            'created_since' => ['nullable', 'string', 'max:20'],
            'created_until' => ['nullable', 'string', 'max:20'],
            'sort' => ['nullable', Rule::in(['recent', 'activity', 'value', 'score'])],
        ]);
        $who = McpLeads::viewer();
        $funnels = McpLeads::funnels();
        $main = $funnels->firstOrFail();
        $funnel = filled($f['funnel'] ?? null) ? McpLeads::funnel($f['funnel']) : null;
        // Un lead sin embudo es del principal.
        $in = fn (Builder $q, LeadPipeline $p): Builder => $q->where(fn (Builder $w) => $w->where('pipeline_id', $p->id)->when($p->id === $main->id, fn (Builder $x) => $x->orWhereNull('pipeline_id')));

        $query = $who->scope(Lead::query());
        if ($funnel !== null) {
            $in($query, $funnel);
        }
        if (filled($f['stage'] ?? null)) {
            $stages = ($funnel !== null ? collect([$funnel]) : $funnels)->map(fn (LeadPipeline $p) => [$p, McpLeads::stageIn($p, $f['stage'])])->filter(fn (array $s) => $s[1] !== null);
            if ($stages->isEmpty()) {
                McpLeads::stage($funnel ?? $main, $f['stage']); // dice cuáles hay
            }
            $query->where(function (Builder $q) use ($stages, $in): void {
                foreach ($stages as [$p, $key]) {
                    $q->orWhere(fn (Builder $w) => $in($w, $p)->where('stage', $key));
                }
            });
        }
        // Con una etapa se ven todos los suyos: «los ganados de hoy» también es una etapa.
        match ($f['status'] ?? (filled($f['stage'] ?? null) ? 'all' : 'open')) {
            'open' => $query->whereNull('won_at')->whereNull('lost_at'),
            'won' => $query->whereNotNull('won_at'),
            'lost' => $query->whereNotNull('lost_at'),
            default => null,
        };
        if (filled($f['owner'] ?? null)) {
            $query->where('owner_id', strtolower(trim($f['owner'])) === 'none' ? null : McpLeads::member($who, $f['owner'])->id);
        }
        if (filled($f['search'] ?? null)) {
            $people = Contact::query()->select('id');
            ContactSearch::apply($people, McpContext::workspace(), $f['search']);
            $query->whereIn('contact_id', $people);
        }
        if (isset($f['temperature'])) {
            $query->where('temperature', $f['temperature']);
        }
        if (filled($f['created_since'] ?? null)) {
            $query->where('created_at', '>=', McpLeads::day($f['created_since'], 'created_since')->utc());
        }
        if (filled($f['created_until'] ?? null)) {
            $query->where('created_at', '<', McpLeads::day($f['created_until'], 'created_until')->addDay()->utc());
        }

        $page = McpContext::page($request);
        $limit = McpLeads::limit($request);
        $total = (clone $query)->count();
        match ($f['sort'] ?? 'recent') {
            'activity' => $query->orderByDesc('last_activity_at'),
            'value' => $query->orderByRaw('value_ws IS NULL')->orderByDesc('value_ws'),
            'score' => $query->orderByDesc('score'),
            default => $query->orderByDesc('created_at'),
        };
        $leads = $query->orderByDesc('id')->forPage($page, $limit)->get();

        return McpLeads::json([
            'today' => McpLeads::now()->toDateString(),
            'timezone' => McpLeads::timezone(),
            'currency' => McpContext::workspace()->currency,
            'leads' => LeadCards::rows($who, array_values($leads->all())),
            'paging' => McpContext::paging($leads, $total, $page, $limit),
            'funnels' => $funnels->map(fn (LeadPipeline $p) => ['id' => $p->publicId(), 'name' => $p->name, 'main' => $p->id === $main->id, 'stages' => LeadCards::stages($p)])->values()->all(),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'status' => $schema->string()->enum(['open', 'won', 'lost', 'all'])->description('Abiertos (open, por defecto), ganados, perdidos o todos.'),
            'stage' => $schema->string()->description('Una etapa por su nombre («Propuesta») o su clave.'),
            'funnel' => $schema->string()->description('Un embudo por su nombre o su id (lpl_…). Sin él, todos.'),
            'owner' => $schema->string()->description('Quién los lleva: me (quien conectó), none (sin nadie), su nombre o su id (usr_…).'),
            'search' => $schema->string()->description('El nombre, el teléfono o el correo de la persona.'),
            'temperature' => $schema->string()->enum(['cold', 'warm', 'hot'])->description('Qué tan interesada está: fría, tibia o caliente.'),
            'created_since' => $schema->string()->description('Desde qué día entraron: AAAA-MM-DD (del negocio), today o yesterday.'),
            'created_until' => $schema->string()->description('Hasta qué día, incluido: AAAA-MM-DD, today o yesterday.'),
            'sort' => $schema->string()->enum(['recent', 'activity', 'value', 'score'])->description('Orden: los más nuevos (recent, por defecto), los que se movieron hace menos, los de más valor o los de más puntaje.'),
            'limit' => $schema->integer()->description('Leads por página (1 a 50; 20 por defecto).'),
            'page' => $schema->integer()->description('Página, desde 1. Si la respuesta trae next_page, hay más.'),
        ];
    }
}
