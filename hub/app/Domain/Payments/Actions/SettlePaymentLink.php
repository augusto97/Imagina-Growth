<?php

declare(strict_types=1);

namespace App\Domain\Payments\Actions;

use App\Domain\Bookings\Balance\BalanceBook;
use App\Domain\Bookings\Balance\BalanceNotifier;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\PackagePurchase;
use App\Domain\Commerce\Support\OrderActions;
use App\Domain\Commerce\Support\OrderChat;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Inbox\Support\ChatPreview;
use App\Domain\Inbox\Support\InboxAlerts;
use App\Domain\Measurement\AdChats\ChatConversions;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Payments\Data\GatewayPayment;
use App\Domain\Payments\Events\PaymentLinkSettled;
use App\Domain\Payments\Jobs\CancelLinkAtGateway;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Payments\Support\PaymentLinkEvents;
use App\Domain\Payments\Support\PaymentTexts;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\SalesQuotes\Notices\QuoteCopy;
use App\Domain\SalesQuotes\Notices\QuoteTeamNotice;
use App\Domain\SalesQuotes\Support\QuoteMoney;
use App\Domain\SalesQuotes\Support\QuotePath;
use App\Domain\Services\Leads\Actions\ChangeLeadStage;
use App\Domain\Services\Leads\Brief\UpdateLeadBrief;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadActivity;
use App\Domain\Services\Leads\Support\HandWonLead;
use App\Domain\Services\Leads\Support\LeadEvents;
use App\Domain\Services\Leads\Support\PastSale;
use App\Domain\Services\Leads\Support\Pipelines;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use App\Support\Money\Decimal;
use App\Support\Tenancy\RedisKey;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Un enlace de cobro quedó pagado (0.51.0): la pasarela lo confirmó y el hub lo volvió a consultar con la llave del negocio
 * (`GatewayPayment`, nunca lo que dice el aviso solo). Una sola vez por enlace:
 *
 * - El enlace queda `paid` con el monto, el medio y la fecha que dio la pasarela.
 * - El lead (el del enlace o, si no tenía, el abierto de esa persona) pasa a la primera etapa ganada de su embudo con lo
 *   pagado por sus enlaces como valor (si ya tenía un valor mayor, se queda ese); un lead ya ganado solo sube su valor.
 *   Así un anticipo y el saldo suman en el mismo lead (`counts_in = lead`): en las ventas cuenta cada pago en su fecha (0.85.0,
 *   `won_by_payment`), salvo que el equipo ya lo hubiera ganado a mano, que cuenta con su valor. Sin lead abierto, el que el equipo ya había
 *   ganado a mano por esa venta (`HandWonLead`, 0.76.0). Sin lead, o si el lead lo ganó un pedido,
 *   el cobro cuenta solo en las ventas desde conversaciones (`counts_in = charge`, `MoneyGenerated`). Si el lead había salido de
 *   ganado, este pago es otra venta y la anterior queda en su fecha (`PastSale`, 0.84.0).
 * - El chat recibe una nota interna y el evento `payment_link`; el cliente, un «Recibimos tu pago» (de servicio: si la
 *   ventana de 24 horas está cerrada, no sale); el equipo, el aviso `payment.received`.
 * - `$total` (0.69.9): lo aprobado sumando las partes de una compra con dos medios de pago (`ApplyGatewayPayment`).
 * - Un cobro que cuenta solo (`counts_in = charge`) de quien llegó por un anuncio de clic a WhatsApp se le avisa a Meta
 *   (`ChatConversions`, 0.75.0); el que gana un lead ya sale con ese lead (`SendLeadConversion`).
 * - Un enlace de una persona borrada (`contact_id` null, `DeleteContactData`) se registra igual, sin buscarle lead.
 * - El de una cita (0.79.0, `booking_id`) solo cuenta en el lead que nació de ella: no busca otro. El cliente y el equipo no
 *   reciben estos mensajes: la agenda manda uno solo con el pago y la cita (`PaymentLinkSettled`). Si esa cita ya se había
 *   pagado con otro enlace, no cuenta como otra venta.
 * - El del saldo de una cita (0.82.0, `balance_for`) sigue a su anticipo: suma en el mismo lead o cuenta aparte igual que él, y
 *   no le manda otra compra a Meta. Al cliente se le dice cuánto pagó y si queda algo (`BalanceNotifier`). Si esa cita ya no debe nada (o se canceló), no cuenta: hay que devolverlo. Lo que baja
 *   del saldo lo decide la agenda (`BalanceBook`). Lo que se registra en el negocio (`provider = manual`, también «Anotar un pago» de un
 *   lead desde la 0.85.0) entra por aquí mismo, sin mensajes: quien lo registró está con el cliente y ya quedó en la auditoría.
 * - El de un paquete de sesiones (0.83.0, `package_purchase_id`) es una venta como cualquier otra, completa y una sola vez: las citas
 *   que se hagan con él no suman. El mensaje al cliente lo manda la agenda cuando lo activa (`ApplyPackagePayment`). Uno que el equipo
 *   registra con una fecha de antes (`registeredLate`) no gana el lead abierto de hoy ni sale a automatizaciones o a Meta.
 * - El de una cotización (0.92.0, `sales_quote_id`) es una venta como cualquier otra. Uno que llega cuando ya no debía nada no cuenta: es un
 *   pago repetido y hay que devolverlo (`QuoteMoney::owes`).
 */
final class SettlePaymentLink
{
    public function __construct(
        private readonly ChangeLeadStage $stage,
        private readonly OrderChat $chat,
        private readonly RecordAuditLog $audit,
        private readonly ChatConversions $chats,
        private readonly BalanceNotifier $balance,
        private readonly ReportDuplicatePayment $duplicate,
    ) {}

    /**
     * El enlace se pagó por transferencia y el banco lo avisó (0.96.0, `ConfirmBankPayment`): es la misma venta que por la pasarela. Al equipo no
     * se le avisa y al cliente solo le escribe quien lo confirma, si quiere; el enlace se cierra en la pasarela para que no se pague otra vez.
     *
     * @param  string|null  $userId  quién lo confirmó; null si se confirmó solo
     */
    public function byBank(PaymentLink $link, string $paymentId, string $amount, CarbonImmutable $paidAt, ?string $userId): bool
    {
        $done = $this->handle($link, new GatewayPayment($paymentId, 'approved', $amount, $link->currency, null, $paidAt), null, PaymentLink::BANK, $userId);
        if ($done) {
            CancelLinkAtGateway::for($link->workspace_id, $link->id);
        }

        return $done;
    }

    /**
     * @param  string|null  $provider  si no entró por la pasarela del enlace
     * @return bool si lo marcó pagado ahora (false: ya estaba pagado o cancelado, o el pago no está aprobado)
     */
    public function handle(PaymentLink $link, GatewayPayment $payment, ?string $total = null, ?string $provider = null, ?string $userId = null): bool
    {
        if (! $payment->approved()) {
            return false;
        }
        $workspace = Workspace::query()->find($link->workspace_id);
        if ($workspace === null) {
            return false;
        }

        $settled = Cache::lock(RedisKey::for($link->workspace_id, 'paylink:'.$link->id), 30)->block(10, function () use ($link, $payment, $workspace, $total, $provider): bool {
            $link->refresh();
            if ($link->status === 'paid') {
                return false;
            }

            return DB::transaction(function () use ($link, $payment, $workspace, $total, $provider): bool {
                $link->forceFill([
                    'status' => 'paid', 'provider' => $provider ?? $link->provider,
                    // En UTC (0.76.0): la pasarela la da con su propia zona y se guardaba con esas horas de menos.
                    'paid_at' => ($payment->paidAt ?? now()->toImmutable())->utc(),
                    'paid_amount' => Decimal::of($total ?? $payment->amount),
                    'provider_payment_id' => mb_substr($payment->id, 0, 64),
                    'payment_method' => $payment->method !== null ? mb_substr($payment->method, 0, 40) : null,
                    // Llegó lo que faltaba (0.81.0): ya no hay nada que revisar.
                    'received_amount' => null, 'review_reason' => null,
                ]);
                $owes = ($link->balance_for === null || BalanceBook::owes($link->balance_for)) && ($link->sales_quote_id === null || QuoteMoney::owes($link->sales_quote_id, $link));
                $lead = $this->leadFor($link);
                if ($lead !== null && $link->balance_for === null) {
                    PastSale::startOver($lead, (string) $link->paid_amount); // si había salido de ganado, este pago es otra venta (0.84.0)
                }
                $link->lead_id = $lead !== null ? $lead->id : $link->lead_id;
                $link->counts_in = match (true) {
                    self::alreadyPaid($link), ! $owes => null,
                    $lead !== null && $lead->won_order_id === null => 'lead',
                    default => 'charge',
                };
                $link->review_reason = $owes ? null : 'duplicate';
                $link->save();
                if ($link->counts_in === 'lead' && $lead !== null) {
                    $this->win($workspace, $lead, $link);
                }

                return true;
            });
        });
        if (! $settled) {
            return false;
        }

        // Primero la agenda: si algo de lo que sigue falla, la cita ya quedó en camino.
        $manual = $link->provider === PaymentLink::MANUAL;
        PaymentLinkSettled::dispatch($link->workspace_id, $link->id, $link->booking_id, $manual ? null : $link->balance_for, $manual ? null : $link->package_purchase_id,
            $link->sales_quote_id);
        if (! $manual) {
            $this->tell($workspace, $link);
            $this->audit->handle('payments.link_paid', $link, [
                'link' => $link->publicId(), 'provider' => $link->provider, 'kind' => $link->kind, 'amount' => (string) $link->paid_amount,
                'currency' => $link->currency, 'counts_in' => $link->counts_in,
            ], $link->workspace_id, null, $userId);
        }
        if ($link->registeredLate()) {
            return true;
        }
        // «Cobro pagado» para las automatizaciones y los grupos (0.80.0).
        rescue(fn () => PaymentLinkEvents::paid($workspace, $link));
        // El pago ya quedó registrado: un problema con el aviso a Meta no puede hacerlo ver como fallido.
        rescue(fn () => $this->reportCharge($workspace, $link));

        return true;
    }

    private function reportCharge(Workspace $workspace, PaymentLink $link): void
    {
        $contact = $link->counts_in === 'charge' && $link->balance_for === null && $link->contact_id !== null ? Contact::query()->find($link->contact_id) : null;
        if ($contact !== null) {
            $this->chats->sale($workspace, $contact, 'order.paid', LeadEvents::eventId($workspace->id, 'charge:'.$link->id),
                ($link->paid_at ?? now())->getTimestamp(), (string) $link->paid_amount, $link->currency, $link->publicId(), 'charge:'.$link->id);
        }
    }

    /** El lead del enlace (si sigue vivo), el abierto de esa persona o el que ya se ganó a mano (ninguno si la persona se borró). */
    private function leadFor(PaymentLink $link): ?Lead
    {
        if ($link->balance_for !== null) {
            return BalanceBook::leadOf($link->balance_for);
        }
        $lead = $link->lead_id !== null ? Lead::query()->find($link->lead_id) : null;

        if ($lead !== null || $link->contact_id === null || $link->booking_id !== null) {
            return $lead;
        }

        return ($link->registeredLate() ? null : UpdateLeadBrief::openLead($link->contact_id))
            ?? HandWonLead::for($link->contact_id, $link->paid_at ?? now(), (string) $link->paid_amount, $link->kind === 'deposit' ? 'deposit' : 'payment');
    }

    /** Es de una cita que ya se pagó con otro enlace: hay que devolverlo, no es otra venta (0.79.0). */
    private static function alreadyPaid(PaymentLink $link): bool
    {
        return $link->booking_id !== null && Appointment::query()->whereKey($link->booking_id)->where('payment_link_id', '!=', $link->id)->exists();
    }

    /** Gana el lead con lo pagado por sus enlaces (o su valor, si es mayor). */
    private function win(Workspace $workspace, Lead $lead, PaymentLink $link): void
    {
        $paid = Decimal::of((string) PaymentLink::query()->where('lead_id', $lead->id)->where('status', 'paid')->where('counts_in', 'lead')->sum('paid_amount'));
        $value = (float) ($lead->value_ws ?? 0) > (float) $paid ? (string) $lead->value_ws : $paid;
        $pipeline = Pipelines::for($lead);
        $current = $pipeline->stage($lead->stage);
        $to = ($current['kind'] ?? null) === 'won' ? $lead->stage : Pipelines::firstOfKind($pipeline, 'won');
        if ($to === null) {
            return;
        }
        // El equipo lo ganó sin decir de cuánto: esa venta no había sumado nada, y desde aquí cuenta lo que paga (0.85.0).
        if ($lead->won_at !== null && (float) ($lead->value_ws ?? 0) <= 0) {
            $lead->won_by_payment = true;
        }
        $byHand = RecordLeadPayment::is($link);
        // Quién lo anotó, si fue a mano (0.85.0).
        $actor = $byHand && $link->created_by !== null ? $link->created_by : 'system';
        if ($to === $lead->stage) {
            // Ya estaba ganado: el pago queda en su historia, que antes solo decía el primero (0.85.0).
            LeadActivity::log($lead, 'payment', $actor, array_filter([
                'amount' => (string) $link->paid_amount, 'method' => $link->payment_method !== null ? PaymentTexts::method($link->payment_method) : null, 'concept' => $byHand ? null : $link->concept,
            ]));
        }
        // El concepto del anticipo de una cita ya dice «Anticipo · …» (0.82.0).
        $why = match (true) {
            $byHand => __('Pagó :amount (:method)', ['amount' => OrderActions::money((string) $link->paid_amount, $link->currency), 'method' => PaymentTexts::method((string) $link->payment_method)]),
            $link->kind === 'deposit' && $link->booking_id === null => __('Pagó el anticipo «:concept»', ['concept' => $link->concept]),
            default => __('Pagó «:concept»', ['concept' => $link->concept]),
        };
        $this->stage->handle($workspace, $lead, $to, 'system', $actor, $value, null, null, $why);
    }

    /** La línea en el chat, «Recibimos tu pago» al cliente y el aviso al equipo. */
    private function tell(Workspace $workspace, PaymentLink $link): void
    {
        $amount = OrderActions::money((string) $link->paid_amount, $link->currency);
        $conversation = $link->conversation_id !== null ? Conversation::query()->find($link->conversation_id) : null;
        $bank = $link->provider === PaymentLink::BANK;
        $provider = $bank ? (string) __('una transferencia') : PaymentTexts::provider($link->provider);
        if ($conversation !== null) {
            // La línea en el chat (InboxQuery): «El cliente pagó $150.000 por Diseño del logo con Mercado Pago (PSE)».
            ConversationEvent::record($conversation->workspace_id, $conversation->id, 'payment_link', 'contact', array_filter([
                'link' => $link->publicId(), 'status' => 'paid', 'amount' => (string) $link->paid_amount, 'currency' => $link->currency,
                'kind' => $link->kind, 'provider' => $provider, 'concept' => $link->concept,
                'method' => $link->payment_method !== null ? PaymentTexts::method($link->payment_method) : null,
            ], fn ($v) => $v !== null && $v !== ''));
        }
        if ($link->booking_id !== null || $bank) {
            if ($conversation !== null) {
                event(new InboxUpdated($conversation->workspace_id, $conversation->publicId(), 'note', $conversation->assignee_id));
            }

            return;
        }
        if ($link->balance_for !== null && $link->counts_in === null) {
            return; // no debía nada: el aviso de devolverlo lo manda la agenda (0.82.0)
        }
        if ($link->sales_quote_id !== null && $link->counts_in === null) {
            $this->duplicate->forQuote($link); // ya estaba pagada: al cliente no se le da las gracias por pagar dos veces (0.92.0)

            return;
        }
        $quote = $link->sales_quote_id !== null ? SalesQuote::query()->find($link->sales_quote_id) : null;
        if ($link->balance_for !== null) {
            $this->balance->paid($workspace, $link, $conversation); // cuánto pagó y si queda algo: por el chat o por correo (0.82.0)
        } elseif ($conversation !== null && $quote !== null) {
            $this->chat->say($conversation, QuoteCopy::paid($workspace, $quote, $link), null, 'pyl:'.$link->id.':paid', 'auto'); // con su cotización (0.92.0)
        } elseif ($conversation !== null && $link->package_purchase_id === null) {
            $this->chat->say($conversation, match ($link->kind) {
                'deposit' => __('¡Recibimos tu anticipo de :amount por :concept! Gracias, seguimos con lo tuyo.', ['amount' => $amount, 'concept' => $link->concept]),
                default => __('¡Recibimos tu pago de :amount por :concept! Gracias.', ['amount' => $amount, 'concept' => $link->concept]),
            },
                null, 'pyl:'.$link->id.':paid', 'auto');
        }
        if ($conversation !== null) {
            event(new InboxUpdated($conversation->workspace_id, $conversation->publicId(), 'note', $conversation->assignee_id));
        }

        $contact = $link->contact_id !== null ? Contact::query()->find($link->contact_id) : null;
        if ($contact !== null && ! ContactRelationship::alerts($contact->relationship)) {
            return;
        }
        $owner = $link->lead_id !== null ? Lead::query()->whereKey($link->lead_id)->value('owner_id') : null;
        $targets = $conversation !== null
            ? InboxAlerts::targets($workspace, $conversation->assignee_id, $conversation->getAttribute('team_id'))
            : InboxAlerts::targets($workspace, is_string($owner) ? $owner : null);
        if ($quote !== null) {
            $targets = QuoteTeamNotice::people($workspace, $quote, $conversation); // quien la mandó y quien atiende el chat (0.92.0)
        }
        $targets = array_values(array_unique(array_filter([...$targets, $link->created_by], fn ($id) => is_string($id) && $id !== '')));
        if ($targets === []) {
            return;
        }
        $who = $conversation !== null ? ChatPreview::name($conversation) : ($contact?->displayName() ?? '');
        DeliverTeamNotice::for($workspace, new TeamNotice(
            kind: 'payment.received', group: 'conversations',
            title: match (true) {
                $who === '' => $link->kind === 'deposit' ? __('Pagaron un anticipo de :amount', ['amount' => $amount]) : __('Pagaron :amount', ['amount' => $amount]),
                $link->kind === 'deposit' => __(':name pagó un anticipo de :amount', ['name' => $who, 'amount' => $amount]),
                default => __(':name pagó :amount', ['name' => $who, 'amount' => $amount]),
            },
            body: __('«:concept»: :provider aprobó el pago.', ['concept' => $link->concept, 'provider' => $provider]),
            path: $conversation !== null ? 'bandeja/'.$conversation->publicId() : match (true) {
                $quote !== null => QuotePath::panel($quote),
                $link->lead_id !== null => 'leads?lead='.Lead::query()->find($link->lead_id)?->publicId(),
                $link->balance_for !== null => 'agenda?cita='.PrefixedId::encode(Appointment::ID_PREFIX, $link->balance_for),
                $link->package_purchase_id !== null => 'agenda?paquete='.PrefixedId::encode(PackagePurchase::ID_PREFIX, $link->package_purchase_id),
                default => 'bandeja',
            },
            dedupe: 'pyl:'.$link->id.':paid', subjectType: $conversation !== null ? 'conversation' : ($link->contact_id !== null ? 'contact' : null), subjectId: $conversation !== null ? $conversation->id : $link->contact_id,
            userIds: $targets, contactId: $link->contact_id,
        ));
    }
}
