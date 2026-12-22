<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Contracts;

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingHold;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Workspaces\Models\Workspace;

/**
 * Los mensajes de una hora apartada por el chat donde se pidió (0.79.0, docs/diseno/acciones-chat-citas-pago.md §5.1 y
 * §8.2). Los llama quien cobra (`Holds\*`) y los implementa el chat (`Chat\HoldChatMessages`). Cada método decide si se
 * puede escribir por el chat y devuelve true si el mensaje salió; con false, quien llama manda el correo. No lanzan
 * excepciones y repetir la llamada no repite el mensaje.
 */
interface BookingChatMessages
{
    /** «Aparté tu hora…»: el valor, hasta cuándo pagar y el enlace. */
    public function held(Workspace $ws, BookingHold $hold, PaymentLink $link): bool;

    /** «Tu hora se libera en 10 minutos», con el enlace. */
    public function reminder(Workspace $ws, BookingHold $hold, PaymentLink $link): bool;

    /** «Tu pago está en proceso. Te guardo la hora hasta las…» (el nuevo `pay_until`). */
    public function extended(Workspace $ws, BookingHold $hold): bool;

    /** «¡Recibimos tu pago! Tu cita quedó confirmada»: la cita y el pago en un solo mensaje. */
    public function confirmed(Workspace $ws, BookingHold $hold, Appointment $appointment): bool;

    /** «No alcanzó a entrar el pago y liberamos tu hora», con «Ver horarios». */
    public function expired(Workspace $ws, BookingHold $hold): bool;

    /** «Recibimos tu pago, pero tu hora se ocupó: elige otra», con horarios que usan ese pago. */
    public function unplaced(Workspace $ws, BookingHold $hold): bool;
}
