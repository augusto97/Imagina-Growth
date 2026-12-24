<?php

declare(strict_types=1);

namespace App\Domain\Flows\Support;

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingStaff;
use App\Domain\Cases\Models\SupportCase;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Flows\Watches\WatchedRun;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\SalesQuotes\Models\SalesQuote;

/**
 * Quién atiende eso por lo que empezó una automatización (0.93.0): quien tiene el chat o el caso, quien mandó el enlace o la cotización, con quién
 * es la cita. Es para dejarle la tarea si el lead no tiene vendedor: sin nadie, solo la ven quienes ven todo, y nadie llama. Quien pregunta mira
 * si sigue en el equipo.
 */
final class RunOwner
{
    public static function of(FlowRun $run): ?string
    {
        $thing = WatchedRun::thing($run);
        if ($thing === null) {
            return TriggerQuote::seller($run);
        }

        return match (($run->context ?? [])['watch']['subject'] ?? null) {
            'chat' => Conversation::query()->find($thing)?->assignee_id,
            'case' => SupportCase::query()->find($thing)?->owner_id,
            'quote' => ($quote = SalesQuote::query()->find($thing)) !== null ? $quote->owner_id ?? $quote->created_by : null,
            'payment_link' => PaymentLink::query()->find($thing)?->created_by,
            'appointment' => BookingStaff::query()->find(Appointment::query()->find($thing)?->staff_id)?->user_id,
            default => null,
        };
    }
}
