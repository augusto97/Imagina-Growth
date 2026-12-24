<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Panel;

use App\Domain\Bookings\Models\BookingService;
use App\Domain\Commerce\Models\Product;
use App\Domain\Contacts\Http\ContactAccess;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Support\ChatAccess;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Payments\Models\PaymentAccount;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Payments\Support\PaymentLinks;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\SalesQuotes\Models\SalesQuoteEvent;
use App\Domain\SalesQuotes\Models\SalesQuoteItem;
use App\Domain\SalesQuotes\Page\QuoteTexts;
use App\Domain\SalesQuotes\Support\QuoteContent;
use App\Domain\SalesQuotes\Support\QuoteInput;
use App\Domain\SalesQuotes\Support\QuoteLines;
use App\Domain\SalesQuotes\Support\QuoteLink;
use App\Domain\SalesQuotes\Support\QuoteMoney;
use App\Domain\Services\Leads\Close\LostReasons;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use App\Support\Money\Decimal;
use Brick\Math\BigDecimal;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Gate;

/**
 * Cómo ve el panel una cotización (0.92.0; `QuoteRow` y `QuoteDetail` en features/sales-quotes/types.ts). `rows` sirve para la lista, el chat, el
 * lead y el perfil sin consultas por fila; `detail`, para abrirla: lo que se escribió tal como lo pide `QuoteInput`, la cuenta, y lo que
 * cambió en el catálogo desde que se le puso el precio a cada renglón.
 */
final class QuotePresenter
{
    /**
     * @param  list<SalesQuote>  $quotes
     * @return list<array<string, mixed>>
     */
    public function rows(array $quotes): array
    {
        if ($quotes === []) {
            return [];
        }
        $ids = fn (string ...$columns): array => array_values(array_unique(array_filter(array_merge(...array_map(fn (string $c): array => array_map(fn (SalesQuote $q) => $q->getAttribute($c), $quotes), $columns)))));
        $all = QuoteAccess::seesAll();
        $user = QuoteAccess::userId();
        $people = Contact::query()->whereIn('id', $ids('contact_id'))->get()->keyBy('id');
        $open = Contact::query()->whereIn('id', $ids('contact_id'));
        ContactAccess::scope($open);
        $open = $all ? null : array_flip($open->pluck('id')->all());
        $users = User::query()->whereIn('id', $ids('owner_id', 'created_by'))->pluck('name', 'id')->all();
        $chats = array_flip(ChatAccess::own(Conversation::query()->whereIn('id', $ids('conversation_id')), $user, $all)->pluck('id')->all());
        $leads = Lead::query()->whereIn('id', $ids('lead_id'))->when(! $all, fn ($q) => $q->where('owner_id', $user))->pluck('id')->flip()->all();
        $money = QuoteMoney::many($quotes);
        $reasons = array_any($quotes, fn (SalesQuote $q): bool => $q->decline_reason !== null) ? LostReasons::for($quotes[0]->workspace_id) : null;
        $account = $money !== [] ? PaymentAccount::preferred() : null;
        $account = $account?->isActive() === true ? $account : null;
        $blank = SalesQuoteItem::query()->whereIn('quote_id', array_map(fn (SalesQuote $q) => $q->id, array_filter($quotes, fn (SalesQuote $q) => $q->sent_at === null)))
            ->groupBy('quote_id')->selectRaw('quote_id, COUNT(*) AS n, SUM(price IS NULL) AS missing')->toBase()->get()->keyBy('quote_id');

        return array_map(function (SalesQuote $q) use ($people, $open, $users, $chats, $leads, $money, $reasons, $account, $blank): array {
            $contact = $people->get($q->contact_id);
            $owner = $q->owner_id ?? $q->created_by;
            $m = $money[$q->id] ?? null;

            return [
                'id' => $q->publicId(),
                'number' => $q->number,
                'name' => QuoteTexts::name($q),
                'title' => $q->title,
                'state' => $q->state(),
                'is_template' => $q->is_template,
                'version' => $q->version,
                'revision' => $q->revision,
                'total' => $q->total,
                'currency' => $q->currency,
                // Cuántos renglones tiene un borrador y a cuántos les falta el precio.
                'count' => $q->sent_at === null ? (int) ($blank->get($q->id)->n ?? 0) : null,
                'missing' => (int) ($blank->get($q->id)->missing ?? 0),
                'contact' => $contact instanceof Contact ? ['id' => $contact->publicId(), 'name' => $contact->displayName() !== '' ? $contact->displayName() : null,
                    'phone' => ContactAccess::phone(is_string($contact->phone) ? $contact->phone : null), 'can_open' => $open === null || isset($open[$contact->id])] : null,
                'conversation_id' => $q->conversation_id !== null && isset($chats[$q->conversation_id]) ? PrefixedId::encode(Conversation::ID_PREFIX, $q->conversation_id) : null,
                'lead_id' => $q->lead_id !== null && isset($leads[$q->lead_id]) ? PrefixedId::encode(Lead::ID_PREFIX, $q->lead_id) : null,
                'owner' => $owner !== null ? ['id' => PrefixedId::encode(User::ID_PREFIX, $owner), 'name' => $users[$owner] ?? null] : null,
                'via' => $q->created_via,
                'valid_until' => $q->valid_until?->toDateString(),
                'expires_at' => self::iso($q->expires_at),
                'sent_at' => self::iso($q->sent_at),
                'viewed_at' => self::iso($q->last_viewed_at),
                'views' => $q->views,
                'reminded_at' => self::iso($q->reminded_at),
                'accepted_at' => self::iso($q->accepted_at),
                'decline' => $q->status === 'declined' ? ['reason' => $q->decline_reason, 'label' => $reasons?->label($q->decline_reason), 'note' => $q->decline_note, 'at' => self::iso($q->declined_at)] : null,
                'updated_at' => self::iso($q->updated_at),
                'money' => $m !== null ? ['paid' => $m->paid, 'left' => $m->left, 'kind' => $m->kind, 'next' => $m->next, 'processing' => $m->pending?->processing_at !== null, 'paid_at' => self::iso($m->lastAt),
                    'link' => $m->pending !== null ? PaymentLinks::present($m->pending) : null,
                    // Por qué no se le puede mandar un enlace para pagar: no hay pasarela, o cobra en otra moneda.
                    'blocked' => $account === null ? 'no_account' : (strtoupper($account->currency) !== strtoupper($q->currency) ? 'currency' : null)] : null,
                'can' => self::can($q, $m, $account),
            ];
        }, $quotes);
    }

    /** @return array<string, mixed> */
    public function detail(Workspace $ws, SalesQuote $q): array
    {
        $q->loadMissing('items');
        $totals = QuoteContent::totals($q);

        return $this->rows([$q])[0] + [
            'input' => QuoteInput::of($q),
            'lines' => self::catalog($q),
            'totals' => ['subtotal' => $totals->subtotal, 'saved' => $totals->saved, 'tax' => $totals->tax, 'total' => $totals->total, 'deposit' => $totals->deposit,
                'balance' => $totals->balance, 'missing' => $totals->missing],
            'url' => $q->sent_at !== null && $q->status !== 'cancelled' && $q->contact_id !== null ? QuoteLink::url($ws, $q) : null,
            'accepted' => $q->status === 'accepted' ? ['by' => $q->accepted_by, 'name' => $q->accepted_name, 'signed' => $q->signature_kind !== null, 'verified' => $q->verifiedBy()] : null,
            'payments' => $q->sent_at !== null ? self::payments($q) : [],
            'history' => $q->sent_at !== null ? self::history($q) : [],
        ];
    }

    /** @return list<array<string, mixed>> cada pago, el último primero; el que se devolvió también se ve, y ya no suma */
    private static function payments(SalesQuote $q): array
    {
        $links = PaymentLink::query()->where('sales_quote_id', $q->id)->whereIn('status', ['paid', 'refunded'])->orderByDesc('paid_at')->orderByDesc('id')->limit(20)->get()->all();
        $manages = Gate::allows('ws.manageServices');

        return array_map(fn (PaymentLink $l): array => PaymentLinks::present($l, $manages), array_values($links));
    }

    /**
     * Qué pasa hoy con el producto o el servicio de cada renglón, en su orden: cuánto vale (`now`), si cambió desde que se le puso el precio
     * (`moved`) y si ya no está en el catálogo o en la agenda (`gone`).
     *
     * @return list<array{now: string|null, moved: bool, gone: bool}>
     */
    private static function catalog(SalesQuote $q): array
    {
        $products = ($ids = $q->items->pluck('product_id')->filter()->unique()->all()) !== [] ? Product::query()->whereIn('id', $ids)->get()->keyBy('id') : collect();
        $services = ($ids = $q->items->pluck('booking_service_id')->filter()->unique()->all()) !== [] ? BookingService::query()->whereIn('id', $ids)->get()->keyBy('id') : collect();

        return array_values($q->items->map(function (SalesQuoteItem $i) use ($products, $services, $q): array {
            $product = $products->get($i->product_id ?? '');
            $service = $services->get($i->booking_service_id ?? '');
            $gone = $i->product_id !== null ? ! $product instanceof Product || $product->deleted_at !== null || $product->status !== 'publish'
                : ($i->booking_service_id !== null && (! $service instanceof BookingService || ! $service->active));
            $now = $gone ? null : QuoteLines::price($product ?? $service, $q->currency);

            return ['now' => $now, 'moved' => $now !== null && $i->source_price !== null && ! Decimal::equals($now, $i->source_price), 'gone' => $gone];
        })->all());
    }

    /** @return list<array{kind: string, version: int, by: string|null, at: string|null, data: array<string, mixed>}> de lo último a lo primero */
    private static function history(SalesQuote $q): array
    {
        $events = SalesQuoteEvent::query()->where('quote_id', $q->id)->orderByDesc('id')->limit(50)->get(['id', 'kind', 'version', 'user_id', 'data', 'created_at']);
        $names = User::query()->whereIn('id', $events->pluck('user_id')->filter()->unique()->all())->pluck('name', 'id');

        return array_values($events->map(fn (SalesQuoteEvent $e): array => ['kind' => $e->kind, 'version' => $e->version, 'by' => $e->user_id !== null ? ($names[$e->user_id] ?? null) : null,
            'at' => self::iso($e->created_at), 'data' => (array) $e->data])->all());
    }

    /** @return array<string, bool> lo que se puede hacer hoy con ella */
    private static function can(SalesQuote $q, ?QuoteMoney $money, ?PaymentAccount $account): array
    {
        $state = $q->state();
        $sent = $q->sent_at !== null;
        $waiting = $q->waiting();
        $owes = $money?->kind !== null && $state !== 'cancelled';

        return [
            'edit' => ! $q->locked() && QuoteAccess::owns($q),
            'send' => ! $q->is_template && ($state === 'draft' || $waiting),
            'remind' => $waiting,
            // Con pasarela y en la misma moneda; si no, se anota lo que pagó por fuera.
            'charge' => $owes && ($waiting || $state === 'accepted') && $money->pending?->processing_at === null
                && $account !== null && strtoupper($account->currency) === strtoupper($q->currency),
            'pay' => $owes,
            'renew' => $sent && ! $q->locked(),
            'accept' => $sent && ! $q->locked(),
            'decline' => $waiting || $state === 'expired',
            'cancel' => $sent && $state !== 'cancelled' && $money !== null && BigDecimal::of($money->paid)->isZero(),
            'delete' => ! $sent && QuoteAccess::owns($q),
        ];
    }

    private static function iso(?CarbonInterface $at): ?string
    {
        return $at?->toIso8601String();
    }
}
