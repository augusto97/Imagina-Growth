<?php

declare(strict_types=1);

namespace App\Domain\Payments\Actions;

use App\Domain\Bookings\Models\PackagePurchase;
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
use App\Domain\Payments\Events\PaymentLinkReversed;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Payments\Support\PaymentTexts;
use App\Domain\Services\Leads\Actions\ChangeLeadStage;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadActivity;
use App\Domain\Services\Leads\Models\LeadPipeline;
use App\Domain\Services\Leads\Support\Pipelines;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use App\Support\Money\Decimal;
use App\Support\Tenancy\RedisKey;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Un enlace pagado cuyo pago se devolvió (0.69.9): reembolso o contracargo de Mercado Pago, o transacción anulada de Wompi
 * (`GatewayPayment::reversed`). Lo decide `ApplyGatewayPayment` (lo que sigue aprobado ya no cubre el enlace) y se hace una
 * sola vez, con el mismo candado de `SettlePaymentLink`:
 *
 * - El enlace queda `refunded`, con lo que se había pagado (monto, medio y fecha) para la historia. Deja de contar en
 *   «Dinero generado» (`MoneyGenerated` solo cuenta los `paid`).
 * - Si el cobro contaba en el lead (`counts_in = lead`) y el valor del lead era lo pagado (no uno mayor que puso el
 *   equipo): con otros enlaces pagados, el valor baja a lo que sigue pagado; sin ninguno, el lead vuelve a la etapa abierta
 *   de antes (o a la primera) y deja de ser una venta. Un lead que ganó un pedido o que ya no está ganado no se toca.
 * - El chat recibe el evento `payment_link` con `status = refunded` (al cliente no se le escribe) y el equipo, el aviso
 *   `payment.refunded`. Auditoría `payments.link_refunded` con el motivo de la pasarela.
 * - Si era de una cita (0.79.0), `PaymentLinkReversed` se lo dice a la agenda. `byTeam` es «Ya la devolví»: el equipo la
 *   devolvió en la pasarela y el aviso no llegó.
 * - El saldo de una cita (0.82.0) vuelve a quedar por cobrar (`BalanceBook`): la cita no se cancela. `undo` deshace un pago en el
 *   negocio que se registró mal: no se devolvió nada, así que queda `cancelled` y nadie recibe un aviso.
 * - De un paquete de sesiones (0.83.0) se puede devolver solo lo que no usó (`part`): sigue pagado por lo que se quedó el negocio, así
 *   todas las cifras bajan en lo que se devolvió y nada más.
 */
final class ReversePaymentLink
{
    public function __construct(private readonly ChangeLeadStage $stage, private readonly RecordAuditLog $audit) {}

    /** @return bool si lo deshizo ahora (false: no estaba pagado) */
    public function handle(PaymentLink $link, GatewayPayment $payment): bool
    {
        return $this->reverse($link, self::reason($payment), null);
    }

    /** «Ya la devolví» (0.79.0): deja de contar como venta igual que si lo hubiera avisado la pasarela. */
    public function byTeam(PaymentLink $link, string $userId): bool
    {
        return $this->reverse($link, 'team', $userId);
    }

    /**
     * El equipo devolvió una parte (0.83.0, `RefundPackage`): `paid_amount` baja a lo que se quedó el negocio, que es lo que suman las
     * ventas, y el lead que ganó este cobro baja igual.
     *
     * @return bool si lo hizo ahora (false: ya no estaba pagado o esa parte es todo, que es `byTeam`)
     */
    public function part(PaymentLink $link, string $amount, string $userId): bool
    {
        $workspace = Workspace::query()->find($link->workspace_id);
        $amount = Decimal::of($amount);
        if ($workspace === null || (float) $amount <= 0) {
            return false;
        }
        $done = $this->locked($link, function () use ($workspace, $link, $amount): bool {
            $before = Decimal::of((string) $link->paid_amount);
            if ((float) $amount >= (float) $before) {
                return false;
            }
            $link->forceFill(['paid_amount' => Decimal::sub($before, $amount)])->save();
            $lead = $this->leadOf($link);
            if ($lead !== null) {
                $this->undoLead($workspace, $lead, $link, $amount);
            }

            return true;
        });
        if (! $done) {
            return false;
        }
        $this->line($link, $amount);
        $this->audit->handle('payments.link_refunded', $link, ['link' => $link->publicId(), 'provider' => $link->provider, 'kind' => $link->kind, 'amount' => $amount,
            'currency' => $link->currency, 'counts_in' => $link->counts_in, 'reason' => 'team', 'kept' => (string) $link->paid_amount], $link->workspace_id, null, $userId);

        return true;
    }

    /** Un pago en el negocio que se registró mal (0.82.0). Quien llama pone al día el saldo y lo deja en la auditoría. */
    public function undo(PaymentLink $link): bool
    {
        $workspace = $link->provider === PaymentLink::MANUAL ? Workspace::query()->find($link->workspace_id) : null;

        return $workspace !== null && $this->take($workspace, $link, 'cancelled')[0];
    }

    /** @param 'refunded'|'charged_back'|'voided'|'team' $reason */
    private function reverse(PaymentLink $link, string $reason, ?string $userId): bool
    {
        $workspace = Workspace::query()->find($link->workspace_id);
        if ($workspace === null) {
            return false;
        }
        [$reversed, $reopened] = $this->take($workspace, $link, 'refunded');
        if (! $reversed) {
            return false;
        }

        PaymentLinkReversed::dispatch($link->workspace_id, $link->id, $link->booking_id, $userId, $link->balance_for, $link->package_purchase_id);
        $this->tell($workspace, $link, $reason, $reopened);
        $this->audit->handle('payments.link_refunded', $link, [
            'link' => $link->publicId(), 'provider' => $link->provider, 'kind' => $link->kind, 'amount' => (string) $link->paid_amount,
            'currency' => $link->currency, 'counts_in' => $link->counts_in, 'reason' => $reason,
            'lead_reopened' => $reopened !== null,
        ], $link->workspace_id, null, $userId);

        return true;
    }

    /**
     * Deja de estar pagado y de contar en su lead, una sola vez.
     *
     * @param  'refunded'|'cancelled'  $status
     * @return array{0: bool, 1: string|null} si lo hizo ahora y la etapa abierta a la que volvió el lead
     */
    private function take(Workspace $workspace, PaymentLink $link, string $status): array
    {
        $reopened = null;
        $done = $this->locked($link, function () use ($link, $workspace, $status, &$reopened): bool {
            $link->forceFill(['status' => $status, 'review_reason' => null])->save();
            $lead = $this->leadOf($link);
            if ($lead !== null) {
                $reopened = $this->undoLead($workspace, $lead, $link, Decimal::of((string) ($link->paid_amount ?? $link->amount)));
            }

            return true;
        });

        return [$done, $reopened];
    }

    /**
     * Con el cobro todavía pagado y su fila bloqueada: quien devuelve un paquete (0.83.0) ya trae su propia transacción, y el aviso de la
     * pasarela que llega a la vez espera a que termine.
     *
     * @param  Closure(): bool  $work
     */
    private function locked(PaymentLink $link, Closure $work): bool
    {
        return Cache::lock(RedisKey::for($link->workspace_id, 'paylink:'.$link->id), 30)->block(10, fn (): bool => DB::transaction(function () use ($link, $work): bool {
            $row = PaymentLink::query()->lockForUpdate()->find($link->id);
            if ($row === null) {
                return false;
            }
            $link->setRawAttributes($row->getAttributes(), true); // lo último que se guardó, no lo que veía la transacción

            return $link->status === 'paid' && $work();
        })) === true;
    }

    /** El lead en el que cuenta este cobro. */
    private function leadOf(PaymentLink $link): ?Lead
    {
        return $link->counts_in === 'lead' && $link->lead_id !== null ? Lead::query()->find($link->lead_id) : null;
    }

    /**
     * Lo que dijo la pasarela, para la auditoría y el aviso.
     *
     * @return 'refunded'|'charged_back'|'voided'
     */
    public static function reason(GatewayPayment $payment): string
    {
        return match (strtolower((string) $payment->providerStatus)) {
            'charged_back' => 'charged_back',
            'voided' => 'voided',
            default => 'refunded',
        };
    }

    /**
     * El lead que ganó o subió con este cobro, del que se devolvió `$back`. @return string|null la etapa abierta a la que volvió (null si sigue ganado
     * o no se tocó).
     */
    private function undoLead(Workspace $workspace, Lead $lead, PaymentLink $link, string $back): ?string
    {
        if ($lead->won_at === null || $lead->won_order_id !== null) {
            return null;
        }
        $left = Decimal::of((string) PaymentLink::query()->where('lead_id', $lead->id)->where('status', 'paid')->where('counts_in', 'lead')->sum('paid_amount'));
        $before = Decimal::add($left, $back);
        // El valor lo puso el equipo (mayor que lo pagado): se queda como está.
        if ((float) Decimal::of((string) ($lead->value_ws ?? '0')) > (float) Decimal::add($before, ApplyGatewayPayment::TOLERANCE)) {
            return null;
        }
        if ((float) $left > 0) {
            $lead->value_ws = $left;
            $lead->save();
            LeadActivity::log($lead, 'value', 'system', ['value' => $left]);

            return null;
        }
        $pipeline = Pipelines::for($lead);
        $to = self::stageBefore($lead, $pipeline) ?? Pipelines::firstOpen($pipeline);
        $this->stage->handle($workspace, $lead, $to, 'system', 'system', null, null, null,
            (string) __('Devolvieron el pago «:concept»', ['concept' => $link->concept]));

        return $to;
    }

    /** La etapa abierta de la que venía el lead cuando lo ganaron (null si no hay o ya no es abierta). */
    private static function stageBefore(Lead $lead, LeadPipeline $pipeline): ?string
    {
        $last = LeadActivity::query()->where('lead_id', $lead->id)->where('kind', 'stage')->orderByDesc('id')->first();
        $from = is_array($last?->data) ? ($last->data['from'] ?? null) : null;

        return is_string($from) && $pipeline->stage($from) !== null && $pipeline->kindOf($from) === 'open' ? $from : null;
    }

    /** La línea en el chat por donde se cobró: cuánto se devolvió. */
    private function line(PaymentLink $link, string $amount): ?Conversation
    {
        $conversation = $link->conversation_id !== null ? Conversation::query()->find($link->conversation_id) : null;
        if ($conversation !== null) {
            ConversationEvent::record($conversation->workspace_id, $conversation->id, 'payment_link', 'system', [
                'link' => $link->publicId(), 'status' => 'refunded', 'amount' => $amount, 'currency' => $link->currency,
                'kind' => $link->kind, 'provider' => PaymentTexts::provider($link->provider), 'concept' => $link->concept,
            ]);
            event(new InboxUpdated($conversation->workspace_id, $conversation->publicId(), 'note', $conversation->assignee_id));
        }

        return $conversation;
    }

    /** La línea en el chat y el aviso al equipo (al cliente no se le escribe nada). */
    private function tell(Workspace $workspace, PaymentLink $link, string $reason, ?string $reopened): void
    {
        $amount = OrderActions::money((string) ($link->paid_amount ?? $link->amount), $link->currency);
        $provider = PaymentTexts::provider($link->provider);
        $conversation = $this->line($link, (string) ($link->paid_amount ?? $link->amount));

        $lead = $link->lead_id !== null ? Lead::query()->find($link->lead_id) : null;
        $owner = $lead?->owner_id;
        $targets = $conversation !== null
            ? InboxAlerts::targets($workspace, $conversation->assignee_id, $conversation->getAttribute('team_id'))
            : InboxAlerts::targets($workspace, is_string($owner) ? $owner : null);
        $targets = array_values(array_unique(array_filter([...$targets, $link->created_by], fn ($id) => is_string($id) && $id !== '')));
        // Si lo marcó el equipo ya lo sabe.
        if ($targets === [] || $reason === 'team') {
            return;
        }
        $why = match ($reason) {
            'charged_back' => (string) __('el cliente desconoció el cobro con su banco (contracargo)'),
            'voided' => (string) __('se anuló la transacción'),
            default => (string) __('se le devolvió el dinero al cliente'),
        };
        $stage = $reopened !== null && $lead !== null ? (Pipelines::for($lead)->stage($reopened)['label'] ?? $reopened) : null;
        $who = $conversation !== null ? ChatPreview::name($conversation) : (string) Contact::query()->find($link->contact_id)?->displayName();
        DeliverTeamNotice::for($workspace, new TeamNotice(
            kind: 'payment.refunded', group: 'conversations',
            title: (string) ($who !== '' ? __('Devolvieron el pago de :name por :amount', ['name' => $who, 'amount' => $amount]) : __('Devolvieron un pago de :amount', ['amount' => $amount])),
            body: (string) ($stage !== null
                ? __('«:concept»: en :provider :why. Ya no cuenta como venta y el lead volvió a «:stage».', ['concept' => $link->concept, 'provider' => $provider, 'why' => $why, 'stage' => $stage])
                : __('«:concept»: en :provider :why. Ya no cuenta como venta.', ['concept' => $link->concept, 'provider' => $provider, 'why' => $why])),
            path: match (true) {
                $conversation !== null => 'bandeja/'.$conversation->publicId(),
                $link->package_purchase_id !== null => 'agenda?paquete='.PrefixedId::encode(PackagePurchase::ID_PREFIX, $link->package_purchase_id),
                default => $lead !== null ? 'leads?lead='.$lead->publicId() : null,
            },
            dedupe: 'pyl:'.$link->id.':refunded', subjectType: $conversation !== null ? 'conversation' : ($link->contact_id !== null ? 'contact' : null),
            subjectId: $conversation !== null ? $conversation->id : $link->contact_id,
            userIds: $targets, contactId: $link->contact_id,
        ));
    }
}
