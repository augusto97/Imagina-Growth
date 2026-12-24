<?php

declare(strict_types=1);

namespace App\Domain\Mcp\Tools;

use App\Domain\Intelligence\Ai\Agent\Models\AgentLesson;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Support\KnowledgeChanges;
use App\Domain\Intelligence\Ai\Agent\Support\KnowledgeInventory;
use App\Domain\Intelligence\Ai\Agent\Support\PromptBuilder;
use App\Domain\Knowledge\Support\KnowledgeLimits;
use App\Domain\Mcp\Actions\ChangeAgentKnowledge;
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

#[Title('Ver lo que sabe el agente')]
#[Description('Lo que sabe el agente de ventas con IA del negocio (el que atiende WhatsApp y el chat de la web): la ficha del negocio por partes, las secciones de las instrucciones, los procedimientos, las preguntas frecuentes, los textos y las reglas aprendidas. Cada parte trae su «ref» y su «version» para cambiarla con update_agent_knowledge, y «editable» dice si se puede cambiar desde aquí. También dice si el agente está prendido, en qué modo, los topes de largo y si tus cambios se aplican directo o van a revisión. Sin datos de clientes.')]
#[IsReadOnly]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
final class GetAgentKnowledgeTool extends Tool
{
    protected string $name = 'get_agent_knowledge';

    public function handle(Request $request): Response
    {
        if (($denied = McpContext::deny('agent:read')) !== null) {
            return $denied;
        }
        $workspace = McpContext::workspace();
        $settings = AgentSettings::current($workspace->id);
        $data = $request->validate(['type' => ['nullable', 'string', 'in:profile,instructions,procedure,faq,text,rule']]);
        $type = $data['type'] ?? null;
        $items = [];
        foreach (KnowledgeInventory::items($workspace, false) as $item) {
            if ($type !== null && $item['type'] !== $type) {
                continue;
            }
            $items[] = array_filter([
                'ref' => $item['ref'], 'type' => $item['type'], 'label' => $item['label'], 'question' => $item['question'],
                'text' => $item['text'], 'version' => $item['version'], 'editable' => $item['editable'],
            ], fn ($v) => $v !== null);
        }
        $role = McpContext::role();
        $profileKeys = [];
        foreach (AgentSettings::PROFILE_KEYS as $key) {
            $profileKeys[] = ['key' => $key, 'label' => PromptBuilder::PROFILE_LABELS[$key]];
        }

        return Response::json([
            'agent' => ['enabled' => $settings->enabled, 'mode' => $settings->default_mode, 'name' => $settings->persona_name],
            'items' => $items,
            'profile_parts' => $profileKeys,
            'limits' => [
                'changes_per_call' => ChangeAgentKnowledge::MAX_CHANGES,
                'faq_question_chars' => KnowledgeChanges::FAQ_QUESTION_MAX,
                'faq_answer_chars' => KnowledgeChanges::FAQ_ANSWER_MAX,
                'rule_chars' => AgentLesson::MAX_CHARS,
                'instructions_section_chars' => AgentSettings::SECTION_MAX,
                'profile_words' => KnowledgeLimits::profileWords(),
            ],
            'your_changes' => McpContext::can('agent:write')
                ? ($role?->can('manageInbox') === true ? 'applied' : 'review')
                : 'read_only',
            'panel_url' => McpContext::panelUrl('bandeja/agente'),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'type' => $schema->string()->enum(['profile', 'instructions', 'procedure', 'faq', 'text', 'rule'])->description('Solo un tipo de parte; vacío para todo.'),
        ];
    }
}
