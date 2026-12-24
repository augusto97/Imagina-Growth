<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Holds;

use App\Domain\Bookings\Http\Public\PublicBooking;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingHold;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Models\BookingStaff;
use App\Domain\Commerce\Support\OrderActions;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Payments\Exceptions\LinkNotCreated;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Payments\Support\PaymentTexts;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Los avisos al equipo de una cita que se paga antes (0.79.0): el pago se quedó sin cita (la hora se ocupó mientras llegaba o
 * borraron los datos de la persona) o no se pudo crear el enlace. Dicen qué pasó y qué hacer. Uno por pago o por causa.
 */
final class HoldTeamNotice
{
    /** «Mario pagó $80.000 y su hora se ocupó». */
    public static function unplaced(Workspace $ws, BookingHold $hold): void
    {
        $tz = $ws->timezone ?: 'America/Bogota';
        $start = CarbonImmutable::instance($hold->starts_at);
        $name = Contact::query()->find($hold->contact_id)?->displayName() ?: __('Un cliente');
        $staff = $hold->staff_id !== null ? BookingStaff::query()->find($hold->staff_id)?->user_id : null;
        $assignee = $hold->conversation_id !== null ? Conversation::query()->find($hold->conversation_id)?->assignee_id : null;
        DeliverTeamNotice::for($ws, new TeamNotice(
            kind: 'appointment.unplaced', group: 'appointments',
            title: __(':name pagó y le falta hora', ['name' => $name]),
            body: __('Pagó :amount por «:service», pero su hora (:day, :time) se ocupó. Ofrécele otra: no tiene que pagar de nuevo.', [
                'amount' => OrderActions::money($hold->price, $hold->currency), 'service' => BookingService::query()->whereKey($hold->service_id)->value('name') ?? __('Cita'),
                'day' => PublicBooking::day($start, $tz), 'time' => PublicBooking::time($start, $tz),
            ]),
            path: 'agenda?pago=unplaced', dedupe: 'hold:'.$hold->id.':unplaced', subjectType: 'contact', subjectId: $hold->contact_id,
            userIds: array_values(array_unique(array_filter([$staff, $assignee, $hold->created_by], fn ($id) => is_string($id) && $id !== ''))), contactId: $hold->contact_id,
        ));
    }

    /**
     * Una persona quiso reservar y la pasarela no creó el enlace: a quien puede arreglarlo, con el motivo y qué hacer. Sin
     * datos de la persona. Uno al día por causa: la siguiente reserva fallaría por lo mismo.
     */
    public static function linkFailed(Workspace $ws, BookingService $service, Throwable $e, ?string $actorUserId): void
    {
        $reason = $e instanceof LinkNotCreated ? $e->reason : 'other';
        DeliverTeamNotice::for($ws, new TeamNotice(
            kind: 'connection.alert', group: 'connections', title: __('No pudimos crear el enlace de pago de «:service»', ['service' => $service->name]),
            body: self::whyLinkFailed($e), path: 'conexiones',
            // Lo que rechaza la pasarela puede ser el precio de ese servicio; lo demás es de la cuenta.
            dedupe: 'booking-link:'.($reason === 'rejected' ? $service->id : $ws->id).':'.$reason, excludeUserId: $actorUserId,
        ));
    }

    /** El motivo y qué hacer, para el equipo: lo dicen el aviso, el panel y la nota del chat. */
    public static function whyLinkFailed(Throwable $e): string
    {
        $vars = $e instanceof LinkNotCreated ? ['provider' => $e->provider, 'detail' => $e->detail] : [];

        return match (true) {
            $e instanceof LinkNotCreated && $e->reason === 'invalid_keys' => __(':provider ya no acepta las llaves de tu cuenta. Vuelve a conectarla en Conexiones → Cobros.', $vars),
            $e instanceof LinkNotCreated && $e->reason === 'unreachable' => __(':provider no respondió. Inténtalo en unos minutos; si sigue igual, revisa tu cuenta en Conexiones → Cobros.', $vars),
            $e instanceof LinkNotCreated => __(':provider no aceptó el cobro (respondió «:detail»). Revisa el precio del servicio y tu cuenta en Conexiones → Cobros.', $vars),
            // Sin cuenta activa, el texto ya dice dónde conectarla.
            $e instanceof ValidationException => $e->getMessage(),
            default => __('No pudimos crear el enlace de pago. Inténtalo de nuevo; si sigue igual, revisa tu cuenta en Conexiones → Cobros.'),
        };
    }

    /** Devolvieron una parte de lo que pagó por una cita que no va (0.82.0): cuál falta y dónde. Uno por lo que falta. */
    public static function refundLeft(Workspace $ws, Appointment $appointment): void
    {
        $name = Contact::query()->find($appointment->contact_id)?->displayName() ?: __('Un cliente');
        $staff = $appointment->staff_id !== null ? BookingStaff::query()->find($appointment->staff_id)?->user_id : null;
        $left = RefundPolicy::pending($appointment);
        DeliverTeamNotice::for($ws, new TeamNotice(
            kind: 'appointment.unplaced', group: 'appointments', title: __('Falta devolverle :amount a :name', ['amount' => OrderActions::money($left, (string) $appointment->currency), 'name' => $name]),
            body: __('Se le devolvió una parte de lo que pagó por su cita. Falta: :payments. Márcalo en la cita cuando salga.', ['payments' => self::payments($appointment)]),
            path: 'agenda?cita='.$appointment->publicId(), dedupe: 'appointment:'.$appointment->id.':refund-left:'.$left, subjectType: 'appointment', subjectId: $appointment->id,
            userIds: array_values(array_filter([$staff], fn ($id) => is_string($id) && $id !== '')), contactId: $appointment->contact_id,
        ));
    }

    /** «$24.000 en Mercado Pago (pago 123) y $56.000 en el negocio (efectivo)»: lo que hay que devolver y por dónde entró. */
    public static function payments(Appointment $appointment): string
    {
        $parts = array_map(function (array $due) use ($appointment): string {
            [$l, $amount] = [$due['payment'], OrderActions::money($due['amount'], (string) $appointment->currency)];

            return $l->provider === PaymentLink::MANUAL
                ? (string) __(':amount que pagó en el negocio (:method)', ['amount' => $amount, 'method' => PaymentTexts::method((string) $l->payment_method)])
                : (string) __(':amount en :provider (pago :payment)', ['amount' => $amount, 'provider' => PaymentTexts::provider($l->provider), 'payment' => (string) $l->provider_payment_id]);
        }, RefundPolicy::due($appointment));

        return Arr::join($parts, ', ', ' '.__('y').' ');
    }

    /**
     * El pago de alguien cuyos datos se borraron, antes o después de pagar: no hay cita que darle, hay que devolverlo. También el que llegó
     * de más por una cotización que ya estaba pagada (0.92.0).
     *
     * @param  string|null  $part  si al cancelar se acordó devolver solo una parte de ese pago (0.85.0), cuánto; null: todo
     */
    public static function orphan(Workspace $ws, PaymentLink $link, ?string $part = null): void
    {
        $here = $link->provider === PaymentLink::MANUAL;
        $vars = [
            'amount' => OrderActions::money((string) ($here ? $link->paid_amount : $link->received_amount ?? $link->paid_amount), $link->currency), 'method' => PaymentTexts::method((string) $link->payment_method),
            'provider' => PaymentTexts::provider($link->provider), 'payment' => (string) $link->provider_payment_id, 'part' => OrderActions::money((string) $part, $link->currency),
        ];
        $all = $part === null || (float) $part >= (float) $link->paid_amount;
        DeliverTeamNotice::for($ws, new TeamNotice(
            kind: 'appointment.unplaced', group: 'appointments', title: __('Hay un pago por devolver de alguien que borraron'),
            body: match (true) {
                $link->sales_quote_id !== null => __('Pagó :amount por una cotización que ya estaba pagada y sus datos se borraron. Devuélvelo en :provider: pago :payment.', $vars),
                $here && $all => __('Pagó :amount en el negocio (:method) por una cita y sus datos se borraron. Devuélveselo.', $vars),
                $here => __('Pagó :amount en el negocio (:method) por una cita y sus datos se borraron. Devuélvele :part.', $vars),
                $all => __('Pagó :amount por una cita y sus datos se borraron. Devuélvelo en :provider: pago :payment.', $vars),
                default => __('Pagó :amount por una cita y sus datos se borraron. Devuélvele :part en :provider: pago :payment.', $vars),
            },
            path: $link->sales_quote_id !== null ? 'cobros?estado=review' : 'agenda', dedupe: 'pyl:'.$link->id.':orphan', userIds: array_values(array_filter([$link->created_by], fn ($id) => is_string($id) && $id !== '')),
        ));
    }
}
