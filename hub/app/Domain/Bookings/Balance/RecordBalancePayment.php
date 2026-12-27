<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Balance;

use App\Domain\Bookings\Exceptions\BalanceNotPayable;
use App\Domain\Bookings\Exceptions\BookingBusy;
use App\Domain\Bookings\Holds\AgendaLock;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Payments\Actions\ReversePaymentLink;
use App\Domain\Payments\Actions\SettlePaymentLink;
use App\Domain\Payments\Data\GatewayPayment;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Throwable;

/**
 * «Ya lo pagó aquí» (0.82.0, docs/diseno/anticipos-citas.md §4 y §5.3): lo que falta de una cita se pagó en el negocio, todo o una
 * parte. Es un cobro como los demás, ya pagado, sin pasarela (`provider = manual`): se cuenta, se lista y se exporta con las
 * reglas de siempre. Deshacerlo no devuelve dinero: corrige lo que se registró mal.
 */
final class RecordBalancePayment
{
    /** Horas en las que cualquiera que puede cobrarlo lo deshace; después, solo quien administra los servicios. */
    public const UNDO_HOURS = 24;

    public function __construct(
        private readonly BalanceBook $book,
        private readonly SettlePaymentLink $settle,
        private readonly ReversePaymentLink $reverse,
        private readonly RecordAuditLog $audit,
    ) {}

    /**
     * @param  string  $method  uno de `PaymentTexts::MANUAL_METHODS`
     * @param  string|null  $clientId  el del formulario: repetirlo (dos toques, la red que falla) no registra otro pago
     * @param  string|null  $userId  null si lo confirmó sola la app (0.96.0)
     * @param  CarbonImmutable|null  $paidAt  cuándo pagó, si se sabe (0.96.0: lo dice el banco); si no, ahora
     *
     * @throws BalanceNotPayable no debe nada
     * @throws ValidationException el valor pasa de lo que falta
     * @throws BookingBusy
     */
    public function handle(Workspace $ws, Appointment $appointment, string $amount, string $method, ?string $note, ?string $userId, ?string $clientId = null, ?CarbonImmutable $paidAt = null): PaymentLink
    {
        return AgendaLock::hold($appointment->id, function () use ($ws, $appointment, $amount, $method, $note, $userId, $clientId, $paidAt): PaymentLink {
            $this->book->update($ws, $appointment);
            $same = $clientId === null ? null : PaymentLink::query()->where('balance_for', $appointment->id)->where('provider', PaymentLink::MANUAL)->where('external_id', $clientId)->first();
            if ($same !== null) {
                return $same;
            }
            if (! BalanceBook::chargeable($appointment) || (float) $appointment->balance_due <= 0) {
                throw BalanceNotPayable::nothing();
            }
            $amount = Decimal::of($amount);
            if ((float) $amount <= 0 || (float) $amount > (float) $appointment->balance_due) {
                throw ValidationException::withMessages(['amount' => __('Escribe un valor mayor que cero y que no pase de lo que falta.')]);
            }
            $link = $this->register($ws, $appointment, $amount, $method, $note, $userId, $clientId, $paidAt);
            $this->book->update($ws, $appointment);
            $this->audit->handle('appointment.balance_paid', $appointment, [
                'link' => $link->publicId(), 'amount' => $amount, 'currency' => $appointment->currency, 'method' => $method, 'left' => $appointment->balance_due,
            ], $ws->id, null, $userId);

            return $link->refresh();
        });
    }

    /** ¿Todavía lo puede deshacer cualquiera que cobra? */
    public static function recent(PaymentLink $link): bool
    {
        return $link->created_at !== null && $link->created_at->gt(now()->subHours(self::UNDO_HOURS));
    }

    /**
     * @throws InvalidArgumentException ya se deshizo o la cita ya no lo permite
     * @throws BookingBusy
     */
    public function undo(Workspace $ws, Appointment $appointment, PaymentLink $link, string $userId): void
    {
        AgendaLock::hold($appointment->id, function () use ($ws, $appointment, $link, $userId): void {
            if ($link->balance_for !== $appointment->id || ! $this->reverse->undo($link)) {
                throw new InvalidArgumentException(__('Ese pago ya se deshizo.'));
            }
            $this->book->update($ws, $appointment);
            $this->book->finishRefund($ws, $appointment, $userId);
            $this->audit->handle('appointment.balance_undone', $appointment, [
                'link' => $link->publicId(), 'amount' => Decimal::of($link->paid_amount ?? $link->amount), 'currency' => $link->currency, 'left' => $appointment->balance_due,
            ], $ws->id, null, $userId);
        });
    }

    private function register(Workspace $ws, Appointment $appointment, string $amount, string $method, ?string $note, ?string $userId, ?string $clientId, ?CarbonImmutable $paidAt): PaymentLink
    {
        $deposit = BalanceBook::deposit($appointment);
        $service = BookingService::query()->whereKey($appointment->service_id)->value('name');
        $note = trim((string) $note);
        $link = PaymentLink::query()->create([
            'workspace_id' => $ws->id, 'provider' => PaymentLink::MANUAL, 'contact_id' => $appointment->contact_id, 'conversation_id' => $deposit?->conversation_id,
            'lead_id' => $deposit?->lead_id, 'kind' => PaymentLink::BALANCE, 'balance_for' => $appointment->id,
            'concept' => mb_substr((string) __('Saldo · :service', ['service' => is_string($service) ? $service : __('Cita')]), 0, 120),
            'amount' => $amount, 'currency' => (string) $appointment->currency, 'status' => 'pending', 'created_via' => 'booking', 'created_by' => $userId,
            'external_id' => $clientId, 'note' => $note !== '' ? mb_substr($note, 0, 255) : null,
            // Nunca espera un pago: si algo se corta aquí, vence en la siguiente revisión en vez de quedar «pendiente».
            'expires_at' => now(),
        ]);
        try {
            $this->settle->handle($link, new GatewayPayment('manual:'.$link->id, 'approved', $amount, $link->currency, $method, $paidAt ?? now()->toImmutable()));
        } catch (Throwable $e) {
            if ($link->refresh()->status !== 'paid') {
                $link->delete();
            }
            throw $e;
        }

        return $link;
    }
}
