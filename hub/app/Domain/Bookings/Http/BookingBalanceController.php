<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Http;

use App\Domain\Bookings\Balance\BalancePresenter;
use App\Domain\Bookings\Balance\ChargeBalance;
use App\Domain\Bookings\Balance\RecordBalancePayment;
use App\Domain\Bookings\Balance\WaiveBalance;
use App\Domain\Bookings\Exceptions\BookingBusy;
use App\Domain\Bookings\Exceptions\PaymentLinkFailed;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Contacts\Http\ContactAccess;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Payments\Actions\RemindPaymentLink;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Payments\Support\ChargeByChat;
use App\Domain\Payments\Support\PaymentLinks;
use App\Domain\Payments\Support\PaymentTexts;
use App\Support\Tenancy\CurrentWorkspace;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Lo que falta por cobrar de una cita que se reservó con un anticipo (0.82.0, docs/diseno/anticipos-citas.md §4 y §7): «Cobrar lo que
 * falta», «Ya lo pagó aquí», deshacerlo y «No cobrar lo que falta». Quien puede ver la cita y responder chats cobra; perdonar
 * lo que falta, y deshacer pasadas 24 horas, es de quien administra los servicios. Las cuatro responden la cita como en la lista
 * y su dinero en detalle (`balance`).
 */
final class BookingBalanceController
{
    public function __construct(private readonly CurrentWorkspace $current) {}

    /** POST bookings/appointments/{appointment}/balance-link {send?, client_id?} — el enlace vigente o uno nuevo; con `send`, por su chat */
    public function link(Request $request, string $appointment, ChargeBalance $charge, ChargeByChat $chat): JsonResponse
    {
        $model = $this->find($appointment);
        $data = $request->validate(['send' => ['sometimes', 'boolean'], 'client_id' => ['required_if_accepted:send', 'nullable', 'uuid']]);
        $userId = self::userId($request);
        $link = $this->guarded(fn (): PaymentLink => $charge->handle($this->current->get(), $model, $userId));
        $body = $this->body($model) + ['link' => PaymentLinks::present($link)];
        if (! (bool) ($data['send'] ?? false)) {
            return response()->json($body, $link->wasRecentlyCreated ? 201 : 200);
        }
        $contact = Contact::query()->find($model->contact_id);
        $conversation = $contact !== null ? $chat->visibleChat($contact) : null;
        if ($conversation === null) {
            return response()->json($body + ['reason' => RemindPaymentLink::NO_CHAT, 'message' => __('No tiene un chat que puedas abrir: escríbele por otro medio y pásale el enlace.')], 422);
        }
        if ($link->conversation_id === null) {
            $link->forceFill(['conversation_id' => $conversation->id])->save();
        }
        [$sent, $status] = $chat->send($conversation, $link, (string) $data['client_id'], $userId);

        return response()->json($sent + $body, $status);
    }

    /** POST bookings/appointments/{appointment}/balance-paid {amount, method, note?, client_id?} — «Ya lo pagó aquí», todo o una parte */
    public function paid(Request $request, string $appointment, RecordBalancePayment $record): JsonResponse
    {
        $model = $this->find($appointment);
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'gt:0', 'max:999999999'], 'method' => ['required', Rule::in(PaymentTexts::MANUAL_METHODS)],
            'note' => ['sometimes', 'nullable', 'string', 'max:255'], 'client_id' => ['sometimes', 'nullable', 'uuid'],
        ]);
        $link = $this->guarded(fn (): PaymentLink => $record->handle($this->current->get(), $model, (string) $data['amount'], (string) $data['method'],
            isset($data['note']) ? (string) $data['note'] : null, self::userId($request), isset($data['client_id']) ? (string) $data['client_id'] : null));

        return response()->json($this->body($model), $link->wasRecentlyCreated ? 201 : 200);
    }

    /** DELETE bookings/appointments/{appointment}/balance-paid/{link} — deshacer un «Ya lo pagó aquí» */
    public function undo(Request $request, string $appointment, string $link, RecordBalancePayment $record): JsonResponse
    {
        $model = $this->find($appointment);
        $payment = PaymentLink::findByPublicId($link);
        if ($payment === null || $payment->balance_for !== $model->id || $payment->provider !== PaymentLink::MANUAL) {
            abort(404);
        }
        if (! RecordBalancePayment::recent($payment)) {
            Gate::authorize('ws.manageServices');
        }
        $this->guarded(function () use ($record, $model, $payment, $request): void {
            $record->undo($this->current->get(), $model, $payment, self::userId($request));
        });

        return response()->json($this->body($model));
    }

    /** POST bookings/appointments/{appointment}/waive-balance {reason} — «No cobrar lo que falta» */
    public function waive(Request $request, string $appointment, WaiveBalance $waive): JsonResponse
    {
        Gate::authorize('ws.manageServices');
        $model = $this->find($appointment);
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']]);
        $this->guarded(fn (): string => $waive->handle($this->current->get(), $model, (string) $data['reason'], self::userId($request)));

        return response()->json($this->body($model));
    }

    /**
     * Lo que no se puede ahora, como un error que la pantalla muestra.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    private function guarded(Closure $work): mixed
    {
        try {
            return $work();
        } catch (BookingBusy|InvalidArgumentException|PaymentLinkFailed $e) {
            throw ValidationException::withMessages(['status' => $e->getMessage()]);
        }
    }

    /** @return array{appointment: array<string, mixed>, balance: array<string, mixed>|null} */
    private function body(Appointment $model): array
    {
        $model->refresh();

        return [
            'appointment' => BookingController::appointment($model, Contact::query()->find($model->contact_id), BookingService::query()->find($model->service_id)),
            'balance' => BalancePresenter::detail($model),
        ];
    }

    /** Quien no ve todos los contactos solo cobra lo de las personas que ve, igual que en la agenda. */
    private function find(string $appointment): Appointment
    {
        Gate::authorize('ws.useLeads');
        Gate::authorize('ws.useInbox');
        $model = Appointment::findByPublicId($appointment) ?? abort(404);
        $visible = Contact::query()->whereKey($model->contact_id);
        ContactAccess::scope($visible);
        abort_unless($visible->exists(), 404);

        return $model;
    }

    private static function userId(Request $request): string
    {
        return (string) $request->user()?->getAuthIdentifier();
    }
}
