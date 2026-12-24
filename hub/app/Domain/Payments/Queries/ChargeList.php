<?php

declare(strict_types=1);

namespace App\Domain\Payments\Queries;

use App\Domain\Bookings\Balance\BalancePresenter;
use App\Domain\Bookings\Holds\RefundPolicy;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingHold;
use App\Domain\Bookings\Models\PackagePurchase;
use App\Domain\Contacts\Http\ContactAccess;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Queries\ContactSearch;
use App\Domain\Inbox\Queries\InboxQuery;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Payments\Actions\RemindPaymentLink;
use App\Domain\Payments\Actions\ReportShortPayment;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Payments\Support\PaymentLinks;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\SalesQuotes\Support\QuotePath;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use App\Support\Money\Decimal;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

/**
 * «Cobros» (0.81.0, modulos.md M11): todos los enlaces de pago del negocio, los del chat, los de un lead, los de las citas,
 * los del agente con IA y los de otro sistema. Quien no ve todos los contactos ve solo los suyos: los que creó, los de un
 * chat que puede abrir, los de sus leads y los de las cotizaciones que mandó (0.92.0). Los totales van **por moneda**: nunca se suman pesos con dólares.
 *
 * El periodo es para mirar hacia atrás (los pagados, por la fecha del pago); lo que está por hacer, pendiente, por revisar o por
 * devolver, sale siempre completo.
 *
 * «Por devolver» (0.84.0) es lo pagado de una cita que se canceló y hay que devolver, y se marca desde la cita. Si al cancelarla se acordó
 * devolver solo una parte (0.85.0), cuenta lo que falta de ella y solo en los pagos de los que sale (`RefundPolicy::agreedByPayment`). Un
 * enlace que ya venció no es algo que falte por cobrar, aunque el hub todavía lo revise: sale en «Vencidos».
 *
 * @phpstan-type Filters array{state: string, days: int, q: string}
 */
final class ChargeList
{
    public const STATES = ['pending', 'review', 'refund_due', 'paid', 'expired', 'refunded', 'cancelled', 'all'];

    /** 0 = todo. */
    public const PERIODS = [30, 90, 365, 0];

    public const PER_PAGE = 30;

    private const TODO = ['pending', 'review', 'refund_due'];

    public function __construct(private readonly InboxQuery $inbox) {}

    /**
     * @param  Filters  $filters
     * @return array{data: list<array<string, mixed>>, next_page: int|null, totals: array<string, array{count: int, amounts: list<array{currency: string, amount: string}>}>, any: bool} `any` (0.84.0): si hay algún cobro que pueda ver, de cualquier fecha y sin buscar nada
     */
    public function page(Workspace $workspace, array $filters, int $page, string $userId, bool $seesAll): array
    {
        $agreed = RefundPolicy::agreedByPayment();
        $rows = $this->filtered($workspace, $filters, $userId, $seesAll, $agreed)
            ->offset(($page - 1) * self::PER_PAGE)->limit(self::PER_PAGE + 1)->get()->all();
        $more = count($rows) > self::PER_PAGE;

        return [
            'data' => $this->present($workspace, array_values(array_slice($rows, 0, self::PER_PAGE)), $userId, $seesAll),
            'next_page' => $more ? $page + 1 : null,
            'totals' => $this->totals($workspace, $filters, $userId, $seesAll, $agreed),
            'any' => $rows !== [] || $this->visible($userId, $seesAll)->exists(),
        ];
    }

    /**
     * @param  Filters  $filters
     * @param  array<string, string>|null  $agreed  de `RefundPolicy::agreedByPayment`, si ya se buscó
     * @return Builder<PaymentLink>
     */
    public function filtered(Workspace $workspace, array $filters, string $userId, bool $seesAll, ?array $agreed = null): Builder
    {
        $query = $this->visible($userId, $seesAll);
        self::search($query, $workspace, $filters['q']);
        $state = $filters['state'];
        match ($state) {
            'all' => null,
            'review' => $query->whereNotNull('review_reason'),
            'refund_due' => self::refundDue($query, $agreed ?? RefundPolicy::agreedByPayment()),
            'pending' => PaymentLink::live($query),
            'expired' => $query->where(fn (Builder $w) => $w->where('status', 'expired')
                ->orWhere(fn (Builder $late) => $late->where('status', 'pending')->whereNull('processing_at')->where('expires_at', '<=', now()))),
            default => $query->where('status', $state),
        };
        if ($filters['days'] > 0 && ! in_array($state, self::TODO, true)) {
            $query->where($state === 'paid' ? 'paid_at' : 'created_at', '>=', now()->subDays($filters['days']));
        }

        // El ID va por fecha de creación.
        return $state === 'paid' ? $query->orderByDesc('paid_at')->orderByDesc('id') : $query->orderByDesc('id');
    }

    /** El enlace, si quien pregunta lo puede ver. */
    public function find(string $publicId, string $userId, bool $seesAll): ?PaymentLink
    {
        $id = PrefixedId::decode(PaymentLink::ID_PREFIX, $publicId);

        return $id !== null ? $this->visible($userId, $seesAll)->find($id) : null;
    }

    /** El chat por donde se le puede recordar: el del cobro si quien pregunta lo ve; si no, el último que sí ve. */
    public function chatFor(PaymentLink $link, string $userId, bool $seesAll): ?Conversation
    {
        $id = $this->chats([$link], $userId, $seesAll)[$link->id] ?? null;

        return $id !== null ? Conversation::query()->find($id) : null;
    }

    /**
     * Las filas de la pantalla.
     *
     * @param  list<PaymentLink>  $links
     * @return list<array<string, mixed>>
     */
    public function present(Workspace $workspace, array $links, string $userId, bool $seesAll): array
    {
        if ($links === []) {
            return [];
        }
        $timezone = (string) ($workspace->timezone ?: 'America/Bogota');
        $ids = fn (string $column): array => array_values(array_unique(array_filter(array_map(fn (PaymentLink $l) => $l->getAttribute($column), $links))));
        $people = Contact::query()->whereIn('id', $ids('contact_id'))->get()->keyBy('id');
        $open = Contact::query()->whereIn('id', $ids('contact_id'));
        ContactAccess::scope($open);
        $openIds = array_flip($open->pluck('id')->all());
        $users = User::query()->whereIn('id', $ids('created_by'))->pluck('name', 'id')->all();
        $chats = $this->chats($links, $userId, $seesAll);
        // La cita que nació de una hora pagada lleva el mismo ID de la hora apartada; el saldo (0.82.0) dice de qué cita es.
        $bookings = array_values(array_unique([...$ids('booking_id'), ...$ids('balance_for')]));
        $dates = $bookings === [] ? [] : BookingHold::query()->whereIn('id', $bookings)->pluck('starts_at', 'id')->all();
        $booked = $bookings === [] ? [] : Appointment::query()->whereIn('id', $bookings)->pluck('starts_at', 'id')->all();
        $due = self::due($links);
        $quotes = SalesQuote::query()->whereIn('id', $ids('sales_quote_id'))->get(['id', 'number'])->keyBy('id');
        $leads = Lead::query()->whereIn('id', $ids('lead_id'))->when(! $seesAll, fn (Builder $q) => $q->where('owner_id', $userId))->pluck('id')->flip()->all();

        $manages = Gate::allows('ws.manageServices');

        return array_map(function (PaymentLink $l) use ($people, $openIds, $users, $chats, $dates, $booked, $due, $leads, $quotes, $timezone, $userId, $seesAll, $manages): array {
            $contact = $people->get($l->contact_id);
            $chat = $chats[$l->id] ?? null;
            $booking = $l->booking_id ?? $l->balance_for;
            $starts = $booked[$booking ?? ''] ?? $dates[$booking ?? ''] ?? null;

            /** @var array<string, mixed> $row */
            $row = [
                'review' => $l->review_reason,
                'received_amount' => $l->received_amount !== null ? (string) $l->received_amount : null,
                // Del saldo de una cita (0.82.0) sí se sabe cuánto llegó de más y hay que devolver.
                'extra_amount' => $l->balance_for !== null && $l->review_reason === 'duplicate' ? BalancePresenter::extra($l) : null,
                'missing_amount' => $l->received_amount !== null && $l->status !== 'paid' ? ReportShortPayment::missing($l) : null,
                'processing' => $l->status === 'pending' && $l->processing_at !== null,
                // Se canceló su cita y hay que devolver este pago (0.84.0), y cuánto (0.85.0: puede ser una parte): se marca desde la cita.
                'refund_due' => isset($due[$l->id]),
                'refund_amount' => $due[$l->id] ?? null,
                'payment_id' => $l->provider !== PaymentLink::MANUAL ? $l->provider_payment_id : null,
                'contact' => $contact instanceof Contact ? [
                    'id' => $contact->publicId(), 'name' => $contact->displayName() !== '' ? $contact->displayName() : null,
                    'phone' => ContactAccess::phone($contact->phone !== null ? (string) $contact->phone : null), 'can_open' => isset($openIds[$contact->id]),
                ] : null,
                'sent_by' => self::sentBy($l, $users),
                'origin' => $booking !== null ? 'booking' : $l->created_via,
                // Lo que se pagó en el negocio (0.82.0): sin enlace ni pasarela.
                'manual' => $l->provider === PaymentLink::MANUAL,
                'booking' => $booking !== null && $starts !== null ? [
                    'appointment_id' => isset($booked[$booking]) ? PrefixedId::encode(Appointment::ID_PREFIX, $booking) : null,
                    'starts_at' => $starts->toIso8601String(), 'date' => $starts->copy()->setTimezone($timezone)->format('Y-m-d'),
                ] : null,
                'lead_id' => $l->lead_id !== null && isset($leads[$l->lead_id]) ? PrefixedId::encode(Lead::ID_PREFIX, $l->lead_id) : null,
                'conversation_id' => $chat !== null ? PrefixedId::encode(Conversation::ID_PREFIX, $chat) : null,
                'reminded_at' => $l->reminded_at?->toIso8601String(),
                // Por qué no se puede recordar ahora; null si se puede intentar (lo último lo decide SendPolicy al mandarlo).
                'remind_blocked' => RemindPaymentLink::blocked($l, $timezone) ?? ($chat === null ? RemindPaymentLink::NO_CHAT : null),
                'can_cancel' => $l->isPending() && ! $l->overdue() && ($seesAll || $l->created_by === $userId),
            ];

            $quote = $quotes->get($l->sales_quote_id);
            // De qué cotización es (0.92.0).
            $row['quote'] = $quote instanceof SalesQuote ? ['id' => $quote->publicId(), 'number' => $quote->number, 'path' => QuotePath::panel($quote)] : null;

            return PaymentLinks::present($l, $manages) + self::package($l) + $row;
        }, $links);
    }

    /**
     * La compra del paquete de sesiones que paga (0.83.0): se abre en Agenda → Paquetes.
     *
     * @return array<string, mixed> `{package: {purchase_id}|null}`
     */
    private static function package(PaymentLink $l): array
    {
        return ['package' => $l->package_purchase_id !== null ? ['purchase_id' => PrefixedId::encode(PackagePurchase::ID_PREFIX, $l->package_purchase_id)] : null];
    }

    /**
     * Quién lo mandó: una persona del equipo, el agente con IA, otro sistema, la agenda (la persona reservó sola) o la persona desde su cotización.
     *
     * @param  array<string, string>  $users
     * @return array{kind: string, name: string|null}
     */
    public static function sentBy(PaymentLink $link, array $users): array
    {
        return match (true) {
            $link->created_by !== null => ['kind' => 'user', 'name' => $users[$link->created_by] ?? null],
            $link->created_via === 'ai' => ['kind' => 'ai', 'name' => null],
            $link->created_via === 'api' => ['kind' => 'api', 'name' => null],
            $link->created_via === 'booking' => ['kind' => $link->conversation_id !== null ? 'chat_booking' : 'booking', 'name' => null],
            $link->created_via === 'quote' => ['kind' => 'quote', 'name' => null], // lo abrió el cliente desde su cotización (0.92.0)
            default => ['kind' => 'team', 'name' => null],
        };
    }

    /**
     * Cuántos hay en cada estado y cuánto suman, por moneda, con la búsqueda y el periodo de la pantalla.
     *
     * @param  Filters  $filters
     * @param  array<string, string>  $agreed
     * @return array<string, array{count: int, amounts: list<array{currency: string, amount: string}>}>
     */
    private function totals(Workspace $workspace, array $filters, string $userId, bool $seesAll, array $agreed): array
    {
        $out = array_fill_keys(self::STATES, ['count' => 0, 'amounts' => []]);
        foreach (self::STATES as $state) {
            if ($state === 'all') {
                $out['all']['count'] = $this->filtered($workspace, ['state' => 'all'] + $filters, $userId, $seesAll)->count();

                continue;
            }
            $sum = $this->sum($workspace, ['state' => $state] + $filters, $userId, $seesAll, $agreed);
            $out[$state] = ['count' => $sum['count'], 'amounts' => $sum['amounts']];
        }

        return $out;
    }

    /**
     * Lo que falta por hacer, con las mismas cifras de la pantalla y desde cuándo está lo más viejo (0.89.0, «Para hoy» del Inicio).
     *
     * @return array{review: array{count: int, amounts: list<array{currency: string, amount: string}>, oldest: CarbonInterface|null}, pending: array{count: int, amounts: list<array{currency: string, amount: string}>, oldest: CarbonInterface|null}}
     */
    public function todo(Workspace $workspace, string $userId, bool $seesAll): array
    {
        $sum = fn (string $state): array => $this->sum($workspace, ['state' => $state, 'days' => 0, 'q' => ''], $userId, $seesAll, []);

        return ['review' => $sum('review'), 'pending' => $sum('pending')];
    }

    /**
     * Cuántos hay en un estado y cuánto suman, por moneda.
     *
     * @param  Filters  $filters
     * @param  array<string, string>  $agreed
     * @return array{count: int, amounts: list<array{currency: string, amount: string}>, oldest: CarbonInterface|null}
     */
    private function sum(Workspace $workspace, array $filters, string $userId, bool $seesAll, array $agreed): array
    {
        $state = $filters['state'];
        $value = match ($state) {
            // Lo que falta por cobrar de un enlace al que ya le llegó una parte es el resto.
            'pending' => 'amount - COALESCE(received_amount, 0)',
            // Por menos: lo que falta. Pagado dos veces: lo que entró de más no se sabe aquí; se muestra el valor del cobro. En el saldo
            // de una cita sí se sabe (0.82.0): lo que llegó menos lo que contó.
            'review' => "CASE WHEN review_reason = 'short' THEN amount - COALESCE(received_amount, 0) WHEN balance_for IS NOT NULL AND received_amount IS NOT NULL THEN received_amount - COALESCE(paid_amount, 0) - COALESCE(refunded_amount, 0) ELSE amount END",
            'paid', 'refunded' => 'COALESCE(paid_amount, amount)',
            // De los que se acordó devolver una parte, esa parte.
            'refund_due' => $agreed === [] ? 'COALESCE(paid_amount, amount)' : 'CASE id'.str_repeat(' WHEN ? THEN CAST(? AS DECIMAL(14, 2))', count($agreed)).' ELSE COALESCE(paid_amount, amount) END',
            default => 'amount',
        };
        $parts = [];
        foreach ($state === 'refund_due' ? $agreed : [] as $id => $amount) {
            array_push($parts, (string) $id, $amount);
        }
        $rows = $this->filtered($workspace, $filters, $userId, $seesAll, $agreed)->reorder()
            ->groupBy('currency')->orderBy('currency')->selectRaw('currency, COUNT(*) AS n, MIN(created_at) AS oldest, SUM('.$value.') AS total', $parts)->toBase()->get();
        $oldest = $rows->min('oldest');

        return [
            'count' => (int) $rows->sum('n'),
            'amounts' => array_values($rows->map(fn ($row) => ['currency' => (string) $row->currency, 'amount' => Decimal::of((string) $row->total)])->all()),
            'oldest' => $oldest !== null ? CarbonImmutable::parse((string) $oldest, 'UTC') : null,
        ];
    }

    /**
     * Los pagos por devolver de las citas canceladas: el que la reservó y los del saldo que contaron, menos los que se queda el negocio.
     *
     * @param  Builder<PaymentLink>  $query
     * @param  array<string, string>  $agreed
     * @return Builder<PaymentLink>
     */
    private static function refundDue(Builder $query, array $agreed): Builder
    {
        $due = fn (string $column): Builder => Appointment::query()->where('payment_status', 'refund_due')->whereNotNull($column)->select($column);

        return $query->where('status', 'paid')->whereNotIn('id', array_keys($agreed, '0.00', true))->where(fn (Builder $w) => $w->whereIn('id', $due('payment_link_id'))
            ->orWhere(fn (Builder $balance) => $balance->whereNotNull('counts_in')->whereIn('balance_for', $due('id'))));
    }

    /**
     * De esos enlaces, los que hay que devolver: su ID y cuánto de cada uno.
     *
     * @param  list<PaymentLink>  $links
     * @return array<string, string>
     */
    public static function due(array $links): array
    {
        $bookings = array_values(array_unique(array_filter(array_map(fn (PaymentLink $l) => $l->booking_id ?? $l->balance_for, $links))));
        if ($bookings === []) {
            return [];
        }
        $agreed = RefundPolicy::agreedByPayment(Appointment::query()->whereIn('id', $bookings));

        return self::refundDue(PaymentLink::query()->whereIn('id', array_map(fn (PaymentLink $l) => $l->id, $links)), $agreed)->get(['id', 'workspace_id', 'amount', 'paid_amount'])
            ->mapWithKeys(fn (PaymentLink $l) => [$l->id => $agreed[$l->id] ?? Decimal::of($l->paid_amount ?? $l->amount)])->all();
    }

    /** @return Builder<PaymentLink> */
    private function visible(string $userId, bool $seesAll): Builder
    {
        $query = PaymentLink::query();
        if ($seesAll) {
            return $query;
        }

        return $query->where(fn (Builder $w) => $w->where('created_by', $userId)
            ->orWhereIn('conversation_id', $this->inbox->visible(Conversation::query(), $userId, false)->select('id'))
            ->orWhereIn('lead_id', Lead::query()->where('owner_id', $userId)->select('id'))
            ->orWhereIn('sales_quote_id', SalesQuote::query()->where('owner_id', $userId)->select('id')));
    }

    /**
     * Por persona (nombre, correo o teléfono), por lo que se cobra, por el valor («150.000», «150000») o por la cotización («cotización 1042»).
     *
     * @param  Builder<PaymentLink>  $query
     */
    private static function search(Builder $query, Workspace $workspace, string $q): void
    {
        $q = trim($q);
        if ($q === '') {
            return;
        }
        $contacts = Contact::query()->select('id');
        ContactSearch::apply($contacts, $workspace, $q);
        $amount = self::amount($q);
        $quote = preg_match('/^cotizaci[oó]n\s*#?\s*(\d{1,9})$/iu', $q, $m) === 1 ? (int) $m[1] : null;
        $query->where(fn (Builder $w) => $w->whereIn('contact_id', $contacts)
            ->orWhere('concept', 'like', '%'.addcslashes($q, '%_\\').'%')
            ->when($quote !== null, fn (Builder $x) => $x->orWhereIn('sales_quote_id', SalesQuote::query()->where('number', $quote)->select('id')))
            ->when($amount !== null, fn (Builder $x) => $x->orWhere('amount', $amount)->orWhere('received_amount', $amount)->orWhere('paid_amount', $amount)));
    }

    /** El valor como lo escribe la gente, con las reglas de `parseMoney` (lib/money.ts); null si no es un monto. */
    public static function amount(string $raw): ?string
    {
        $text = preg_replace('/[\s$]/u', '', $raw) ?? '';
        if (preg_match('/^\d[\d.,]*$/', $text) !== 1) {
            return null;
        }
        $dot = strrpos($text, '.');
        $comma = strrpos($text, ',');
        if ($dot !== false && $comma !== false) {
            $text = $dot > $comma ? str_replace(',', '', $text) : str_replace(',', '.', str_replace('.', '', $text));
        } elseif (preg_match('/^[1-9]\d{0,2}([.,]\d{3})+$/', $text) === 1) {
            $text = str_replace(['.', ','], '', $text);
        } else {
            $text = str_replace(',', '.', $text);
        }

        return preg_match('/^\d{1,12}(\.\d+)?$/', $text) === 1 ? Decimal::of($text) : null;
    }

    /**
     * El chat de cada enlace que puede abrir quien pregunta (ID interno).
     *
     * @param  list<PaymentLink>  $links
     * @return array<string, string>
     */
    private function chats(array $links, string $userId, bool $seesAll): array
    {
        $contacts = array_values(array_unique(array_filter(array_map(fn (PaymentLink $l) => $l->contact_id, $links))));
        if ($contacts === []) {
            return [];
        }
        $rows = $this->inbox->visible(Conversation::query()->whereIn('contact_id', $contacts), $userId, $seesAll)
            ->orderByRaw('last_message_at IS NULL')->orderByDesc('last_message_at')->orderByDesc('id')->get(['id', 'contact_id']);
        $latest = [];
        $visible = [];
        foreach ($rows as $c) {
            $latest[(string) $c->contact_id] ??= $c->id;
            $visible[$c->id] = true;
        }
        $out = [];
        foreach ($links as $l) {
            $id = $l->conversation_id !== null && isset($visible[$l->conversation_id]) ? $l->conversation_id : ($latest[$l->contact_id ?? ''] ?? null);
            if ($id !== null) {
                $out[$l->id] = $id;
            }
        }

        return $out;
    }
}
