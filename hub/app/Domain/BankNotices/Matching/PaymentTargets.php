<?php

declare(strict_types=1);

namespace App\Domain\BankNotices\Matching;

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Commerce\Models\Order;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Queries\ContactSearch;
use App\Domain\Inbox\Support\ChatPayments;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\SalesQuotes\Support\QuoteMoney;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use Closure;
use Illuminate\Database\Eloquent\Builder;

/**
 * Una cosa por la que alguien pudo pagar, como está ahora mismo (0.96.0): para confirmar un pago ahí se vuelve a mirar, no se usa lo que decía la
 * pantalla.
 */
final class PaymentTargets
{
    private const PEOPLE = 6;

    private const ROWS = 20;

    private const WON_DAYS = 90;

    public static function find(string $workspaceId, string $kind, string $id, string $currency): ?ExpectedPayment
    {
        return match ($kind) {
            ExpectedPayment::ORDER => self::order(Order::query()->where('workspace_id', $workspaceId)->find($id)),
            ExpectedPayment::LINK => self::link(PaymentLink::query()->where('workspace_id', $workspaceId)->find($id)),
            ExpectedPayment::BALANCE => self::balance(Appointment::query()->where('workspace_id', $workspaceId)->find($id)),
            ExpectedPayment::QUOTE => self::quote(SalesQuote::query()->with('items')->where('workspace_id', $workspaceId)->find($id)),
            ExpectedPayment::LEAD => self::lead(Lead::query()->where('workspace_id', $workspaceId)->find($id), $currency),
            ExpectedPayment::CONTACT => Contact::query()->where('workspace_id', $workspaceId)->whereKey($id)->exists() ? ExpectedPayments::person($id, $currency) : null,
            default => null,
        };
    }

    public static function decode(string $kind, string $publicId): ?string
    {
        return in_array($kind, ExpectedPayment::KINDS, true) ? PrefixedId::decode(ExpectedPayment::prefix($kind), $publicId) : null;
    }

    /**
     * Lo que se encuentra al buscar: por la persona o por el número de un pedido o de una cotización. De cada persona, lo que espera pago, lo que
     * acaba de pagar por ese mismo valor, su venta y ella misma.
     *
     * @param  string  $amount  lo que llegó
     * @param  Closure(Builder<Contact>): mixed  $visible  las personas que quien busca puede ver
     * @param  bool  $seesAll  también lo que no tiene persona
     * @return list<ExpectedPayment>
     */
    public static function search(Workspace $workspace, string $q, string $amount, string $currency, Closure $visible, bool $seesAll): array
    {
        $q = trim($q);
        if ($q === '') {
            return [];
        }
        $people = Contact::query()->where('workspace_id', $workspace->id)->select('id');
        $visible($people);
        ContactSearch::apply($people, $workspace, $q);
        $ids = array_map(strval(...), $people->orderByDesc('id')->limit(self::PEOPLE)->pluck('id')->all());
        $number = preg_match('/^\D*(\d{1,18})$/u', $q, $m) === 1 ? $m[1] : null;
        $recent = now()->subDays(ExpectedPayments::DAYS);

        $orders = Order::query()->where('workspace_id', $workspace->id)->where('currency', $currency)
            ->where(fn (Builder $w) => $w->whereIn('contact_id', $ids)->when($number !== null, fn (Builder $x) => $x->orWhere('number', $number)))
            ->where(fn (Builder $w) => $w->where(fn (Builder $x) => $x->where('is_paid', false)->where('is_cod', false)->whereIn('status', ChatPayments::STATUSES))->orWhere(fn (Builder $x) => $x->where('is_paid', true)->where('paid_at', '>=', $recent)->where(fn (Builder $y) => $y->where('total', $amount)->when($number !== null, fn (Builder $z) => $z->orWhere('number', $number)))))
            ->orderBy('is_paid')->orderByDesc('created_at')->limit(self::ROWS)->get();
        $links = PaymentLink::query()->where('workspace_id', $workspace->id)->where('currency', $currency)->whereIn('contact_id', $ids)->whereNull('sales_quote_id')->whereNull('balance_for')
            ->where(fn (Builder $w) => $w->where(fn (Builder $x) => PaymentLink::live($x))->orWhere(fn (Builder $x) => $x->where('status', 'paid')->where('provider', '!=', PaymentLink::MANUAL)->where('amount', $amount)->where('paid_at', '>=', $recent)))
            ->orderByDesc('id')->limit(self::ROWS)->get();
        $balances = Appointment::query()->where('workspace_id', $workspace->id)->where('currency', $currency)->whereIn('contact_id', $ids)->where('balance_due', '>', 0)->where('payment_status', 'paid')
            ->whereIn('status', [...Appointment::ACTIVE, 'completed'])->orderByDesc('starts_at')->limit(self::ROWS)->get();
        $quotes = SalesQuote::query()->with('items')->where('workspace_id', $workspace->id)->where('is_template', false)->where('currency', $currency)->whereNotIn('status', ['draft', 'cancelled'])
            ->where(fn (Builder $w) => $w->whereIn('contact_id', $ids)->when($number !== null && strlen($number) <= 9, fn (Builder $x) => $x->orWhere('number', (int) $number)))
            ->orderByDesc('id')->limit(self::ROWS)->get();
        // Una venta que ya se ganó también recibe otro pago: la segunda cuota.
        $leads = Lead::query()->where('workspace_id', $workspace->id)->whereIn('contact_id', $ids)->whereNull('won_order_id')->whereNull('lost_at')
            ->where(fn (Builder $w) => $w->whereNull('won_at')->orWhere('won_at', '>=', now()->subDays(self::WON_DAYS)))->orderByRaw('won_at IS NOT NULL')->orderByDesc('id')->get()->unique('contact_id');
        $parts = [...ExpectedPayments::parts($workspace->id, ExpectedPayment::ORDER, $orders->modelKeys()), ...ExpectedPayments::parts($workspace->id, ExpectedPayment::LINK, $links->modelKeys())];
        $services = BookingService::query()->where('workspace_id', $workspace->id)->whereIn('id', $balances->pluck('service_id')->unique()->all())->pluck('name', 'id')->all();
        $money = QuoteMoney::many($quotes);

        $found = [
            ...$orders->map(fn (Order $o): ExpectedPayment => ExpectedPayments::order($o, $parts[$o->id] ?? '0.00')),
            ...$links->map(fn (PaymentLink $l): ExpectedPayment => ExpectedPayments::link($l, $parts[$l->id] ?? '0.00')),
            ...$balances->map(fn (Appointment $a): ExpectedPayment => ExpectedPayments::balance($a, $services[$a->service_id] ?? null)),
            ...$quotes->filter(fn (SalesQuote $s): bool => isset($money[$s->id]) && $money[$s->id]->kind !== null)->map(fn (SalesQuote $s): ExpectedPayment => ExpectedPayments::quote($s, $money[$s->id])),
            ...$leads->map(fn (Lead $l): ExpectedPayment => ExpectedPayments::lead($l, $currency)),
            ...array_map(fn (string $id): ExpectedPayment => ExpectedPayments::person($id, $currency), $ids),
        ];
        // Lo que espera pago primero; lo que ya se pagó, de último.
        $found = [...array_values(array_filter($found, fn (ExpectedPayment $e): bool => ! $e->paid)), ...array_values(array_filter($found, fn (ExpectedPayment $e): bool => $e->paid))];
        if ($seesAll) {
            return $found;
        }
        // Un número de pedido no puede decirle nada de alguien que no ve.
        $others = Contact::query()->where('workspace_id', $workspace->id)->whereIn('id', array_values(array_filter(array_map(fn (ExpectedPayment $e): ?string => $e->contactId, $found))))->select('id');
        $visible($others);
        $seen = array_flip($others->pluck('id')->all());

        return array_values(array_filter($found, fn (ExpectedPayment $e): bool => $e->contactId !== null && isset($seen[$e->contactId])));
    }

    private static function order(?Order $order): ?ExpectedPayment
    {
        return $order !== null && ($order->is_paid || ChatPayments::confirmable($order))
            ? ExpectedPayments::order($order, ExpectedPayments::parts($order->workspace_id, ExpectedPayment::ORDER, [$order->id])[$order->id] ?? '0.00') : null;
    }

    private static function link(?PaymentLink $link): ?ExpectedPayment
    {
        // El de una cotización y el del saldo de una cita se confirman en la cotización y en la cita.
        return $link !== null && in_array($link->status, ['pending', 'paid'], true) && $link->sales_quote_id === null && $link->balance_for === null
            ? ExpectedPayments::link($link, ExpectedPayments::parts($link->workspace_id, ExpectedPayment::LINK, [$link->id])[$link->id] ?? '0.00') : null;
    }

    private static function balance(?Appointment $a): ?ExpectedPayment
    {
        $service = $a !== null ? BookingService::query()->whereKey($a->service_id)->value('name') : null;

        return $a !== null && $a->balance_due !== null ? ExpectedPayments::balance($a, is_string($service) ? $service : null) : null;
    }

    private static function quote(?SalesQuote $quote): ?ExpectedPayment
    {
        return $quote !== null && ! in_array($quote->status, ['draft', 'cancelled'], true) && ! $quote->is_template ? ExpectedPayments::quote($quote, QuoteMoney::of($quote)) : null;
    }

    private static function lead(?Lead $lead, string $currency): ?ExpectedPayment
    {
        // La venta de un pedido se paga en ese pedido (`RecordLeadPayment`).
        return $lead !== null && $lead->won_order_id === null ? ExpectedPayments::lead($lead, $currency) : null;
    }
}
