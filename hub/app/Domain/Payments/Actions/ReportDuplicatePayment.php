<?php

declare(strict_types=1);

namespace App\Domain\Payments\Actions;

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
use App\Support\Money\Decimal;
use App\Support\Tenancy\RedisKey;
use Illuminate\Support\Facades\Cache;

/**
 * Pagaron dos veces lo mismo (0.79.0, docs/diseno/acciones-chat-citas-pago.md §8.5): un enlace ya pagado recibió otro pago
 * aprobado, o una cita que ya estaba paga recibió el de otro enlace. No es otra venta: queda en la auditoría
 * (`payments.duplicate`) y el equipo recibe un aviso con el número del pago que tiene que devolver. Una vez por pago. La
 * devolución la hace una persona en la pasarela.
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

    private function report(PaymentLink $link, string $paymentId, string $amount): void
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
        ], $link->workspace_id);

        $conversation = $link->conversation_id !== null ? Conversation::query()->find($link->conversation_id) : null;
        $targets = InboxAlerts::targets($workspace, $conversation?->assignee_id, $conversation?->getAttribute('team_id'));
        $name = $link->contact_id !== null ? Contact::query()->find($link->contact_id)?->displayName() : null;
        DeliverTeamNotice::for($workspace, new TeamNotice(
            kind: 'payment.duplicate', group: 'conversations',
            title: $name !== null && $name !== '' ? __(':name pagó dos veces', ['name' => $name]) : __('Pagaron dos veces lo mismo'),
            body: __('Pagó dos veces «:concept» (:amount). Devuélvele uno en :provider: pago :payment.', [
                'concept' => $link->concept, 'amount' => OrderActions::money($amount, $link->currency), 'provider' => PaymentTexts::provider($link->provider), 'payment' => $paymentId,
            ]),
            path: $conversation !== null ? 'bandeja/'.$conversation->publicId() : ($link->booking_id !== null ? 'agenda' : 'bandeja'),
            dedupe: 'pyl:'.$link->id.':dup:'.sha1($paymentId), subjectType: $conversation !== null ? 'conversation' : ($link->contact_id !== null ? 'contact' : null),
            subjectId: $conversation !== null ? $conversation->id : $link->contact_id,
            userIds: array_values(array_unique(array_filter([...$targets, $link->created_by], fn ($id) => is_string($id) && $id !== ''))), contactId: $link->contact_id,
        ));
    }
}
