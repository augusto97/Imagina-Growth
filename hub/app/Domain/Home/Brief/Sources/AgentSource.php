<?php

declare(strict_types=1);

namespace App\Domain\Home\Brief\Sources;

use App\Domain\Home\Brief\BriefContext;
use App\Domain\Home\Brief\BriefPoint;
use App\Domain\Home\Brief\BriefSource;
use App\Domain\Home\Queries\HomeConversations;
use App\Domain\Intelligence\Ai\Agent\Models\AgentQuestion;
use App\Domain\Intelligence\Insights\Money;
use App\Domain\Workspaces\Models\Workspace;

/**
 * Lo que el agente necesita del equipo (0.89.0; antes era la tarjeta «Tu agente necesita»): la acción que dejó de funcionar, sus preguntas,
 * que se contestan ahí mismo, lo que los clientes preguntaron y no supo, y lo que aprendió y espera un sí. Todo sigue en el estudio del agente.
 */
final class AgentSource implements BriefSource
{
    public function __construct(private readonly HomeConversations $conversations) {}

    public function group(): string
    {
        return 'agent';
    }

    public function points(Workspace $workspace, BriefContext $context): array
    {
        if (! $context->role->can('manageInbox') || ! $context->strategies->module('inbox') || ! $context->strategies->module('ai_agent')) {
            return [];
        }
        $needs = $this->conversations->agentNeeds();
        $review = 'bandeja/agente?seccion=revisar&parte=';
        $points = [];
        // Una acción propia que falla (0.87.0): la IA no puede hacer lo que le piden hasta que alguien revise ese sistema.
        if ($needs['actions'] > 0) {
            $points[] = OwnPoint::make('agent_actions', $this->group(), BriefPoint::LOSING, ['kind' => 'link', 'to' => 'bandeja/agente?seccion=atiende&parte=acciones'], $needs['actions'], dismissible: false);
        }
        if ($needs['questions'] > 0) {
            // La misma que va primero en «Te pregunta»: la que más hacen los clientes.
            $first = AgentQuestion::query()->where('status', 'pending')->orderByDesc('asks')->orderByDesc('id')->first();
            if ($first !== null) {
                $points[] = OwnPoint::make('agent_questions', $this->group(), BriefPoint::GAIN, ['kind' => 'answer', 'to' => $review.'preguntas', 'payload' => ['question' => $first->publicId()]], $needs['questions'],
                    ['question' => $first->question, 'asks' => Money::number($first->asks)], variant: $first->asks > 1 ? '_asked' : '');
            }
        } elseif ($needs['gaps'] > 0) {
            $points[] = OwnPoint::make('agent_gaps', $this->group(), BriefPoint::GAIN, ['kind' => 'link', 'to' => $review.'vacios'], $needs['gaps']);
        }
        if ($needs['proposals'] + $needs['lessons'] > 0) {
            $points[] = OwnPoint::make('agent_review', $this->group(), BriefPoint::IMPROVE, ['kind' => 'link', 'to' => $review.($needs['proposals'] > 0 ? 'orden' : 'reglas')], $needs['proposals'] + $needs['lessons']);
        }

        return $points;
    }
}
