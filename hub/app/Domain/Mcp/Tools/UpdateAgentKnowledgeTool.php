<?php

declare(strict_types=1);

namespace App\Domain\Mcp\Tools;

use App\Domain\Mcp\Actions\ChangeAgentKnowledge;
use App\Domain\Mcp\Support\McpContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Title('Cambiar lo que sabe el agente')]
#[Description('Cambia lo que sabe el agente de ventas con IA: editar o borrar una parte (con su «ref» y su «version» de get_agent_knowledge) o crear una pregunta frecuente (target faq, con question y text), una regla corta (target rule) o una parte de la ficha (target profile con key). Lee primero con get_agent_knowledge, muestra a la persona el antes y el después y pide su confirmación antes de llamar. Es todo o nada: si un cambio no es válido no se aplica ninguno y se dice cuál. Si la persona administra la bandeja se aplica directo (salvo review = true); si no, o con un token sin persona, va a «Por revisar» en el panel. No inventes precios, horarios ni datos del negocio: usa solo lo que te dijo la persona.')]
#[IsReadOnly(false)]
#[IsDestructive]
#[IsOpenWorld(false)]
final class UpdateAgentKnowledgeTool extends Tool
{
    protected string $name = 'update_agent_knowledge';

    public function handle(Request $request, ChangeAgentKnowledge $change): Response
    {
        if (($denied = McpContext::deny('agent:write')) !== null) {
            return $denied;
        }
        $data = $request->validate([
            'changes' => ['required', 'array', 'min:1', 'max:'.ChangeAgentKnowledge::MAX_CHANGES],
            'changes.*' => ['array'],
            'changes.*.op' => ['required', 'string', 'in:edit,delete,create'],
            'changes.*.ref' => ['nullable', 'string', 'max:80'],
            'changes.*.version' => ['nullable', 'string', 'max:80'],
            'changes.*.target' => ['nullable', 'string', 'in:faq,rule,profile'],
            'changes.*.key' => ['nullable', 'string', 'max:40'],
            'changes.*.question' => ['nullable', 'string', 'max:1000'],
            'changes.*.text' => ['nullable', 'string', 'max:10000'],
            'review' => ['nullable', 'boolean'],
        ]);
        $client = McpContext::client();
        $role = McpContext::role();
        try {
            $out = $change->handle(
                McpContext::workspace(), array_values((array) $data['changes']), $role !== null ? $client?->user_id : null,
                $role?->can('manageInbox') === true, (bool) ($data['review'] ?? false), (string) ($client->name ?? 'MCP'), $client?->publicId(),
            );
        } catch (ValidationException $e) {
            return Response::error(implode("\n", array_map('strval', array_merge(...array_values($e->errors())))));
        }
        $reviewUrl = McpContext::panelUrl('bandeja/agente?seccion=revisar&parte=orden');

        return Response::json($out['status'] === 'applied'
            ? [
                'status' => 'applied', 'changes' => count($out['changes']), 'created' => $out['created'],
                'note' => __('Listo: el agente ya lo usa en las conversaciones nuevas.'), 'panel_url' => McpContext::panelUrl('bandeja/agente'),
            ]
            : [
                'status' => 'review', 'changes' => count($out['changes']), 'proposal_id' => $out['proposal'], 'already_waiting' => $out['already'],
                'note' => __('Quedó en «Por revisar»: alguien que administra la bandeja lo aplica o lo descarta en el panel.'), 'review_url' => $reviewUrl,
            ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'changes' => $schema->array()->items($schema->object([
                'op' => $schema->string()->enum(['edit', 'delete', 'create'])->required(),
                'ref' => $schema->string()->description('Al editar o borrar: la «ref» de get_agent_knowledge (profile:<parte>, instructions:<sección>, kns_…, agl_…).'),
                'version' => $schema->string()->description('La «version» que leíste; si la parte cambió desde entonces, el cambio se rechaza.'),
                'target' => $schema->string()->enum(['faq', 'rule', 'profile'])->description('Al crear: pregunta frecuente, regla o parte de la ficha.'),
                'key' => $schema->string()->description('Al crear en la ficha: la parte (profile_parts de get_agent_knowledge).'),
                'question' => $schema->string()->description('La pregunta de una pregunta frecuente.'),
                'text' => $schema->string()->description('El texto nuevo completo (no un fragmento).'),
            ]))->min(1)->max(ChangeAgentKnowledge::MAX_CHANGES)->description('Los cambios, en orden.')->required(),
            'review' => $schema->boolean()->description('true para mandarlo a «Por revisar» aunque puedas aplicarlo.'),
        ];
    }
}
