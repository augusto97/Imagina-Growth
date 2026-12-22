<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Tasks;

use App\Domain\Bookings\Holds\HoldPresenter;
use App\Domain\Bookings\Models\BookingHold;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Models\Conversation;

/**
 * La hora apartada de la persona de un chat (0.79.0, docs/diseno/acciones-chat-citas-pago.md §4.6): la que espera el pago o
 * la que ya se pagó y le falta hora, también si la apartó el agente o en la página (`HoldPresenter`).
 */
final class ChatHold
{
    /** @return array<string, mixed>|null */
    public static function for(Conversation $conversation, ?Contact $contact): ?array
    {
        if ($contact === null) {
            return null;
        }
        $hold = BookingHold::query()->where('contact_id', $contact->id)
            ->where(fn ($q) => $q->where('status', 'unplaced')->orWhere(fn ($q) => $q->where('status', 'held')->where('held_until', '>', now())))
            // Primero la de este chat; entre varias, la pagada sin hora: alguien tiene que ponérsela.
            ->orderByRaw('conversation_id = ? DESC', [$conversation->id])->orderByRaw("status = 'unplaced' DESC")->orderByDesc('id')->first();

        return $hold !== null ? HoldPresenter::one($hold) : null;
    }
}
