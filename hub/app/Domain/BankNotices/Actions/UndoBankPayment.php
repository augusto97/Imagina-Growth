<?php

declare(strict_types=1);

namespace App\Domain\BankNotices\Actions;

use App\Domain\BankNotices\Matching\ExpectedPayment;
use App\Domain\BankNotices\Models\BankPayment;
use App\Domain\BankNotices\Support\AutoConfirm;
use App\Domain\BankNotices\Support\BankPaymentRefused;
use App\Domain\Bookings\Balance\RecordBalancePayment;
use App\Domain\Bookings\Exceptions\BookingBusy;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Payments\Actions\RecordLeadPayment;
use App\Domain\Payments\Actions\ReversePaymentLink;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Soltar un pago que se confirmó donde no era (0.96.0): lo que la app anotó se deshace; lo que ya quedó hecho en otra parte no, y se dice cuál es
 * (`stays`). El pago vuelve a quedar por confirmar.
 */
final class UndoBankPayment
{
    /** Horas en las que cualquiera que lo ve lo deshace; después, solo quien administra los cobros. */
    public const HOURS = 24;

    public function __construct(
        private readonly RecordLeadPayment $leads,
        private readonly RecordBalancePayment $balances,
        private readonly ReversePaymentLink $links,
        private readonly RecordAuditLog $audit,
    ) {}

    /**
     * Lo que no vuelve atrás: el pedido sigue pagado en la tienda y la cita o el paquete siguen en pie. Null: se deshace todo.
     *
     * @return 'order'|'booking'|'package'|null
     */
    public static function stays(BankPayment $payment, ?PaymentLink $record): ?string
    {
        return match (true) {
            $payment->outcome !== BankPayment::PAID => null,
            $payment->target_kind === ExpectedPayment::ORDER => 'order',
            $payment->target_kind === ExpectedPayment::LINK && $record?->booking_id !== null => 'booking',
            $payment->target_kind === ExpectedPayment::LINK && $record?->package_purchase_id !== null => 'package',
            default => null,
        };
    }

    /**
     * @return array{stays: 'order'|'booking'|'package'|null, was_auto: bool}
     *
     * @throws BankPaymentRefused
     */
    public function handle(Workspace $workspace, BankPayment $payment, string $userId): array
    {
        try {
            return Cache::lock(ConfirmBankPayment::lock($payment), 120)->block(15, fn (): array => $this->undo($workspace, $payment, $userId));
        } catch (LockTimeoutException|BookingBusy) {
            throw new BankPaymentRefused('busy', __('Alguien del equipo está con este pago en este momento.'));
        }
    }

    /** @return array{stays: 'order'|'booking'|'package'|null, was_auto: bool} */
    private function undo(Workspace $workspace, BankPayment $payment, string $userId): array
    {
        $payment->refresh();
        if ($payment->state !== BankPayment::CONFIRMED) {
            throw new BankPaymentRefused('undone', __('Este pago ya se había soltado.'));
        }
        $record = $payment->record_id !== null ? PaymentLink::query()->where('workspace_id', $workspace->id)->find($payment->record_id) : null;
        $stays = self::stays($payment, $record);
        if ($stays === null && $payment->outcome === BankPayment::PAID && $record !== null && $record->status === 'paid') {
            $this->reverse($workspace, $payment, $record, $userId);
        }
        $clear = $payment->was_clear;
        $was = ['target' => $payment->target_kind, 'outcome' => $payment->outcome, 'auto' => $payment->auto, 'stays' => $stays];
        $chat = $payment->conversation_id !== null ? Conversation::query()->where('workspace_id', $workspace->id)->find($payment->conversation_id) : null;
        if ($payment->outcome === BankPayment::PAID && $payment->target_kind === ExpectedPayment::LINK && $stays === null) {
            // Las otras partes de ese enlace tampoco son de ahí: ya no hay enlace que las espere.
            BankPayment::query()->where('workspace_id', $workspace->id)->where('state', BankPayment::CONFIRMED)->where('outcome', BankPayment::PART)
                ->where('target_kind', ExpectedPayment::LINK)->where('target_id', $payment->target_id)->get()->each(fn (BankPayment $p) => self::release($p, $userId));
        }
        self::release($payment, $userId);
        $this->audit->handle('bank_payment.undone', $payment, ['payment' => $payment->publicId(), 'amount' => $payment->amount, 'currency' => $payment->currency] + $was, $workspace->id, null, $userId);
        if ($clear) {
            AutoConfirm::corrected($workspace, $payment, true);
        }
        if ($chat !== null) {
            ConversationEvent::record($workspace->id, $chat->id, BankPayment::EVENT, $userId, ['status' => 'undone', 'amount' => (string) $payment->amount, 'currency' => (string) $payment->currency]);
            event(new InboxUpdated($workspace->id, $chat->publicId(), 'payment', $chat->assignee_id));
        }

        return ['stays' => $stays, 'was_auto' => (bool) $was['auto']];
    }

    private function reverse(Workspace $workspace, BankPayment $payment, PaymentLink $record, string $userId): void
    {
        try {
            if ($payment->target_kind === ExpectedPayment::BALANCE) {
                $this->balances->undo($workspace, Appointment::query()->where('workspace_id', $workspace->id)->findOrFail($payment->target_id), $record, $userId);
            } elseif ($payment->target_kind === ExpectedPayment::LINK) {
                $this->links->undo($record);
            } else {
                $this->leads->undo($record, $userId);
            }
        } catch (ValidationException|InvalidArgumentException $e) {
            // Lo deshicieron desde la venta o la cita: aquí solo falta soltarlo.
            if ($record->refresh()->status === 'paid') {
                throw new BankPaymentRefused('invalid', $e->getMessage(), 422);
            }
        }
    }

    private static function release(BankPayment $payment, string $userId): void
    {
        $payment->forceFill(['state' => BankPayment::OPEN, 'target_kind' => null, 'target_id' => null, 'target_label' => null, 'record_id' => null, 'outcome' => null, 'contact_id' => null, 'conversation_id' => null,
            'was_clear' => false, 'auto' => false, 'resolved_by' => null, 'resolved_at' => null, 'undone_by' => $userId, 'undone_at' => now()])->save();
    }
}
