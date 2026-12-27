<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Http;

use App\Domain\Bookings\Exceptions\BookingBusy;
use App\Domain\Bookings\Holds\HoldNotifier;
use App\Domain\Bookings\Holds\HoldPresenter;
use App\Domain\Bookings\Holds\PlacePaidHold;
use App\Domain\Bookings\Holds\RefundAppointment;
use App\Domain\Bookings\Holds\RefundPaidBooking;
use App\Domain\Bookings\Holds\ReleaseHold;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingHold;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Models\BookingStaff;
use App\Domain\Bookings\Support\SlotTaken;
use App\Domain\Contacts\Http\ContactAccess;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\WebChat\Verify\ChatIdentity;
use App\Domain\Payments\Actions\ReversePaymentLink;
use App\Domain\Payments\Models\PaymentLink;
use App\Support\Money\Decimal;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Las horas apartadas y las devoluciones en el panel (0.79.0, docs/diseno/acciones-chat-citas-pago.md §11): reenviar el
 * enlace, soltar la hora, ponerle hora a un pago que no la tiene y «Ya la devolví». Ninguna pide el módulo del plan: lo
 * pagado se atiende aunque el plan haya cambiado.
 */
final class BookingHoldController
{
    public function __construct(private readonly CurrentWorkspace $current) {}

    /** POST bookings/holds/{hold}/resend — por el chat o, si no se puede, por correo */
    public function resend(string $hold, HoldNotifier $tell): JsonResponse
    {
        $model = $this->find($hold);
        $link = $model->payment_link_id !== null ? PaymentLink::query()->find($model->payment_link_id) : null;
        if (! $model->isLive() || $link === null || $link->status !== 'pending') {
            throw ValidationException::withMessages(['status' => __('Esa hora ya no espera un pago.')]);
        }
        // La apartó en la página y ahora está escribiendo: el enlace le llega donde está.
        if ($model->conversation_id === null && ($chat = self::openChat($model->contact_id)) !== null) {
            $model->forceFill(['conversation_id' => $chat->id])->save();
        }
        $via = $tell->held($this->current->get(), $model, $link, again: true);
        if ($via === null) {
            throw ValidationException::withMessages(['status' => __('No pudimos mandárselo por el chat ni por correo. Copia el enlace y envíaselo tú.')]);
        }

        return response()->json(['hold' => HoldPresenter::one($model), 'sent_via' => $via]);
    }

    /** POST bookings/holds/{hold}/release */
    public function release(Request $request, string $hold, ReleaseHold $release): JsonResponse
    {
        $model = $this->find($hold);
        try {
            $model = $release->handle($model, 'team', self::userId($request));
        } catch (BookingBusy $e) {
            throw ValidationException::withMessages(['status' => $e->getMessage()]);
        }
        if (! in_array($model->status, ['released', 'expired'], true)) {
            throw ValidationException::withMessages(['status' => __('Esa hora ya se pagó.')]);
        }

        return response()->json(['hold' => HoldPresenter::one($model)]);
    }

    /** POST bookings/holds/{hold}/place {start, staff_id?, other_time?} — la cita con el pago que ya hizo */
    public function place(Request $request, string $hold, PlacePaidHold $place): JsonResponse
    {
        $model = $this->find($hold);
        $data = $request->validate(['start' => ['required', 'date'], 'staff_id' => ['nullable', 'string', 'max:40'], 'other_time' => ['sometimes', 'boolean']]);
        $staff = isset($data['staff_id']) ? (BookingStaff::findByPublicId((string) $data['staff_id'])->id ?? abort(404)) : null;
        try {
            $appointment = $place->handle($this->current->get(), $model, CarbonImmutable::parse((string) $data['start']), $staff, team: true,
                otherTime: (bool) ($data['other_time'] ?? false), userId: self::userId($request));
        } catch (SlotTaken|BookingBusy $e) {
            throw ValidationException::withMessages(['start' => $e->getMessage()]);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['status' => $e->getMessage()]);
        }

        return response()->json(BookingController::appointment($appointment, Contact::query()->find($appointment->contact_id), BookingService::query()->find($appointment->service_id)), 201);
    }

    /** POST bookings/holds/{hold}/refunded — «Ya la devolví» de un pago que se quedó sin hora */
    public function refundedHold(Request $request, string $hold, ReversePaymentLink $reverse): JsonResponse
    {
        Gate::authorize('ws.manageServices');
        $model = $this->find($hold);
        if ($model->status !== 'unplaced') {
            throw ValidationException::withMessages(['status' => __('Ese pago ya tiene su cita o ya se devolvió.')]);
        }
        $this->refund($request, $model->payment_link_id, $reverse);

        return response()->json(['hold' => HoldPresenter::one($model->refresh())]);
    }

    /**
     * POST bookings/appointments/{appointment}/refunded {amount?, expected?, keep?} — «Ya la devolví» de una cita que no se va a atender.
     * `amount` (0.85.0) es cuánto le devolvió; sin él, todo lo que queda. `expected`, lo que quedaba cuando la persona la abrió
     * (`returnable.left`): si cambió desde entonces no se guarda nada. Con `keep` no le devuelve más y el negocio se queda con lo que queda.
     */
    public function refundedAppointment(Request $request, string $appointment, RefundAppointment $refund): JsonResponse
    {
        Gate::authorize('ws.manageServices');
        $model = Appointment::findByPublicId($appointment) ?? abort(404);
        $this->guard($model->contact_id);
        $needed = __('Escribe cuánto le devolviste: un valor mayor que cero.');
        $data = $request->validate([
            'amount' => ['sometimes', 'required', 'numeric', 'gt:0', 'max:999999999', 'prohibited_if_accepted:keep'],
            'expected' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:999999999'], 'keep' => ['sometimes', 'boolean'],
        ], ['amount' => $needed, 'amount.max' => __('Escribe un valor que no pase de lo que pagó.')]);
        $amount = isset($data['amount']) ? Decimal::of((string) $data['amount']) : null;
        if ($amount !== null && (float) $amount <= 0) {
            throw ValidationException::withMessages(['amount' => $needed]); // menos de un centavo
        }
        try {
            $refund->handle($this->current->get(), $model, $amount, isset($data['expected']) ? Decimal::of((string) $data['expected']) : null,
                (bool) ($data['keep'] ?? false), (string) self::userId($request));
        } catch (BookingBusy|InvalidArgumentException $e) {
            throw ValidationException::withMessages(['status' => $e->getMessage()]);
        }

        return response()->json(BookingController::appointment($model, Contact::query()->find($model->contact_id), BookingService::query()->find($model->service_id)));
    }

    /**
     * El chat donde la persona escribió en las últimas 24 horas: ahí se le puede mandar el enlace. El de la web y los de correo no: quien
     * escribe ahí pudo poner el correo de otra persona, y al correo de su ficha le llega aparte.
     */
    public static function openChat(string $contactId): ?Conversation
    {
        return Conversation::query()->where('contact_id', $contactId)->where('last_inbound_at', '>=', now()->subDay())
            ->whereNotIn('channel_account_id', ChannelAccount::query()->select('id')->whereIn('channel', array_column(ChatIdentity::UNSURE, 'value')))->orderByDesc('last_inbound_at')->first();
    }

    /** El pago de una hora que se quedó sin cita deja de contar como venta y la agenda queda al día en la misma respuesta. */
    private function refund(Request $request, ?string $linkId, ReversePaymentLink $reverse): void
    {
        $link = $linkId !== null ? PaymentLink::query()->find($linkId) : null;
        if ($link === null) {
            throw ValidationException::withMessages(['status' => __('No encontramos ese pago.')]);
        }
        $reverse->byTeam($link, (string) self::userId($request));
        try {
            RefundPaidBooking::dispatchSync($link->workspace_id, $link->id, self::userId($request));
        } catch (BookingBusy $e) {
            throw ValidationException::withMessages(['status' => $e->getMessage()]);
        }
    }

    private function find(string $hold): BookingHold
    {
        Gate::authorize('ws.useLeads');
        $model = BookingHold::findByPublicId($hold) ?? abort(404);
        $this->guard($model->contact_id);

        return $model;
    }

    /** Quien no ve todos los contactos solo toca lo de las personas que ve, igual que en la agenda. */
    private function guard(string $contactId): void
    {
        if (! Gate::allows('ws.viewAllContacts')) {
            $visible = Contact::query()->whereKey($contactId);
            ContactAccess::scope($visible);
            abort_unless($visible->exists(), 404);
        }
    }

    private static function userId(Request $request): ?string
    {
        $id = $request->user()?->getAuthIdentifier();

        return is_string($id) ? $id : null;
    }
}
