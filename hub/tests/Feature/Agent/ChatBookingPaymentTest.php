<?php

use App\Domain\Bookings\Chat\ChatBookingIds;
use App\Domain\Bookings\Holds\ConfirmPaidHold;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingHold;
use App\Domain\Inbox\Models\ChatTask;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Message;
use App\Domain\Payments\Models\PaymentLink;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;
use Tests\Feature\Messaging\Support\MessagingFixtures;

require_once __DIR__.'/ChatBookingFixtures.php';

/*
 * Apartar una hora que se paga antes desde el chat (0.79.0, docs/diseno/acciones-chat-citas-pago.md §2.3, §8.1 y §9), de
 * punta a punta: el toque, la hora apartada, el enlace de la pasarela (simulada), el pago y la cita en un solo mensaje.
 */
uses(MessagingFixtures::class);

beforeEach(function () {
    $this->setUpMessaging();
    cbrSetUp($this);
});

/** La pasarela avisó el pago de ese enlace: queda pagado y la agenda lo confirma. */
function cbrPay($test, PaymentLink $link): void
{
    ($test->in)(function () use ($test, $link): void {
        $link->forceFill(['status' => 'paid', 'paid_at' => now(), 'paid_amount' => $link->amount, 'provider_payment_id' => '9001'])->save();
        ConfirmPaidHold::dispatchSync($test->ws->id, $link->id);
    });
}

function cbrLink($test): PaymentLink
{
    return ($test->in)(fn () => PaymentLink::query()->orderByDesc('created_at')->orderByDesc('id')->firstOrFail());
}

/** @return list<string> lo que salió en el chat, en orden */
function cbrSaid($test): array
{
    return ($test->in)(fn () => Message::query()->where('direction', 'out')->where('conversation_id', $test->chat->id)->orderBy('created_at')->orderBy('id')->get()
        ->map(fn (Message $m) => (string) (((array) $m->payload)['text'] ?? ''))->all());
}

it('al tocar una hora de pago queda apartada, llega un solo enlace y, al pagar, un solo mensaje con la cita', function () {
    ($this->in)(fn () => $this->hours->forceFill(['location' => 'online', 'location_detail' => 'https://meet.example.com/sala'])->save());
    cbrTap($this, ChatBookingIds::book($this->hours->id, cbrAt('2027-01-07 15:00')));

    $hold = ($this->in)(fn () => BookingHold::query()->sole());
    $link = cbrLink($this);
    expect([$hold->status, $hold->channel, $hold->conversation_id, $hold->payment_link_id])->toBe(['held', 'agent', $this->chat->id, $link->id])
        ->and(($this->in)(fn () => Appointment::query()->count()))->toBe(0)
        ->and(cbrSaid($this))->toHaveCount(1)
        ->and(cbrSaid($this)[0])->toStartWith('Aparté tu hora: Soporte por horas, el jueves 7 de enero a las 3:00 pm. Para confirmarla, paga $80.000 aquí antes de las 8:30 am: ')
        ->and(($this->in)(fn () => $this->chat->fresh()->awaiting_since))->toBeNull();

    // El cliente toca dos veces: el mismo apartado, el mismo enlace y el mismo mensaje.
    cbrTap($this, ChatBookingIds::book($this->hours->id, cbrAt('2027-01-07 15:00')));
    expect(cbrSaid($this))->toHaveCount(1)->and(($this->in)(fn () => BookingHold::query()->count() + PaymentLink::query()->count()))->toBe(2);

    cbrPay($this, $link);
    $appointment = ($this->in)(fn () => Appointment::query()->sole());
    expect($appointment->id)->toBe($hold->id)->and($appointment->payment_status)->toBe('paid')
        ->and(cbrSaid($this))->toHaveCount(2)
        ->and(cbrSaid($this)[1])->toStartWith('¡Recibimos tu pago de $80.000! Tu cita quedó confirmada: Soporte por horas, el jueves 7 de enero a las 3:00 pm (')->toContain('Entra por aquí: ');

    // Tocar la misma hora después de pagar no cobra otra vez.
    cbrTap($this, ChatBookingIds::book($this->hours->id, cbrAt('2027-01-07 15:00')));
    expect(cbrLast($this)['text'])->toStartWith('Ya tienes esa cita agendada.')->and(($this->in)(fn () => PaymentLink::query()->count()))->toBe(1);
});

it('si toca otra hora, se mueve la misma y el enlace es el mismo', function () {
    cbrTap($this, ChatBookingIds::book($this->hours->id, cbrAt('2027-01-07 15:00')));
    cbrTap($this, ChatBookingIds::book($this->hours->id, cbrAt('2027-01-08 09:00')));
    expect(($this->in)(fn () => BookingHold::query()->sole()->starts_at->getTimestamp()))->toBe(cbrAt('2027-01-08 09:00')->getTimestamp())
        ->and(($this->in)(fn () => PaymentLink::query()->count()))->toBe(1)
        ->and(cbrLast($this)['text'])->toStartWith('Listo, cambié tu hora al viernes 8 de enero a las 9:00 am. El enlace de pago es el mismo');
});

it('en el chat de la web también: tocar dos veces u otra hora no aparta dos', function () {
    $account = ($this->in)(fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'web', 'provider' => 'web', 'display_name' => 'Web', 'status' => 'active',
        'external_id' => $this->site->publicId()]));
    $chat = cbrChat($this, $account);
    foreach (['2027-01-07 15:00', '2027-01-07 15:00', '2027-01-08 09:00'] as $at) {
        cbrTap($this, ChatBookingIds::book($this->hours->id, cbrAt($at)), $chat);
    }
    expect(($this->in)(fn () => BookingHold::query()->live()->sole()->starts_at->getTimestamp()))->toBe(cbrAt('2027-01-08 09:00')->getTimestamp())
        ->and(cbrLast($this, $chat)['text'])->toStartWith('Listo, cambié tu hora al viernes 8 de enero');
});

it('a quien está en «No lo pagan» se le agenda sin enlace', function () {
    cbrTag($this, ['cortesia']);
    cbrTap($this, ChatBookingIds::book($this->hours->id, cbrAt('2027-01-07 15:00')));
    expect(($this->in)(fn () => Appointment::query()->sole()->payment_status))->toBe('waived')
        ->and(($this->in)(fn () => PaymentLink::query()->count()))->toBe(0)->and(cbrLast($this)['text'])->toStartWith('¡Listo! Tu cita quedó agendada.');
});

it('si la pasarela no crea el enlace, se lo dice, no queda la hora apartada y sigue una persona', function () {
    $this->mpFails = true;
    cbrTap($this, ChatBookingIds::book($this->hours->id, cbrAt('2027-01-07 15:00')));
    $chat = ($this->in)(fn () => $this->chat->fresh());
    expect(cbrLast($this)['text'])->toBe('No pudimos crear tu enlace de pago. Una persona del equipo te ayuda en breve.')
        ->and(($this->in)(fn () => BookingHold::query()->live()->count()))->toBe(0)->and($chat->ai_hold)->toBe('handoff')
        ->and($chat->handoff_summary)->toStartWith('Quiso reservar '.$this->hours->name.' para el jueves 7 de enero')->toContain('Conexiones → Cobros');
});

it('si la agenda está ocupada con otra reserva, ofrece intentar la misma hora', function () {
    Sleep::fake(syncWithCarbon: true); // la espera del candado, sin esperar de verdad
    $lock = Cache::lock('igr:booking:'.$this->ws->id, 30);
    $lock->get();
    cbrTap($this, $id = ChatBookingIds::book($this->web->id, cbrAt('2027-01-07 15:00')));
    expect(cbrLast($this)['text'])->toStartWith('Hay varias reservas a la vez. Inténtalo de nuevo.')
        ->and(cbrOptions($this))->toBe([['id' => $id, 'title' => 'Intentar otra vez']]);
    $lock->forceRelease();
    cbrTap($this, cbrOptions($this)[0]['id']);
    expect(($this->in)(fn () => Appointment::query()->count()))->toBe(1);
});

it('si pagó y su hora se ocupó, la que elija usa ese pago, también con un botón de antes', function (string $how) {
    $hold = cbrHold($this, ['status' => 'unplaced']);
    // Alguien más tiene las 9:00 de ese día.
    $other = bookingContact($this->ws, ['email' => 'luis@example.com', 'phone' => '+573009998877']);
    ($this->in)(fn () => Appointment::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $other->id, 'service_id' => $this->hours->id, 'starts_at' => cbrAt('2027-01-08 09:00'),
        'ends_at' => cbrAt('2027-01-08 10:00'), 'status' => 'booked', 'manage_token' => 'x']));
    $id = fn (string $at) => $how === 'nuevo' ? ChatBookingIds::usePayment($hold->id, cbrAt($at)) : ChatBookingIds::book($this->hours->id, cbrAt($at));

    cbrTap($this, $id('2027-01-08 09:00'));
    expect(cbrLast($this)['text'])->toStartWith('Ese horario se acaba de ocupar. Tu pago de Soporte por horas ya está hecho: no tienes que pagar otra vez.')
        ->and(cbrOptions($this)[0]['id'])->toStartWith('bk1:u:'.$hold->id.':');
    cbrTap($this, $id('2027-01-08 11:00'));
    $appointment = ($this->in)(fn () => Appointment::query()->where('contact_id', $this->contact->id)->sole());
    expect([$appointment->id, $appointment->payment_status, $appointment->starts_at->getTimestamp()])->toBe([$hold->id, 'paid', cbrAt('2027-01-08 11:00')->getTimestamp()])
        ->and(cbrLast($this)['text'])->toStartWith('¡Listo! Tu cita quedó confirmada. Soporte por horas, el viernes 8 de enero a las 11:00 am')
        ->and(($this->in)(fn () => PaymentLink::query()->count()))->toBe(0);

    // Ese pago ya no sirve para otra hora.
    cbrTap($this, ChatBookingIds::usePayment($hold->id, cbrAt('2027-01-08 14:00')));
    expect(cbrLast($this)['text'])->toStartWith('Ya tienes tu cita.')->and(($this->in)(fn () => Appointment::query()->where('contact_id', $this->contact->id)->count()))->toBe(1);
})->with(['nuevo', 'de antes']);

it('al cancelar una cita pagada, dice si se le devuelve', function (string $at, ?int $hours, string $status, string $says) {
    ($this->in)(fn () => $this->hours->forceFill(['refund_hours' => $hours])->save());
    $appointment = cbrAppointment($this, $this->hours, $at, ['payment_status' => 'paid', 'price' => '80000', 'currency' => 'COP']);
    cbrTap($this, ChatBookingIds::cancel($appointment->id));
    expect(cbrLast($this)['text'])->toStartWith('Listo, cancelamos tu cita de Soporte por horas')->toEndWith($says)
        ->and(($this->in)(fn () => $appointment->fresh()->payment_status))->toBe($status);
})->with([
    'a tiempo' => ['2027-01-07 15:00', 24, 'refund_due', 'Te devolvemos $80.000; el equipo te confirma cuando salga.'],
    'tarde' => ['2027-01-04 15:00', 24, 'paid', 'Como faltaban menos de 24 horas, el pago no se devuelve.'],
    'nunca' => ['2027-01-07 15:00', null, 'paid', 'El pago no se devuelve.'],
]);

it('una acción del asesor termina al apartar, y «al agendar, pásala a tu equipo» espera al pago', function () {
    ($this->in)(fn () => AgentSettings::query()->whereKey($this->ws->id)->update(['handoff_rules' => json_encode(['on_booking' => true] + AgentSettings::defaultHandoff())]));
    cbrTap($this, ChatBookingIds::book($this->hours->id, cbrAt('2027-01-07 15:00')));
    expect(($this->in)(fn () => $this->chat->fresh()->ai_mode))->toBe('auto');
    cbrPay($this, cbrLink($this));
    expect(($this->in)(fn () => $this->chat->fresh()->handoff_reason))->toBe('booked');

    $task = chatTaskRunning($this->ws, $this->chat, ['started_by' => $this->owner->id]);
    ($this->in)(fn () => $this->chat->fresh()->forceFill(['ai_mode' => 'off', 'ai_hold' => 'task'])->save());
    cbrTap($this, ChatBookingIds::book($this->hours->id, cbrAt('2027-01-08 09:00')));
    $hold = ($this->in)(fn () => BookingHold::query()->live()->sole());
    $task = ($this->in)(fn () => ChatTask::query()->findOrFail($task->id));
    expect([$hold->channel, $hold->created_by])->toBe(['inbox', $this->owner->id])->and([$task->status, $task->end_reason, $task->booking_id])->toBe(['done', 'held', $hold->id]);
});
