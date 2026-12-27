<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Support;

use App\Domain\Inbox\Jobs\RunConversationAgent;
use App\Domain\Inbox\Jobs\WatchUnansweredChat;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Support\AgentAttention;
use App\Domain\Intelligence\Ai\Agent\Support\MailTraffic;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Workspaces\Models\Workspace;

/**
 * Despierta a la IA por un mensaje del cliente cuando le toca (`AgentAttention`) y deja a quien vigila que responda
 * (`WatchUnansweredChat`). Lo llaman `OnInboundMessage` al entrar el mensaje y `ClassifyInboundMessage` (0.84.0) cuando, al
 * leerlo con su contexto, corrige una charla que se había tomado por personal.
 */
final class AgentWake
{
    /** Los segundos que espera la IA, o null si ahora no le toca. */
    public static function for(Workspace $workspace, Conversation $conversation, Message $message, AgentSettings $settings, bool $alerts): ?int
    {
        $delay = AgentAttention::delay($conversation, $settings, $workspace);
        if ($delay !== null) {
            $delay = max($delay, MailTraffic::wait($message)); // un correo da tiempo a que llegue el que le faltaba (0.96.0)
            RunConversationAgent::dispatch($workspace->id, $conversation->id, $message->id)->delay($delay);
            // «La IA no respondió» (0.16.0): si en un rato el cliente sigue sin respuesta, avisa al equipo.
            if ($alerts) {
                WatchUnansweredChat::schedule($conversation, $message, $delay);
            }
        } elseif (($closing = AgentAttention::atClosing($conversation, $settings, $workspace)) !== null) {
            // «Solo fuera de tu horario» (0.78.0): en horario atiende el equipo; lo que quede sin responder, la IA al cerrar.
            RunConversationAgent::atClosing($conversation, $message, $closing);
            if ($alerts) {
                WatchUnansweredChat::schedule($conversation, $message, (int) ceil(now()->diffInSeconds($closing, false)));
            }
        }

        return $delay;
    }
}
