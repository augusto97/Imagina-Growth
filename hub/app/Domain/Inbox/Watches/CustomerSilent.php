<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Watches;

use App\Domain\Flows\Graph\Durations;
use App\Domain\Inbox\Support\QuietChats;
use App\Domain\Inbox\Support\ServiceLevel;
use App\Domain\Inbox\Support\WaitingChats;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConfig;
use App\Domain\Intelligence\Ai\Agent\Support\AgentFollowUp;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Database\Query\Builder;
use stdClass;

/**
 * El cliente no ha vuelto a escribir desde que le contestaron (0.93.0). Cuenta desde la última respuesta de una persona o del agente
 * (`conversations.answered_at`): lo que sale solo no la mueve, así que la automatización puede preguntar «¿Sigues ahí?», esperar y saber si
 * el cliente respondió.
 *
 * El que nadie ha contestado, el que la IA pasó a una persona y el que espera que aprueben una respuesta son de `ChatUnanswered`: ahí quien
 * no ha vuelto es el negocio. Tampoco cuenta el que tiene algo en camino (`QuietChats`).
 */
final class CustomerSilent extends ChatMoment
{
    public const KEY = 'customer_silent';

    public function key(): string
    {
        return self::KEY;
    }

    public function span(): array
    {
        return ['units' => ['minutes', 'hours', 'days'], 'min' => 10 * 60, 'max' => 60 * 86400, 'value' => 1, 'unit' => 'days'];
    }

    public function businessHours(): bool
    {
        return false;
    }

    public function waiting(Workspace $workspace, array $settings, ?array $only = null): Builder
    {
        $query = self::chats($workspace)->where('conversations.status', 'open')->whereNull('conversations.awaiting_since')
            ->whereNotNull('conversations.answered_at')->whereColumn('conversations.answered_at', '>=', 'conversations.last_inbound_at')
            ->where(fn (Builder $q) => $q->whereNull('conversations.ai_hold')->orWhereNotIn('conversations.ai_hold', [...WaitingChats::HOLDS, 'task']));
        QuietChats::nothingPlanned($query, $workspace->id);

        return self::chosen($query, $settings, $only)->select(['conversations.id as thing_id', 'conversations.contact_id', 'conversations.answered_at as since'])
            ->selectRaw('NULL AS born, NULL AS site_id');
    }

    public function alongside(Workspace $workspace): array
    {
        $idle = ServiceLevel::of($workspace)['idle'];
        $hours = fn (int $value): string => Durations::words(['value' => $value, 'unit' => 'hours']);
        $out = [];
        if ($idle['enabled']) {
            $out[] = ['text' => $idle['remind']
                ? __('«Cerrar los chats que se quedan quietos» está encendido: a las :ask de tu último mensaje le pregunta «¿Sigues ahí?» y :close después cierra el chat. Un chat cerrado ya no entra aquí.', ['ask' => $hours($idle['remind_hours']), 'close' => $hours($idle['close_hours'])])
                : __('«Cerrar los chats que se quedan quietos» está encendido: a las :close de tu último mensaje cierra el chat. Un chat cerrado ya no entra aquí.', ['close' => $hours($idle['close_hours'])]),
                'action' => __('Cambiarlo'), 'path' => 'bandeja?tab=ajustes#atencion'];
        }
        if (AgentFollowUp::enabled(AgentConfig::published($workspace->id))) {
            $out[] = ['text' => __('El seguimiento del agente con IA está encendido: ya le escribe a quien deja de responder.'), 'action' => __('Ver el seguimiento'), 'path' => 'bandeja/agente?seccion=atiende&parte=seguimiento'];
        }

        return $out;
    }

    public function words(string $time): string
    {
        return __('un cliente no vuelva a escribir en :time', ['time' => $time]);
    }

    public function why(string $time): string
    {
        return __('Llevaba :time sin escribir', ['time' => $time]);
    }

    protected function moved(stdClass $chat, string $since): ?array
    {
        return match (true) {
            $chat->last_inbound_at !== null && $chat->last_inbound_at > $since => ['wrote', (string) $chat->last_inbound_at],
            $chat->status === 'pending' => ['held', $chat->pending_since !== null ? (string) $chat->pending_since : null],
            $chat->answered_at !== null && $chat->answered_at > $since => ['written_again', (string) $chat->answered_at],
            default => null,
        };
    }
}
