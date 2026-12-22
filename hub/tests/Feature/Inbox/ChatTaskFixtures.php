<?php

use App\Domain\Inbox\Models\ChatQuestionSet;
use App\Domain\Inbox\Models\ChatTask;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Str;

/*
 * Ayudas de las pruebas de las acciones del chat (0.79.0, docs/diseno/acciones-chat-citas-pago.md §8.6). Todas llevan el
 * prefijo `chatTask` (las pruebas de Pest comparten el espacio de nombres global).
 */

/**
 * Una acción que corre en ese chat: agendar una cita, recién iniciada.
 *
 * @param  array<string, mixed>  $attrs
 */
function chatTaskRunning(Workspace $ws, Conversation $conversation, array $attrs = []): ChatTask
{
    return app(CurrentWorkspace::class)->run($ws, fn () => ChatTask::query()->create($attrs + [
        'workspace_id' => $ws->id, 'conversation_id' => $conversation->id, 'contact_id' => $conversation->contact_id, 'active_conversation_id' => $conversation->id,
        'kind' => 'booking', 'status' => 'running', 'step' => 'time', 'after' => 'team', 'prior' => ['ai_mode' => 'auto', 'ai_hold' => null, 'ai_resume_at' => null],
        'last_prompt_at' => now(), 'expires_at' => now()->addHours(2),
    ]));
}

/**
 * Un juego de preguntas del equipo: el sitio web y qué necesita.
 *
 * @param  array<string, mixed>  $attrs
 */
function chatTaskQuestions(Workspace $ws, array $attrs = []): ChatQuestionSet
{
    return app(CurrentWorkspace::class)->run($ws, fn () => ChatQuestionSet::query()->create($attrs + [
        'workspace_id' => $ws->id, 'name' => 'Datos para soporte', 'shortcut' => 'datos-soporte-'.Str::lower(Str::random(4)), 'intro' => 'Te hago unas preguntas cortas.',
        'questions' => [
            ['id' => 'q1', 'text' => '¿Cuál es tu sitio web?', 'type' => 'text', 'options' => [], 'optional' => false, 'field' => null],
            ['id' => 'q2', 'text' => '¿Qué necesitas?', 'type' => 'text', 'options' => [], 'optional' => true, 'field' => null],
        ],
    ]));
}
