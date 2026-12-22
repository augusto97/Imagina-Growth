<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Holds;

use App\Domain\Bookings\Contracts\BookingChatMessages;
use App\Domain\Bookings\Http\Public\PublicBooking;
use App\Domain\Bookings\Models\BookingHold;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Support\BookingSettings;
use App\Domain\Commerce\Support\OrderActions;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Workspaces\Contracts\Branding;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * Lo que se le dice a la persona de su hora apartada (0.79.0, docs/diseno/acciones-chat-citas-pago.md §5 y §13): por el
 * chat donde la pidió (`BookingChatMessages`) y, si por ahí no se puede, por correo. Son transaccionales: responden a lo que
 * acaba de pedir. El correo lleva a la página de su cita (que muestra el botón de pagar), no directo a la pasarela. Cada uno
 * sale una vez; «reenviar» usa otra clave. Un aviso que falla no deshace nada: se reporta y sigue.
 */
final class HoldNotifier
{
    public function __construct(private readonly BookingChatMessages $chat, private readonly MessageDispatcher $dispatcher, private readonly Branding $branding) {}

    /**
     * «Paga para confirmar tu cita».
     *
     * @param  bool  $again  el equipo lo reenvía: el correo vuelve a salir
     * @return 'chat'|'email'|null por dónde salió
     */
    public function held(Workspace $ws, BookingHold $hold, PaymentLink $link, bool $again = false): ?string
    {
        if ($this->chat->held($ws, $hold, $link)) {
            return 'chat';
        }

        return $this->email($ws, $hold, 'held:'.$hold->starts_at->getTimestamp().($again ? ':'.now()->format('YmdHi') : ''), fn (array $v) => [
            __('Paga para confirmar tu cita: :service', $v), __('Tu hora está apartada'), __('Paga :amount antes de las :until para confirmarla.', $v), __('Pagar :amount', $v),
        ]);
    }

    /** «Tu pago está en proceso»: la hora se guarda un poco más. */
    public function extended(Workspace $ws, BookingHold $hold): void
    {
        if (! $this->chat->extended($ws, $hold)) {
            $this->email($ws, $hold, 'extended', fn (array $v) => [
                __('Tu pago está en proceso: :service', $v), __('Tu pago está en proceso'), __('Te guardamos la hora hasta las :until. Apenas entre el pago te confirmamos.', $v), __('Ver mi cita'),
            ]);
        }
    }

    public function expired(Workspace $ws, BookingHold $hold): void
    {
        if (! $this->chat->expired($ws, $hold)) {
            $this->email($ws, $hold, 'expired', fn (array $v) => [
                __('Liberamos tu hora: :service', $v), __('No alcanzó a entrar el pago y liberamos tu hora'),
                __('Si ya pagaste, no te preocupes: apenas nos llegue el pago te confirmamos.'), __('Elegir otra hora'),
            ]);
        }
    }

    public function unplaced(Workspace $ws, BookingHold $hold): void
    {
        if (! $this->chat->unplaced($ws, $hold)) {
            $this->email($ws, $hold, 'unplaced', fn (array $v) => [
                __('Recibimos tu pago: elige otra hora para :service', $v), __('¡Recibimos tu pago de :amount!', $v),
                __('Tu hora se ocupó mientras llegaba. No tienes que pagar otra vez: elige otra aquí.'), __('Elegir otra hora'),
            ]);
        }
    }

    /**
     * @param  callable(array<string, string>): array{0: string, 1: string, 2: string, 3: string}  $text  asunto, título, explicación y botón
     * @return 'email'|null
     */
    private function email(Workspace $ws, BookingHold $hold, string $key, callable $text): ?string
    {
        try {
            $contact = Contact::query()->find($hold->contact_id);
            $service = BookingService::query()->find($hold->service_id);
            if ($contact === null || $contact->email === null || $service === null) {
                return null;
            }
            $tz = $ws->timezone ?: 'America/Bogota';
            $start = CarbonImmutable::instance($hold->starts_at);
            $vars = [
                'service' => $service->name, 'amount' => OrderActions::money($hold->price, $hold->currency),
                'until' => PublicBooking::time(CarbonImmutable::instance($hold->pay_until), $tz),
            ];
            [$subject, $title, $why, $action] = $text($vars);
            $when = __(':day a las :time', ['day' => PublicBooking::day($start, $tz), 'time' => PublicBooking::time($start, $tz)]);
            $url = BookingSettings::manageUrl($ws, (string) $hold->manage_token);
            $business = (string) ($ws->getAttribute('legal_name') ?: $ws->name);
            $html = '<div style="font-family:Inter,Arial,sans-serif;max-width:520px;margin:0 auto;padding:24px;color:#111827">'
                .'<p style="font-size:13px;color:#6B7280;margin:0 0 16px">'.e($business).'</p>'
                .'<h1 style="font-size:20px;margin:0 0 8px">'.e($title).'</h1>'
                .'<p style="font-size:16px;font-weight:600;margin:16px 0 4px">'.e($service->name).'</p>'
                .'<p style="font-size:15px;margin:0 0 12px">'.e($when).'</p>'
                .'<p style="font-size:15px;margin:0 0 20px">'.e($why).'</p>'
                .'<p style="margin:24px 0"><a href="'.e($url).'" style="background:'.e($this->branding->for($ws)->primaryColor).';color:#fff;padding:12px 20px;border-radius:8px;text-decoration:none;font-weight:600">'.e($action).'</a></p>'
                .'</div>';
            $result = $this->dispatcher->dispatch(new OutboundMessage(
                workspaceId: $ws->id, contactId: $contact->id, channel: Channel::Email, kind: MessageKind::Transactional, sourceType: 'system', sourceId: $hold->publicId(),
                context: ['subject' => $subject, 'text' => $title."\n\n".$service->name."\n".$when."\n\n".$why."\n\n".$action.': '.$url."\n\n".$business, 'html' => $html],
                idempotencyKey: 'hold:'.$hold->id.':'.$key.':email',
            ));

            return $result->sent() ? 'email' : null;
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }
}
