<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Balance;

use App\Domain\Bookings\Exceptions\BalanceNotPayable;
use App\Domain\Bookings\Exceptions\BookingBusy;
use App\Domain\Bookings\Exceptions\PaymentLinkFailed;
use App\Domain\Bookings\Holds\AgendaLock;
use App\Domain\Bookings\Holds\HoldTeamNotice;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Rules\BookingRules;
use App\Domain\Bookings\Support\BookingSettings;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Payments\Actions\CreatePaymentLink;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Payments\Support\PaymentTexts;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use Throwable;

/**
 * El enlace de lo que falta de una cita (0.82.0, docs/diseno/anticipos-citas.md §3 y §5.3): uno vigente por cita. Pedirlo otra vez
 * devuelve el mismo; si lo que falta cambió, cierra el anterior y crea otro. Lo usan el equipo («Cobrar lo que falta»), la
 * página de la cita y el agente. Va con el lead y el chat de su anticipo, y vuelve a la página de la cita.
 */
final class ChargeBalance
{
    public function __construct(
        private readonly BalanceBook $book,
        private readonly BookingRules $rules,
        private readonly CreatePaymentLink $create,
        private readonly RecordAuditLog $audit,
    ) {}

    /**
     * @param  string|null  $userId  quien lo cobra; null: lo pidió el cliente
     *
     * @throws BalanceNotPayable no debe nada, ya no va o hay un pago en camino
     * @throws PaymentLinkFailed la pasarela no lo creó; el mensaje es para el equipo
     * @throws BookingBusy
     */
    public function handle(Workspace $ws, Appointment $appointment, ?string $userId = null): PaymentLink
    {
        return AgendaLock::hold($appointment->id, function () use ($ws, $appointment, $userId): PaymentLink {
            $this->book->update($ws, $appointment);
            if (! BalanceBook::chargeable($appointment) || (float) $appointment->balance_due <= 0) {
                throw BalanceNotPayable::nothing();
            }
            $live = BalanceBook::live($appointment);
            if ($live?->processing_at !== null) {
                throw BalanceNotPayable::processing();
            }
            if ($live !== null) {
                return $live;
            }

            return $this->create($ws, $appointment, $userId);
        });
    }

    private function create(Workspace $ws, Appointment $appointment, ?string $userId): PaymentLink
    {
        $service = BookingService::query()->find($appointment->service_id);
        $contact = Contact::query()->find($appointment->contact_id) ?? throw BalanceNotPayable::nothing();
        $account = $service !== null ? $this->rules->account($service) : null;
        if ($account !== null && strtoupper($account->currency) !== strtoupper((string) $appointment->currency)) {
            throw new PaymentLinkFailed(__('Esta cita se cobró en :theirs y tu cuenta de :provider cobra en :ours. Regístralo con «Ya lo pagó aquí».', [
                'theirs' => (string) $appointment->currency, 'ours' => $account->currency, 'provider' => PaymentTexts::provider($account->provider),
            ]));
        }
        $deposit = BalanceBook::deposit($appointment);
        $conversation = $deposit?->conversation_id !== null ? Conversation::query()->find($deposit->conversation_id) : null;
        try {
            $link = $this->create->handle($contact, $conversation, BalanceBook::leadOf($appointment->id), [
                'concept' => __('Saldo · :service', ['service' => $service->name ?? __('Cita')]), 'amount' => $appointment->balance_due,
                'account_id' => $account?->publicId(), 'balance_for' => $appointment->id, 'lead' => false,
                'return_url' => BookingSettings::manageUrl($ws, (string) $appointment->manage_token),
            ], 'booking', $userId);
        } catch (Throwable $e) {
            if ($service !== null) {
                HoldTeamNotice::linkFailed($ws, $service, $e, $userId);
            }
            throw new PaymentLinkFailed(HoldTeamNotice::whyLinkFailed($e), previous: $e);
        }
        $this->audit->handle('appointment.balance_link', $appointment, ['link' => $link->publicId(), 'amount' => $appointment->balance_due, 'currency' => $appointment->currency], $ws->id, null, $userId);

        return $link;
    }
}
