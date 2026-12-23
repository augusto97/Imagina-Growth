<?php

declare(strict_types=1);

namespace App\Domain\Payments\Actions;

use App\Domain\Commerce\Support\OrderActions;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Inbox\Support\ChatPreview;
use App\Domain\Inbox\Support\InboxAlerts;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Payments\Data\GatewayPayment;
use App\Domain\Payments\Jobs\TellShortPayment;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Payments\Support\PaymentTexts;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\Decimal;
use App\Support\Tenancy\RedisKey;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Llegó un pago por menos de lo que se cobraba (0.81.0; desde la 0.67.0 solo quedaba en la auditoría). El enlace **no** se da
 * por pagado: queda «por revisar» en «Cobros» con lo que ha entrado (`received_amount`), el chat dice cuánto llegó y de
 * cuánto, y se le avisa a quien creó el enlace y a quien atiende a la persona. Al cliente no se le escribe nada. Una vez por
 * pago; si después entra lo que faltaba, `SettlePaymentLink` lo da por pagado.
 */
final class ReportShortPayment
{
    public const WAIT_MINUTES = 3;

    public function __construct(private readonly RecordAuditLog $audit) {}

    /** @param string $total lo aprobado hasta ahora para ese enlace, sumando sus partes */
    public function handle(PaymentLink $link, GatewayPayment $payment, string $total): void
    {
        $workspace = Workspace::query()->find($link->workspace_id);
        // Dura más de lo que se buscan sus pagos (un enlace de 30 días y uno más, `CheckPaymentLinksCommand`): uno ya revisado no vuelve.
        if ($workspace === null || $link->status === 'paid' || ! Cache::add(RedisKey::for($link->workspace_id, 'paylink:short:'.$link->id.':'.sha1($payment->id)), 1, now()->addDays(35))) {
            return;
        }
        $link->forceFill(['received_amount' => $total, 'review_reason' => 'short'])->save();
        $this->audit->handle('payments.amount_mismatch', $link, [
            'provider' => $link->provider, 'amount' => Decimal::of((string) $link->amount), 'paid' => $total, 'currency' => $link->currency,
        ], $link->workspace_id);
        Log::warning('igr.payments.amount_mismatch', ['workspace' => $link->workspace_id, 'link' => $link->id, 'provider' => $link->provider]);
        // El aviso espera un momento: con dos medios de pago, la otra parte llega enseguida y no faltaba nada.
        TellShortPayment::dispatch($link->workspace_id, $link->id, $payment->id, $total)->delay(now()->addMinutes(self::WAIT_MINUTES))->afterCommit();
    }

    /** El chat y el aviso al equipo, si pasado el momento sigue faltando lo mismo (otra parte trae su propio aviso). */
    public function tell(Workspace $workspace, PaymentLink $link, string $paymentId, string $total): void
    {
        if ($link->status === 'paid' || $link->review_reason !== 'short' || Decimal::of((string) $link->received_amount) !== Decimal::of($total)) {
            return;
        }
        $conversation = $link->conversation_id !== null ? Conversation::query()->find($link->conversation_id) : null;
        if ($conversation !== null) {
            ConversationEvent::record($conversation->workspace_id, $conversation->id, 'payment_link', 'contact', [
                'link' => $link->publicId(), 'status' => 'short', 'amount' => $total, 'expected' => Decimal::of((string) $link->amount), 'currency' => $link->currency,
                'kind' => $link->kind, 'provider' => PaymentTexts::provider($link->provider), 'concept' => $link->concept,
            ]);
            event(new InboxUpdated($conversation->workspace_id, $conversation->publicId(), 'note', $conversation->assignee_id));
        }
        $owner = $link->lead_id !== null ? Lead::query()->whereKey($link->lead_id)->value('owner_id') : null;
        $targets = InboxAlerts::targets($workspace, $conversation !== null ? $conversation->assignee_id : (is_string($owner) ? $owner : null), $conversation?->getAttribute('team_id'));
        $contact = $link->contact_id !== null ? Contact::query()->find($link->contact_id) : null;
        $name = $conversation !== null ? ChatPreview::name($conversation) : (string) $contact?->displayName();
        $money = fn (string $v): string => OrderActions::money($v, $link->currency);
        $vars = ['name' => $name, 'paid' => $money($total), 'amount' => $money((string) $link->amount)];
        DeliverTeamNotice::for($workspace, new TeamNotice(
            kind: 'payment.short', group: 'conversations',
            title: $name !== '' ? __(':name pagó menos: :paid de :amount', $vars) : __('Llegó un pago por menos: :paid de :amount', $vars),
            body: __('Faltan :left de «:concept». Todavía no cuenta como pagado: cóbrale lo que falta o devuélvele en :provider.', [
                'left' => $money(self::missing($link)), 'concept' => $link->concept, 'provider' => PaymentTexts::provider($link->provider),
            ]),
            path: $conversation !== null ? 'bandeja/'.$conversation->publicId() : 'cobros?estado=review',
            dedupe: 'pyl:'.$link->id.':short:'.sha1($paymentId), subjectType: $conversation !== null ? 'conversation' : ($link->contact_id !== null ? 'contact' : null),
            subjectId: $conversation !== null ? $conversation->id : $link->contact_id,
            userIds: array_values(array_unique(array_filter([...$targets, $link->created_by], fn ($id) => is_string($id) && $id !== ''))), contactId: $link->contact_id,
        ));
    }

    /** Lo que falta de un enlace al que le llegó una parte. */
    public static function missing(PaymentLink $link): string
    {
        $left = (float) $link->amount - (float) ($link->received_amount ?? 0);

        return Decimal::of(max(0.0, $left));
    }
}
