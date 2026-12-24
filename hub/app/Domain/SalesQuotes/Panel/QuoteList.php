<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Panel;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Queries\ContactSearch;
use App\Domain\Payments\Queries\ChargeList;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\SalesQuotes\QuoteDesk;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use App\Support\Money\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Embudo → Cotizaciones (0.92.0, docs/diseno/venta-en-el-chat.md §2.4): las que puede ver quien la abre (`QuoteAccess`), por estado, con cuántas son y
 * cuánto suman. Las cifras salen de una sola consulta con los mismos filtros de la lista, **por moneda**: cada una es la suma de las filas que se ven
 * al tocarla.
 *
 * Lo que está por hacer (los borradores y las que esperan respuesta) sale completo. El periodo es para mirar hacia atrás: las aceptadas por el día en
 * que las aceptaron, las rechazadas por el día en que dijeron que no y las que vencieron por su último día.
 *
 * @phpstan-type Filters array{state: string, period: string, q: string, owner: string|null}
 * @phpstan-type Sum array{count: int, amounts: list<array{currency: string, amount: string}>}
 */
final class QuoteList
{
    /** `waiting` son `sent` y `viewed`; `expiring`, las que esperan respuesta y valen solo hasta hoy o mañana. */
    public const STATES = ['waiting', 'expiring', 'sent', 'viewed', 'draft', 'accepted', 'declined', 'expired', 'cancelled', 'all'];

    /** Este mes, los últimos días o todo. */
    public const PERIODS = ['month', '90', '365', 'all'];

    public const PER_PAGE = 30;

    /** El estado de hoy: la que venció hace un minuto ya está vencida, aunque su fila todavía diga «enviada». */
    private const STATE = "(CASE WHEN sales_quotes.status IN ('sent', 'viewed') AND sales_quotes.expires_at <= ? THEN 'expired' ELSE sales_quotes.status END)";

    /** Cuándo llegó a ese estado: con esto se mide el periodo y se ordena. */
    private const AT = "(CASE WHEN sales_quotes.status = 'accepted' THEN sales_quotes.accepted_at WHEN sales_quotes.status = 'declined' THEN sales_quotes.declined_at "
        ."WHEN sales_quotes.status = 'expired' OR (sales_quotes.status IN ('sent', 'viewed') AND sales_quotes.expires_at <= ?) THEN sales_quotes.expires_at "
        ."WHEN sales_quotes.status IN ('draft', 'cancelled') THEN sales_quotes.updated_at ELSE COALESCE(sales_quotes.last_viewed_at, sales_quotes.sent_at) END)";

    private const TODO = ['draft', 'sent', 'viewed'];

    public function __construct(private readonly QuotePresenter $show) {}

    /**
     * @param  Filters  $filters
     * @return array{data: list<array<string, mixed>>, next_page: int|null, totals: array<string, Sum>, month: Sum, any: bool, people: list<array{id: string, name: string}>, currency: string}
     */
    public function page(Workspace $ws, array $filters, int $page): array
    {
        $rows = $this->filtered($ws, $filters)->offset(($page - 1) * self::PER_PAGE)->limit(self::PER_PAGE + 1)->get()->all();
        $more = count($rows) > self::PER_PAGE;
        $totals = $this->totals($ws, $filters);

        return [
            'data' => $this->show->rows(array_values(array_slice($rows, 0, self::PER_PAGE))),
            'next_page' => $more ? $page + 1 : null,
            'totals' => $totals,
            // Lo aceptado en el mes se muestra siempre, con cualquier periodo.
            'month' => $filters['period'] === 'month' ? $totals['accepted'] : $this->totals($ws, ['period' => 'month'] + $filters)['accepted'],
            'any' => $rows !== [] || $totals['all']['count'] > 0 || QuoteAccess::visible()->exists(),
            'people' => $page === 1 ? $this->people() : [],
            'currency' => strtoupper($ws->currency ?: 'COP'),
        ];
    }

    /**
     * @param  Filters  $filters
     * @return Builder<SalesQuote>
     */
    private function filtered(Workspace $ws, array $filters): Builder
    {
        $now = now();
        $query = $this->base($ws, $filters);
        match ($filters['state']) {
            'all' => null,
            'waiting' => $query->whereIn('status', SalesQuote::WAITING)->where('expires_at', '>', $now),
            'expiring' => $query->whereIn('status', SalesQuote::WAITING)->where('expires_at', '>', $now)->where('valid_until', '<=', $this->tomorrow($ws)),
            'expired' => $query->where(fn (Builder $w) => $w->where('status', 'expired')->orWhere(fn (Builder $x) => $x->whereIn('status', SalesQuote::WAITING)->where('expires_at', '<=', $now))),
            'sent', 'viewed' => $query->where('status', $filters['state'])->where('expires_at', '>', $now),
            default => $query->where('status', $filters['state']),
        };

        // La que se vence antes va primero si se están viendo esas; en lo demás, lo último que pasó.
        return $filters['state'] === 'expiring' ? $query->orderBy('expires_at')->orderByDesc('sales_quotes.id') : $query->orderByRaw(self::AT.' DESC', [$now])->orderByDesc('sales_quotes.id');
    }

    /**
     * Todo lo que no es el estado: quién la puede ver, de quién es, lo que se busca y el periodo.
     *
     * @param  Filters  $filters
     * @return Builder<SalesQuote>
     */
    private function base(Workspace $ws, array $filters): Builder
    {
        $query = QuoteAccess::visible();
        $owner = $filters['owner'] !== null ? PrefixedId::decode(User::ID_PREFIX, $filters['owner']) : null;
        if ($filters['owner'] !== null) {
            $query->whereRaw('COALESCE(sales_quotes.owner_id, sales_quotes.created_by) = ?', [$owner ?? '']);
        }
        self::search($query, $ws, trim($filters['q']));
        $since = $this->since($ws, $filters['period']);
        if ($since !== null) {
            $query->where(fn (Builder $w) => $w->whereRaw(self::STATE.' IN (?, ?, ?)', [now(), ...self::TODO])->orWhereRaw(self::AT.' >= ?', [now(), $since->utc()]));
        }

        return $query;
    }

    /**
     * Cuántas hay en cada estado y cuánto suman, en una consulta.
     *
     * @param  Filters  $filters
     * @return array<string, Sum>
     */
    private function totals(Workspace $ws, array $filters): array
    {
        $tomorrow = $this->tomorrow($ws);
        $rows = $this->base($ws, $filters)->toBase()->selectRaw(self::STATE.' AS state, currency, COUNT(*) AS n, COALESCE(SUM(total), 0) AS amount, SUM(valid_until <= ?) AS soon, COALESCE(SUM(IF(valid_until <= ?, total, 0)), 0) AS soon_amount',
            [now(), $tomorrow, $tomorrow])->groupBy('state', 'currency')->orderBy('currency')->get();
        $sums = array_fill_keys(self::STATES, []);
        foreach ($rows as $r) {
            $state = (string) $r->state;
            $waiting = in_array($state, SalesQuote::WAITING, true);
            foreach ([$state, 'all', ...($waiting ? ['waiting'] : [])] as $key) {
                self::add($sums[$key], (string) $r->currency, (int) $r->n, (string) $r->amount);
            }
            if ($waiting && (int) $r->soon > 0) {
                self::add($sums['expiring'], (string) $r->currency, (int) $r->soon, (string) $r->soon_amount);
            }
        }

        return array_map(fn (array $by): array => [
            'count' => array_sum(array_column($by, 'count')),
            'amounts' => array_values(array_map(fn (string $currency, array $sum): array => ['currency' => $currency, 'amount' => $sum['amount']], array_keys($by), $by)),
        ], $sums);
    }

    /** @param array<string, array{count: int, amount: string}> $by */
    private static function add(array &$by, string $currency, int $count, string $amount): void
    {
        $by[$currency] = ['count' => ($by[$currency]['count'] ?? 0) + $count, 'amount' => Decimal::add($by[$currency]['amount'] ?? '0.00', $amount)];
    }

    /**
     * La persona (nombre, correo o teléfono), el nombre de la cotización, su número («1042» o «#1042») o su valor.
     *
     * @param  Builder<SalesQuote>  $query
     */
    private static function search(Builder $query, Workspace $ws, string $q): void
    {
        if ($q === '') {
            return;
        }
        $people = Contact::query()->select('id');
        ContactSearch::apply($people, $ws, $q);
        $number = preg_match('/^(?:n[.º°o]*\s*|#\s*)?(\d{1,9})$/iu', $q, $m) === 1 ? (int) $m[1] : null;
        $amount = ChargeList::amount($q);
        $query->where(fn (Builder $w) => $w->whereIn('contact_id', $people)->orWhere('title', 'like', '%'.addcslashes($q, '%_\\').'%')
            ->when($number !== null, fn (Builder $x) => $x->orWhere('number', $number))
            ->when($amount !== null, fn (Builder $x) => $x->orWhere('total', $amount)));
    }

    /** @return list<array{id: string, name: string}> quienes tienen alguna a su nombre, para filtrar; con uno solo no hay nada que elegir */
    private function people(): array
    {
        $ids = QuoteAccess::visible()->toBase()->selectRaw('DISTINCT COALESCE(owner_id, created_by) AS id')->pluck('id')->filter()->values()->all();

        return count($ids) < 2 ? [] : array_values(User::query()->whereIn('id', $ids)->orderBy('name')->get(['id', 'name'])->map(fn (User $u): array => ['id' => $u->publicId(), 'name' => $u->name])->all());
    }

    private function since(Workspace $ws, string $period): ?CarbonImmutable
    {
        $today = CarbonImmutable::now(QuoteDesk::timezoneOf($ws))->startOfDay();

        return match ($period) {
            'all' => null,
            'month' => $today->startOfMonth(),
            default => $today->subDays((int) $period),
        };
    }

    private function tomorrow(Workspace $ws): string
    {
        return CarbonImmutable::now(QuoteDesk::timezoneOf($ws))->addDay()->toDateString();
    }
}
