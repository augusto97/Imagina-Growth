<?php

declare(strict_types=1);

namespace App\Domain\BankNotices\Matching;

use App\Domain\BankNotices\Models\BankPayment;
use App\Domain\Bookings\Balance\BalanceBook;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Commerce\Models\Order;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Support\ChatPayments;
use App\Domain\Inbox\Understanding\MediaUnderstanding;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\SalesQuotes\Support\QuoteMoney;
use App\Domain\Services\Leads\Models\Lead;
use App\Support\Ids\PrefixedId;
use App\Support\Money\Decimal;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * Lo que un negocio espera que le paguen (0.96.0): pedidos en espera o pendientes de todas sus tiendas, enlaces de cobro vivos, lo que falta de
 * una cita y las cotizaciones por pagar. Se lee una sola vez para todos los pagos que haya que cruzar.
 */
final readonly class ExpectedPayments
{
    /** Cuántos días atrás se busca un pedido o un enlace: una quincena y unos días. Mucha gente hace el pedido y lo paga cuando le pagan. */
    public const DAYS = 20;

    /** Un comprobante se manda el mismo día o al siguiente. */
    public const RECEIPT_DAYS = 3;

    private const LIMIT = 2000;

    /**
     * @param  list<ExpectedPayment>  $items
     * @param  array<string, string>  $names  cómo se llama cada persona
     * @param  array<string, list<array{amount: string|null, currency: string|null, reference: string|null, at: CarbonImmutable}>>  $receipts  los comprobantes que mandó cada una por el chat
     */
    private function __construct(public array $items, public array $names, public array $receipts) {}

    /** @param list<BankPayment> $payments */
    public static function load(string $workspaceId, array $payments): self
    {
        $payments = array_values(array_filter($payments, fn (BankPayment $p): bool => $p->amount !== null));
        if ($payments === []) {
            return new self([], [], []);
        }
        $times = array_map(fn (BankPayment $p): CarbonImmutable => CarbonImmutable::instance($p->paid_at ?? $p->sent_at), $payments);
        $from = min($times);
        $amounts = array_values(array_unique(array_map(fn (BankPayment $p): string => (string) $p->amount, $payments)));
        $currencies = array_values(array_unique(array_map(fn (BankPayment $p): string => (string) $p->currency, $payments)));
        $receipts = self::receipts($workspaceId, $from);
        $items = [
            ...self::orders($workspaceId, $from, $amounts, $currencies),
            ...self::links($workspaceId, $from, $amounts, $currencies),
            ...self::balances($workspaceId, $from, $currencies),
            ...self::quotes($workspaceId, $currencies),
            ...self::senders($workspaceId, array_keys($receipts), $currencies),
        ];
        $names = Contact::query()->where('workspace_id', $workspaceId)->whereIn('id', array_values(array_unique(array_filter(array_map(fn (ExpectedPayment $i): ?string => $i->contactId, $items)))))
            ->get(['id', 'workspace_id', 'first_name', 'last_name'])->mapWithKeys(fn (Contact $c): array => [$c->id => $c->displayName()])->all();

        return new self($items, $names, $receipts);
    }

    /**
     * @param  list<string>  $amounts
     * @param  list<string>  $currencies
     * @return list<ExpectedPayment>
     */
    private static function orders(string $workspaceId, CarbonImmutable $from, array $amounts, array $currencies): array
    {
        $rows = Order::query()->where('workspace_id', $workspaceId)->whereIn('currency', $currencies)->where(fn (Builder $q) => $q
            ->where(fn (Builder $q) => $q->where('is_paid', false)->where('is_cod', false)->whereIn('status', ChatPayments::STATUSES)->where('created_at', '>=', $from->subDays(self::DAYS)))
            // Los que ya se pagaron por otro lado, con el mismo valor: explican de quién es el pago aunque no haya nada que confirmar.
            ->orWhere(fn (Builder $q) => $q->where('is_paid', true)->whereIn('total', $amounts)->where('paid_at', '>=', $from->subDays(self::RECEIPT_DAYS))))
            ->orderByDesc('created_at')->limit(self::LIMIT)->get();
        $parts = self::parts($workspaceId, ExpectedPayment::ORDER, $rows->modelKeys());

        return array_values($rows->map(fn (Order $o): ExpectedPayment => self::order($o, $parts[$o->id] ?? '0.00'))->all());
    }

    /**
     * Lo que ya llegó de un pedido o de un enlace que se paga en varias transferencias: se da por pagado cuando esté completo.
     *
     * @param  array<int, int|string>  $ids
     * @return array<string, string>
     */
    public static function parts(string $workspaceId, string $kind, array $ids): array
    {
        return BankPayment::query()->where('workspace_id', $workspaceId)->where('state', BankPayment::CONFIRMED)->where('outcome', BankPayment::PART)->where('target_kind', $kind)->whereIn('target_id', $ids)
            ->groupBy('target_id')->selectRaw('target_id, SUM(amount) AS total')->toBase()->pluck('total', 'target_id')->map(fn ($total): string => Decimal::of((string) $total))->all();
    }

    /** @param string $received lo que ya llegó, si se paga en partes */
    public static function order(Order $order, string $received = '0.00'): ExpectedPayment
    {
        $number = (string) ($order->getAttribute('number') ?? $order->external_id);

        return new ExpectedPayment(ExpectedPayment::ORDER, $order->id, $order->contact_id, null, null, (string) __('Pedido #:number', ['number' => $number]),
            $order->is_paid ? Decimal::of($order->total) : Decimal::sub(Decimal::of($order->total), $received), strtoupper((string) $order->getAttribute('currency')), self::at($order->created_at), paid: (bool) $order->is_paid, number: $number);
    }

    /**
     * @param  list<string>  $amounts
     * @param  list<string>  $currencies
     * @return list<ExpectedPayment>
     */
    private static function links(string $workspaceId, CarbonImmutable $from, array $amounts, array $currencies): array
    {
        // El de una cotización y el del saldo de una cita se buscan por la cotización y la cita: ahí se sabe cuánto falta.
        $rows = PaymentLink::query()->where('workspace_id', $workspaceId)->whereIn('currency', $currencies)->whereNull('sales_quote_id')->whereNull('balance_for')
            ->where(fn (Builder $q) => $q
                // Con un pago en camino en la pasarela no se propone: podría contarse dos veces.
                ->where(fn (Builder $q) => PaymentLink::live($q)->whereNull('processing_at')->where('created_at', '>=', $from->subDays(self::DAYS)))
                ->orWhere(fn (Builder $q) => $q->where('status', 'paid')->whereIn('paid_amount', $amounts)->where('paid_at', '>=', $from->subDays(self::RECEIPT_DAYS))))
            ->orderByDesc('id')->limit(self::LIMIT)->get();

        $parts = self::parts($workspaceId, ExpectedPayment::LINK, $rows->modelKeys());

        return array_values($rows->map(fn (PaymentLink $l): ExpectedPayment => self::link($l, $parts[$l->id] ?? '0.00'))->all());
    }

    /** @param string $received lo que ya llegó, si se paga en partes */
    public static function link(PaymentLink $link, string $received = '0.00'): ExpectedPayment
    {
        return new ExpectedPayment(ExpectedPayment::LINK, $link->id, $link->contact_id, $link->conversation_id, $link->created_by, $link->concept,
            $link->status === 'paid' ? Decimal::of($link->paid_amount) : Decimal::sub(Decimal::of($link->amount), $received), strtoupper($link->currency), self::at($link->created_at), paid: $link->status === 'paid', agenda: $link->booking_id !== null || $link->package_purchase_id !== null);
    }

    /**
     * @param  list<string>  $currencies
     * @return list<ExpectedPayment>
     */
    private static function balances(string $workspaceId, CarbonImmutable $from, array $currencies): array
    {
        $rows = Appointment::query()->where('workspace_id', $workspaceId)->whereIn('currency', $currencies)->where('balance_due', '>', 0)->where('payment_status', 'paid')
            ->whereIn('status', [...Appointment::ACTIVE, 'completed'])->where('ends_at', '>=', $from->subDays(BalanceBook::PAYABLE_DAYS))->orderByDesc('starts_at')->limit(self::LIMIT)->get();
        $services = BookingService::query()->where('workspace_id', $workspaceId)->whereIn('id', $rows->pluck('service_id')->unique()->all())->pluck('name', 'id')->all();

        return array_values($rows->map(fn (Appointment $a): ExpectedPayment => self::balance($a, $services[$a->service_id] ?? null))->all());
    }

    public static function balance(Appointment $a, ?string $service): ExpectedPayment
    {
        return new ExpectedPayment(ExpectedPayment::BALANCE, $a->id, $a->contact_id, null, null, (string) __('Lo que falta de :service', ['service' => $service ?? __('su cita')]),
            Decimal::of($a->balance_due), strtoupper((string) $a->currency), null, paid: (float) $a->balance_due <= 0);
    }

    /**
     * @param  list<string>  $currencies
     * @return list<ExpectedPayment>
     */
    private static function quotes(string $workspaceId, array $currencies): array
    {
        $rows = SalesQuote::query()->where('workspace_id', $workspaceId)->where('is_template', false)->whereIn('currency', $currencies)->whereIn('status', ['sent', 'viewed', 'accepted'])
            ->whereNotNull('contact_id')->orderByDesc('id')->limit(self::LIMIT)->get();
        $money = QuoteMoney::many($rows);
        $out = [];
        foreach ($rows as $quote) {
            $left = $money[$quote->id] ?? null;
            if ($left !== null && $left->kind !== null && ($quote->status === 'accepted' || $quote->waiting()) && $left->pending?->processing_at === null) {
                $out[] = self::quote($quote, $left);
            }
        }

        return $out;
    }

    public static function quote(SalesQuote $quote, QuoteMoney $money): ExpectedPayment
    {
        return new ExpectedPayment(ExpectedPayment::QUOTE, $quote->id, $quote->contact_id, $quote->conversation_id, $quote->owner_id, (string) __('Cotización #:number', ['number' => (string) $quote->number]),
            $money->left, strtoupper($quote->currency), self::at($quote->sent_at), $money->kind === 'deposit' ? $money->next : null, $money->kind === null, $quote->status === 'accepted');
    }

    /**
     * Quien mandó un comprobante y quizá no tiene nada pendiente: su venta abierta o, sin ella, la persona.
     *
     * @param  array<int, int|string>  $contactIds
     * @param  list<string>  $currencies
     * @return list<ExpectedPayment>
     */
    private static function senders(string $workspaceId, array $contactIds, array $currencies): array
    {
        $contactIds = array_map(strval(...), $contactIds);
        $leads = Lead::query()->where('workspace_id', $workspaceId)->whereIn('contact_id', $contactIds)->whereNull('won_at')->whereNull('lost_at')->orderByDesc('id')->get()->unique('contact_id')->keyBy('contact_id');
        $out = [];
        foreach ($contactIds as $id) {
            foreach ($currencies as $currency) {
                $lead = $leads->get($id);
                $out[] = $lead !== null ? self::lead($lead, $currency) : self::person($id, $currency);
            }
        }

        return $out;
    }

    public static function lead(Lead $lead, string $currency): ExpectedPayment
    {
        return new ExpectedPayment(ExpectedPayment::LEAD, $lead->id, $lead->contact_id, null, $lead->owner_id,
            trim((string) $lead->service) !== '' ? (string) __('Su venta abierta: :service', ['service' => (string) $lead->service]) : (string) __('Su venta abierta'), null, $currency);
    }

    public static function person(string $contactId, string $currency): ExpectedPayment
    {
        return new ExpectedPayment(ExpectedPayment::CONTACT, $contactId, $contactId, null, null, (string) __('Sin nada pendiente'), null, $currency);
    }

    /** @return array<string, list<array{amount: string|null, currency: string|null, reference: string|null, at: CarbonImmutable}>> */
    private static function receipts(string $workspaceId, CarbonImmutable $from): array
    {
        $events = ConversationEvent::query()->where('workspace_id', $workspaceId)->where('kind', 'payment_receipt')->where('created_at', '>=', $from->subDays(self::RECEIPT_DAYS))
            ->orderByDesc('id')->limit(500)->get();
        if ($events->isEmpty()) {
            return [];
        }
        $people = Conversation::query()->where('workspace_id', $workspaceId)->whereIn('id', $events->pluck('conversation_id')->unique()->all())->pluck('contact_id', 'id')->all();
        $ids = $events->map(fn (ConversationEvent $e): ?string => PrefixedId::decode(Message::ID_PREFIX, (string) ($e->data['message'] ?? '')))->filter()->all();
        $messages = Message::query()->where('workspace_id', $workspaceId)->whereIn('id', $ids)->get()->keyBy(fn (Message $m): string => $m->publicId());
        $out = [];
        foreach ($events as $event) {
            $contact = $people[$event->conversation_id] ?? null;
            $message = $messages->get((string) ($event->data['message'] ?? ''));
            if (! is_string($contact) || $message === null) {
                continue; // lo borraron: ya no dice nada
            }
            $read = (array) (MediaUnderstanding::state($message, MediaUnderstanding::VISION)['receipt'] ?? []);
            $amount = $event->data['amount'] ?? null;
            $out[$contact][] = ['amount' => is_numeric($amount) ? Decimal::of((string) $amount) : null, 'currency' => is_string($event->data['currency'] ?? null) ? strtoupper($event->data['currency']) : null,
                'reference' => is_string($read['reference'] ?? null) && $read['reference'] !== '' ? $read['reference'] : null, 'at' => self::at($event->created_at) ?? CarbonImmutable::now()];
        }

        return $out;
    }

    private static function at(?CarbonInterface $at): ?CarbonImmutable
    {
        return $at !== null ? CarbonImmutable::instance($at) : null;
    }
}
