<?php

declare(strict_types=1);

namespace App\Domain\Payments\Actions;

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\PackagePurchase;
use App\Domain\Commerce\Support\OrderActions;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Support\InboxAlerts;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Payments\Data\GatewayPayment;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Payments\Support\PaymentTexts;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadActivity;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use App\Support\Money\Decimal;
use App\Support\Tenancy\RedisKey;
use Illuminate\Support\Facades\Cache;

/**
 * Pagaron dos veces lo mismo (0.79.0, docs/diseno/acciones-chat-citas-pago.md §8.5): un enlace ya pagado recibió otro pago
 * aprobado, o una cita que ya estaba paga recibió el de otro enlace. No es otra venta: queda en la auditoría
 * (`payments.duplicate`) y el equipo recibe un aviso con el número del pago que tiene que devolver. Una vez por pago. La
 * devolución la hace una persona en la pasarela.
 *
 * También lo que llega de más del saldo de una cita (0.82.0, `BalanceBook`): ya no debía nada, debía menos o se canceló. Y el de una
 * cotización que ya estaba pagada (0.92.0, `QuoteMoney`).
 */
final class ReportDuplicatePayment
{
    public function __construct(private readonly RecordAuditLog $audit) {}

    /** Otro pago aprobado del mismo enlace. */
    public function forLink(PaymentLink $link, GatewayPayment $payment): void
    {
        $this->report($link, $payment->id, Decimal::of($payment->amount));
    }

    /** El pago de un enlace cuya cita ya se había pagado con otro. No es otra venta: si entraron casi a la vez, deja de contar. */
    public function forBooking(PaymentLink $link): void
    {
        if ($link->counts_in !== null) {
            $lead = $link->counts_in === 'lead' && $link->lead_id !== null ? Lead::query()->find($link->lead_id) : null;
            $link->forceFill(['counts_in' => null])->save();
            $paid = $lead !== null ? Decimal::of((string) PaymentLink::query()->where('lead_id', $lead->id)->where('status', 'paid')->where('counts_in', 'lead')->sum('paid_amount')) : '0';
            // Solo si el valor del lead era la suma de los dos: uno que puso el equipo no se toca.
            if ($lead !== null && (float) $lead->value_ws === (float) Decimal::add($paid, Decimal::of((string) $link->paid_amount))) {
                $lead->forceFill(['value_ws' => $paid])->save();
                LeadActivity::log($lead, 'value', 'system', ['value' => $paid]);
            }
        }
        $this->report($link, (string) $link->provider_payment_id, Decimal::of((string) ($link->paid_amount ?? $link->amount)));
    }

    /**
     * Pagó el saldo de una cita que ya no lo debía (0.82.0): lo que cuenta ya lo dejó `BalanceBook`; aquí solo se avisa.
     *
     * @param  string  $amount  lo que sobra: es lo que hay que devolver
     * @param  bool  $cancelled  la cita se canceló, no llegó o ya se le devolvió su pago
     */
    public function forBalance(PaymentLink $link, string $amount, bool $cancelled): void
    {
        $this->report($link, (string) $link->provider_payment_id, Decimal::of($amount), $cancelled ? 'balance_cancelled' : 'balance');
    }

    /** Pagó una cotización que ya no debía nada (0.92.0): `SettlePaymentLink` ya lo dejó sin contar. */
    public function forQuote(PaymentLink $link): void
    {
        $this->report($link, (string) $link->provider_payment_id, Decimal::of((string) ($link->paid_amount ?? $link->amount)));
    }

    /** @param 'duplicate'|'balance'|'balance_cancelled' $why */
    private function report(PaymentLink $link, string $paymentId, string $amount, string $why = 'duplicate'): void
    {
        $workspace = Workspace::query()->find($link->workspace_id);
        // Mercado Pago manda cada aviso dos veces, casi a la vez.
        if ($workspace === null || ! Cache::add(RedisKey::for($link->workspace_id, 'paylink:dup:'.$link->id.':'.sha1($paymentId)), 1, now()->addDays(30))) {
            return;
        }
        // Queda «por revisar» en «Cobros» hasta que se devuelva uno (0.81.0).
        $link->forceFill(['review_reason' => 'duplicate'])->save();
        $this->audit->handle('payments.duplicate', $link, [
            'link' => $link->publicId(), 'provider' => $link->provider, 'payment' => $paymentId, 'amount' => $amount, 'currency' => $link->currency,
        ] + ($why !== 'duplicate' ? ['why' => $why] : []), $link->workspace_id);

        $conversation = $link->conversation_id !== null ? Conversation::query()->find($link->conversation_id) : null;
        $targets = InboxAlerts::targets($workspace, $conversation?->assignee_id, $conversation?->getAttribute('team_id'));
        $name = $link->contact_id !== null ? Contact::query()->find($link->contact_id)?->displayName() : null;
        $vars = ['concept' => $link->concept, 'amount' => OrderActions::money($amount, $link->currency), 'provider' => PaymentTexts::provider($link->provider), 'payment' => $paymentId];
        DeliverTeamNotice::for($workspace, new TeamNotice(
            kind: 'payment.duplicate', group: 'conversations',
            title: match (true) {
                $why === 'balance_cancelled' => $name !== null && $name !== '' ? __(':name pagó el saldo de una cita que no va', ['name' => $name]) : __('Pagaron el saldo de una cita que no va'),
                $why === 'balance' => $name !== null && $name !== '' ? __(':name pagó de más', ['name' => $name]) : __('Pagaron de más'),
                default => $name !== null && $name !== '' ? __(':name pagó dos veces', ['name' => $name]) : __('Pagaron dos veces lo mismo'),
            },
            body: match ($why) {
                'balance_cancelled' => __('Llegó un pago de «:concept», pero esa cita ya no está en pie. Devuélvele :amount en :provider: pago :payment.', $vars),
                'balance' => __('Llegó un pago de «:concept» y ya no debía tanto. Devuélvele :amount en :provider: pago :payment.', $vars),
                default => __('Pagó dos veces «:concept» (:amount). Devuélvele uno en :provider: pago :payment.', $vars),
            },
            path: match (true) {
                $conversation !== null => 'bandeja/'.$conversation->publicId(),
                $link->balance_for !== null => 'agenda?cita='.PrefixedId::encode(Appointment::ID_PREFIX, $link->balance_for),
                $link->package_purchase_id !== null => 'agenda?paquete='.PrefixedId::encode(PackagePurchase::ID_PREFIX, $link->package_purchase_id),
                $link->sales_quote_id !== null => 'cobros?estado=review', // ahí se marca devuelto (0.92.0)
                default => $link->booking_id !== null ? 'agenda' : 'bandeja',
            },
            dedupe: 'pyl:'.$link->id.':dup:'.sha1($paymentId), subjectType: $conversation !== null ? 'conversation' : ($link->contact_id !== null ? 'contact' : null),
            subjectId: $conversation !== null ? $conversation->id : $link->contact_id,
            userIds: array_values(array_unique(array_filter([...$targets, $link->created_by], fn ($id) => is_string($id) && $id !== ''))), contactId: $link->contact_id,
        ));
    }
}
