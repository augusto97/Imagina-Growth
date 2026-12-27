<?php

declare(strict_types=1);

namespace App\Domain\Payments\Actions;

use App\Domain\Bookings\Balance\ApplyBalancePayment;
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
use App\Domain\Services\Leads\Support\PastSale;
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
 * - Si el cobro contaba en el lead (`counts_in = lead`) y no queda ninguno pagado, el lead vuelve a la etapa abierta de antes (o
 *   a la primera) y deja de ser una venta. Si quedan otros, sigue ganado, y si su valor era lo pagado (no uno mayor que puso el
 *   equipo) baja a lo que sigue pagado. El que ganó el equipo a mano con un valor mayor no se toca (0.85.0: antes tampoco el que
 *   ganó este pago, y seguía contando completo). Uno que ganó un pedido o que ya no está ganado, tampoco.
 * - El chat recibe el evento `payment_link` con `status = refunded` (al cliente no se le escribe) y el equipo, el aviso
 *   `payment.refunded`. Auditoría `payments.link_refunded` con el motivo de la pasarela.
 * - Si era de una cita (0.79.0), `PaymentLinkReversed` se lo dice a la agenda. `byTeam` es «Ya la devolví»: el equipo la
 *   devolvió en la pasarela y el aviso no llegó.
 * - El saldo de una cita (0.82.0) vuelve a quedar por cobrar (`BalanceBook`): la cita no se cancela. `undo` deshace un pago en el
 *   negocio que se registró mal: no se devolvió nada, así que queda `cancelled` y nadie recibe un aviso.
 * - Se puede devolver solo una parte: de un paquete de sesiones, lo que no usó (0.83.0, `part`, lo anota el equipo) o la que devolvieron
 *   en la pasarela (0.84.0, `partly`). El enlace sigue pagado por lo que se quedó el negocio (`paid_amount`), con lo devuelto en
 *   `refunded_amount`: todas las cifras bajan en eso y nada más. La misma devolución anotada por el equipo y avisada por la pasarela
 *   cuenta una vez. Si después se devuelve el resto, el enlace queda como los demás, con todo lo que había pagado.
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
        $amount = Decimal::of($amount);

        return $this->lower($link, fn (): ?array => (float) $amount > 0 && (float) $amount < (float) $link->paid_amount ? [$amount, $amount] : null, 'team', $userId);
    }

    /**
     * La pasarela dice que de ese enlace siguen cobrados `$left` (0.84.0). Lo que ya se sabía, porque el equipo lo anotó o el aviso está
     * repetido, no se descuenta otra vez. Lo que llegó de más por el saldo de una cita es lo primero que sale: no contaba.
     *
     * @return bool si bajó ahora
     */
    public function partly(PaymentLink $link, string $left, GatewayPayment $payment): bool
    {
        return $this->lower($link, function () use ($link, $left): ?array {
            $counted = $link->counted();
            $extra = $link->received_amount !== null ? Decimal::sub(Decimal::of($link->received_amount), $counted) : '0.00';
            $gone = Decimal::sub(Decimal::add(Decimal::of($link->paid_amount), $extra), $left);
            if ((float) $gone <= 0) {
                return null;
            }
            $ofExtra = (float) $gone < (float) $extra ? $gone : $extra;
            if ((float) $ofExtra > 0) {
                $rest = Decimal::sub($extra, $ofExtra);
                $link->forceFill((float) $rest > 0 ? ['received_amount' => Decimal::add($counted, $rest)] : ['received_amount' => null, 'review_reason' => null]);
            }

            return [$gone, Decimal::sub($gone, $ofExtra)];
        }, self::reason($payment), null);
    }

    /**
     * Baja lo cobrado de un enlace que sigue pagado y lo dice.
     *
     * @param  Closure(): (array{0: string, 1: string}|null)  $how  con el enlace ya releído: lo que salió y cuánto de eso contaba como venta; null: nada nuevo
     * @param  'refunded'|'charged_back'|'voided'|'team'  $reason
     */
    private function lower(PaymentLink $link, Closure $how, string $reason, ?string $userId): bool
    {
        $workspace = Workspace::query()->find($link->workspace_id);
        if ($workspace === null) {
            return false;
        }
        [$gone, $sale] = ['0.00', '0.00'];
        $done = $this->locked($link, function () use ($workspace, $link, $how, &$gone, &$sale): bool {
            $amounts = $how();
            if ($amounts === null) {
                return false;
            }
            [$gone, $sale] = $amounts;
            if ((float) $sale > 0) {
                $link->forceFill(['paid_amount' => Decimal::sub(Decimal::of($link->paid_amount), $sale), 'refunded_amount' => Decimal::add(Decimal::of($link->refunded_amount ?? '0'), $sale)]);
            }
            $link->save();
            $lead = (float) $sale > 0 ? $this->leadOf($link) : null;
            if ($lead !== null) {
                $this->undoLead($workspace, $lead, $link, $sale);
            }

            return true;
        });
        if (! $done) {
            return false;
        }
        $appointment = $link->booking_id ?? $link->balance_for;
        if ($appointment !== null) {
            ApplyBalancePayment::dispatch($link->workspace_id, $appointment)->afterCommit(); // la cita vuelve a hacer su cuenta
        }
        // Si solo salió lo que sobraba o no contaba, es lo que el aviso de antes pedía: queda en el chat y en la auditoría.
        $this->tell($workspace, $link, (float) $sale > 0 && $link->counts_in !== null ? $reason : 'team', null, $gone);
        $this->audit->handle('payments.link_refunded', $link, ['link' => $link->publicId(), 'provider' => $link->provider, 'kind' => $link->kind, 'amount' => $gone,
            'currency' => $link->currency, 'counts_in' => $link->counts_in, 'reason' => $reason, 'kept' => (string) $link->paid_amount], $link->workspace_id, null, $userId);

        return true;
    }

    /** Un pago en el negocio que se registró mal (0.82.0), o el del banco que se confirmó en el enlace equivocado (0.96.0). Quien llama pone al día el saldo y lo deja en la auditoría. */
    public function undo(PaymentLink $link): bool
    {
        $workspace = $link->outside() ? Workspace::query()->find($link->workspace_id) : null;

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
            $kept = Decimal::of((string) ($link->paid_amount ?? $link->amount));
            // Para la historia queda todo lo que pagó, también lo que ya se le había devuelto a medias (0.84.0).
            $link->forceFill(['status' => $status, 'review_reason' => null] + ($link->refunded_amount !== null ? ['paid_amount' => $link->counted(), 'refunded_amount' => null] : []))->save();
            $lead = $this->leadOf($link);
            if ($lead !== null) {
                $reopened = $this->undoLead($workspace, $lead, $link, $kept);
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
        $left = PastSale::paidByLinks($lead);
        // El valor lo puso el equipo (mayor que lo pagado): se queda como está, y si además lo ganó el equipo, sigue ganado.
        $typed = (float) ($lead->value_ws ?? 0) > (float) Decimal::add(Decimal::add($left ?? '0.00', $back), ApplyGatewayPayment::TOLERANCE);
        if ($left !== null || ($typed && ! $lead->won_by_payment)) {
            LeadActivity::log($lead, 'payment', 'system', ['back' => $back, 'undone' => $link->status === 'cancelled']); // sigue ganado: queda en su historia (0.85.0)
        }
        if ($typed && ($left !== null || ! $lead->won_by_payment)) {
            return null;
        }
        if ($left !== null) {
            $lead->value_ws = $left;
            $lead->save();
            LeadActivity::log($lead, 'value', 'system', ['value' => $left]);

            return null;
        }
        $pipeline = Pipelines::for($lead);
        $to = self::stageBefore($lead, $pipeline) ?? Pipelines::firstOpen($pipeline);
        $this->stage->handle($workspace, $lead, $to, 'system', 'system', null, null, null,
            (string) ($link->status === 'cancelled' ? __('Se deshizo el pago que se había anotado') : __('Devolvieron el pago «:concept»', ['concept' => $link->concept])));
        $lead->forceFill(['last_win' => null])->save(); // esa venta no existió: la próxima es otra (0.84.0)

        return $to;
    }

    /** La etapa abierta de la que venía el lead cuando lo ganaron (null si no hay o ya no es abierta). */
    private static function stageBefore(Lead $lead, LeadPipeline $pipeline): ?string
    {
        $last = LeadActivity::query()->where('lead_id', $lead->id)->where('kind', 'stage')->orderByDesc('id')->first();
        $from = is_array($last?->data) ? ($last->data['from'] ?? null) : null;

        return is_string($from) && $pipeline->stage($from) !== null && $pipeline->kindOf($from) === 'open' ? $from : null;
    }

    /** La línea en el chat por donde se cobró: cuánto se devolvió y, si fue una parte, cuánto queda. */
    private function line(PaymentLink $link, string $amount, ?string $left): ?Conversation
    {
        $conversation = $link->conversation_id !== null ? Conversation::query()->find($link->conversation_id) : null;
        if ($conversation !== null) {
            ConversationEvent::record($conversation->workspace_id, $conversation->id, 'payment_link', 'system', [
                'link' => $link->publicId(), 'status' => 'refunded', 'amount' => $amount, 'currency' => $link->currency,
                // La línea dice «en :provider»: lo que se pagó en persona se devuelve «en el negocio» (0.85.0).
                'kind' => $link->kind, 'provider' => $link->outside() ? __('el negocio') : PaymentTexts::provider($link->provider), 'concept' => $link->concept,
            ] + ($left !== null ? ['left' => $left] : []));
            event(new InboxUpdated($conversation->workspace_id, $conversation->publicId(), 'note', $conversation->assignee_id));
        }

        return $conversation;
    }

    /**
     * La línea en el chat y el aviso al equipo (al cliente no se le escribe nada).
     *
     * @param  string|null  $part  lo que se devolvió, si el enlace sigue pagado por el resto (0.84.0)
     */
    private function tell(Workspace $workspace, PaymentLink $link, string $reason, ?string $reopened, ?string $part = null): void
    {
        $back = $part ?? (string) ($link->paid_amount ?? $link->amount);
        $amount = OrderActions::money($back, $link->currency);
        $provider = PaymentTexts::provider($link->provider);
        $conversation = $this->line($link, $back, $part !== null ? Decimal::of($link->paid_amount) : null);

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
        $why = match (true) {
            $part !== null && $reason === 'refunded' => (string) __('se le devolvió una parte al cliente'),
            $reason === 'charged_back' => (string) __('el cliente desconoció el cobro con su banco (contracargo)'),
            $reason === 'voided' => (string) __('se anuló la transacción'),
            default => (string) __('se le devolvió el dinero al cliente'),
        };
        $kept = $part !== null ? OrderActions::money((string) $link->paid_amount, $link->currency) : null;
        $stage = $reopened !== null && $lead !== null ? (Pipelines::for($lead)->stage($reopened)['label'] ?? $reopened) : null;
        $who = $conversation !== null ? ChatPreview::name($conversation) : (string) Contact::query()->find($link->contact_id)?->displayName();
        DeliverTeamNotice::for($workspace, new TeamNotice(
            kind: 'payment.refunded', group: 'conversations',
            title: (string) match (true) {
                $kept !== null => $who !== '' ? __('Devolvieron :amount del pago de :name', ['name' => $who, 'amount' => $amount]) : __('Devolvieron :amount de un pago', ['amount' => $amount]),
                default => $who !== '' ? __('Devolvieron el pago de :name por :amount', ['name' => $who, 'amount' => $amount]) : __('Devolvieron un pago de :amount', ['amount' => $amount]),
            },
            body: (string) match (true) {
                $kept !== null => __('«:concept»: en :provider :why. Quedan cobrados :left, que es lo que cuenta como venta.', ['concept' => $link->concept, 'provider' => $provider, 'why' => $why, 'left' => $kept]),
                $stage !== null => __('«:concept»: en :provider :why. Ya no cuenta como venta y el lead volvió a «:stage».', ['concept' => $link->concept, 'provider' => $provider, 'why' => $why, 'stage' => $stage]),
                default => __('«:concept»: en :provider :why. Ya no cuenta como venta.', ['concept' => $link->concept, 'provider' => $provider, 'why' => $why]),
            },
            path: match (true) {
                $conversation !== null => 'bandeja/'.$conversation->publicId(),
                $link->package_purchase_id !== null => 'agenda?paquete='.PrefixedId::encode(PackagePurchase::ID_PREFIX, $link->package_purchase_id),
                default => $lead !== null ? 'leads?lead='.$lead->publicId() : null,
            },
            dedupe: 'pyl:'.$link->id.':refunded'.($part !== null ? ':'.$link->refunded_amount : ''), subjectType: $conversation !== null ? 'conversation' : ($link->contact_id !== null ? 'contact' : null),
            subjectId: $conversation !== null ? $conversation->id : $link->contact_id,
            userIds: $targets, contactId: $link->contact_id,
        ));
    }
}
