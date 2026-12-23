<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Balance;

use App\Domain\Bookings\Http\Public\PublicBooking;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Support\BookingMail;
use App\Domain\Bookings\Support\BookingSettings;
use App\Domain\Commerce\Support\OrderActions;
use App\Domain\Commerce\Support\OrderChat;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Workspaces\Contracts\Branding;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * «¡Recibimos tu pago de $56.000! Ya no debes nada…» (0.82.0, docs/diseno/anticipos-citas.md §3): lo que se le dice a quien paga
 * lo que faltaba de su cita. Por el chat del anticipo y, si por ahí no se puede, por correo, una vez por enlace. Lo que se
 * registra en el negocio no pasa por aquí: quien lo registró está con el cliente. Si falla se reporta: el pago ya quedó.
 */
final class BalanceNotifier
{
    public function __construct(private readonly OrderChat $chat, private readonly MessageDispatcher $dispatcher, private readonly Branding $branding) {}

    public function paid(Workspace $ws, PaymentLink $link, ?Conversation $conversation): void
    {
        try {
            $appointment = $link->balance_for !== null ? Appointment::query()->find($link->balance_for) : null;
            $service = $appointment !== null ? BookingService::query()->find($appointment->service_id) : null;
            if ($appointment === null || $service === null) {
                return;
            }
            // Contando este pago aunque la cita todavía no se haya puesto al día (va en la cola).
            $left = BalanceBook::left($appointment);
            $owes = (float) $left > 0;
            $vars = ['amount' => OrderActions::money((string) $link->paid_amount, $link->currency), 'left' => OrderActions::money($left, $link->currency), 'service' => $service->name];
            $text = $owes ? __('¡Recibimos tu pago de :amount! Quedan :left por pagar de tu cita de :service.', $vars) : __('¡Recibimos tu pago de :amount! Ya no debes nada de tu cita de :service.', $vars);
            if ($conversation !== null && $conversation->contact_id === $appointment->contact_id && $this->chat->say($conversation, $text, null, 'pyl:'.$link->id.':paid', 'auto')->sent()) {
                return;
            }
            $this->email($ws, $appointment, $service, $link, __('¡Recibimos tu pago de :amount!', $vars), $owes ? __('Quedan :left por pagar.', $vars) : __('Ya no debes nada de esta cita.'));
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function email(Workspace $ws, Appointment $appointment, BookingService $service, PaymentLink $link, string $title, string $why): void
    {
        $contact = Contact::query()->find($appointment->contact_id);
        if ($contact === null || $contact->email === null) {
            return;
        }
        $tz = $ws->timezone ?: 'America/Bogota';
        $start = CarbonImmutable::instance($appointment->starts_at);
        $this->dispatcher->dispatch(new OutboundMessage(
            workspaceId: $ws->id, contactId: $contact->id, channel: Channel::Email, kind: MessageKind::Transactional, sourceType: 'system', sourceId: $appointment->publicId(),
            context: ['subject' => __('Recibimos tu pago: :service', ['service' => $service->name])] + BookingMail::body($ws, $this->branding->for($ws)->primaryColor, $title, $service->name,
                __(':day a las :time', ['day' => PublicBooking::day($start, $tz), 'time' => PublicBooking::time($start, $tz)]), $why, __('Ver mi cita'), BookingSettings::manageUrl($ws, (string) $appointment->manage_token)),
            idempotencyKey: 'pyl:'.$link->id.':paid:email',
        ));
    }
}
