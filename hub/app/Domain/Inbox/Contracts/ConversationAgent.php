<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Contracts;

use App\Domain\Intelligence\Ai\Exceptions\AiUnavailable;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;

/**
 * El agente de ventas con IA de la bandeja (M11, inteligencia.md §6.7). La bandeja
 * lo llama con cada mensaje entrante de una conversación con `ai_mode` distinto de
 * `off`, y cuando un agente humano pide una sugerencia.
 *
 * - `auto`: responde él (mensaje de servicio dentro de la ventana de 24 h) o pasa
 *   la conversación a un humano.
 * - `assist`: deja una sugerencia que el humano revisa y envía.
 *
 * Por defecto `NullConversationAgent` (no hace nada). Lo implementa `SalesAgent`.
 */
interface ConversationAgent
{
    public function onInbound(Conversation $conversation, Message $inbound): void;

    /**
     * Una respuesta sugerida para el último mensaje de la persona (o para `$message`, uno suyo en particular, 0.16.0), o
     * null si no hay qué sugerir.
     *
     * @throws AiUnavailable si la IA no respondió (0.84.0): quien la pidió lee el motivo
     */
    public function suggest(Conversation $conversation, ?Message $message = null): ?string;
}
