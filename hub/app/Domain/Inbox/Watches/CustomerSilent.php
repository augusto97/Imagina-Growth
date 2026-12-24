<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Watches;

use App\Domain\Inbox\Support\QuietChats;
use App\Domain\Inbox\Support\WaitingChats;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Database\Query\Builder;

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

    public function words(string $time): string
    {
        return __('un cliente no vuelva a escribir en :time', ['time' => $time]);
    }
}
