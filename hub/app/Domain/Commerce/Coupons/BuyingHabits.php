<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Coupons;

use App\Analytics\Semantic\OrderMoney;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Cómo compra cada persona hasta un momento (0.94.0): cuántas compras hizo, cuántas pagó completas, cuándo fue la última y cuánto suelen
 * valer. Es lo que mira `NeedRule`.
 *
 * - **Pedidos** pagados de la tienda. Los cancelados, los fallidos y los devueltos no cuentan. Completo es sin cupón, sin rebaja y sin
 *   ningún producto a precio de oferta: con toda la tienda en promoción, nadie «compra sin descuento».
 * - **Cotizaciones** aceptadas y pagadas: completas si no llevaban descuento.
 * - **Citas** pagadas al agendar: siempre van al precio del servicio.
 * - **Lo que no dice si hubo descuento** (un cobro suelto por enlace, un paquete de sesiones, una cita atendida sin cobro en línea) solo
 *   cuenta para saber que la persona es cliente y cuándo vino por última vez.
 *
 * Por grupos de personas y con pocas consultas: sirve igual para una revisión de 3.000 que para una lista de 100.000.
 */
final class BuyingHabits
{
    /** Estados de un pedido pagado que no son venta. */
    private const NOT_SALES = ['cancelled', 'failed', 'refunded', 'trash'];

    /** Lo que puede moverse un precio de oferta por los redondeos. */
    private const ROUNDING = '0.02';

    /** @var array<string, bool> si el negocio tiene algo en cada tabla de servicios */
    private array $has = [];

    public function __construct(private readonly string $workspaceId) {}

    /** El de una sola persona; null si no ha comprado. */
    public static function one(string $workspaceId, string $contactId, ?CarbonImmutable $asOf = null): ?BuyingHabit
    {
        return (new self($workspaceId))->of([$contactId], $asOf ?? CarbonImmutable::now())[$contactId] ?? null;
    }

    /**
     * @param  list<string>  $contactIds
     * @return array<string, BuyingHabit> por persona; quien no ha comprado no está
     */
    public function of(array $contactIds, CarbonImmutable $asOf): array
    {
        if ($contactIds === []) {
            return [];
        }
        $at = $asOf->utc()->toDateTimeString();
        /** @var array<string, array{known: int, full: int, last: string, tickets: list<array{0: float, 1: int}>, shipping: list<array{0: float, 1: int}>}> $people */
        $people = [];
        foreach ([$this->orders($contactIds, $at), ...$this->services($contactIds, $at)] as $query) {
            foreach ($query->get() as $row) {
                $id = (string) $row->contact_id;
                $person = $people[$id] ?? ['known' => 0, 'full' => 0, 'last' => '', 'tickets' => [], 'shipping' => []];
                $full = (int) $row->full;
                $person['known'] += (int) $row->known;
                $person['full'] += $full;
                $person['last'] = max($person['last'], (string) $row->last);
                if ($full > 0 && $row->ticket !== null) {
                    $person['tickets'][] = [(float) $row->ticket, $full];
                }
                if ($full > 0 && isset($row->shipping)) {
                    $person['shipping'][] = [(float) $row->shipping, $full];
                }
                $people[$id] = $person;
            }
        }

        return array_map(fn (array $p): BuyingHabit => new BuyingHabit(
            $p['known'], $p['full'], max(0, (int) floor(CarbonImmutable::parse($p['last'], 'UTC')->diffInDays($asOf))), self::average($p['tickets']), self::average($p['shipping']),
        ), $people);
    }

    /** @param  list<string>  $ids */
    private function orders(array $ids, string $at): Builder
    {
        // Sin subtotal (pedidos de una importación vieja) vale el total sin el envío ni los impuestos.
        $amount = 'CASE WHEN o.subtotal > 0 THEN o.subtotal ELSE GREATEST(o.total - o.shipping - o.tax, 0) END';
        // Los renglones van sin impuestos y el precio de la ficha puede llevarlos: se compara de las dos formas.
        $tax = 'CASE WHEN o.tax > 0 AND o.subtotal - o.discount + o.shipping > 0 THEN 1 + o.tax / (o.subtotal - o.discount + o.shipping) ELSE 1 END';
        $offer = "LEAST(ABS(i.unit_price - p.sale_price), ABS(i.unit_price * ({$tax}) - p.sale_price)) <= p.sale_price * ".self::ROUNDING;
        $regular = "LEAST(ABS(i.unit_price - p.regular_price), ABS(i.unit_price * ({$tax}) - p.regular_price)) <= p.regular_price * ".self::ROUNDING;
        $onSale = "EXISTS (SELECT 1 FROM order_items i JOIN products p ON p.id = i.product_id AND p.workspace_id = o.workspace_id
            WHERE i.order_id = o.id AND p.sale_price > 0 AND p.regular_price > p.sale_price AND {$offer} AND NOT ({$regular}))";
        $full = "(o.discount <= 0 AND COALESCE(JSON_LENGTH(o.coupon_codes), 0) = 0 AND NOT {$onSale})";
        $orders = DB::table('orders as o')->where('o.workspace_id', $this->workspaceId)->whereIn('o.contact_id', $ids)->where('o.is_paid', true)->whereNotIn('o.status', self::NOT_SALES)
            ->whereRaw('COALESCE(o.paid_at, o.created_at) <= ?', [$at])->whereRaw('(o.total > 0 OR o.discount > 0)')->whereRaw('(o.refunded <= 0 OR o.refunded < o.total)')
            ->selectRaw("o.contact_id, COALESCE(o.paid_at, o.created_at) AS bought_at, {$full} AS paid_full, ".OrderMoney::sql($amount, 'o').' AS amount, '.OrderMoney::sql('o.shipping', 'o').' AS shipping');

        return DB::query()->fromSub($orders, 'b')->groupBy('b.contact_id')->selectRaw('b.contact_id, COUNT(*) AS known, SUM(b.paid_full) AS full, MAX(b.bought_at) AS last,
            AVG(CASE WHEN b.paid_full THEN b.amount END) AS ticket, AVG(CASE WHEN b.paid_full THEN b.shipping END) AS shipping');
    }

    /**
     * Lo que se cobró fuera de la tienda.
     *
     * @param  list<string>  $ids
     * @return list<Builder>
     */
    private function services(array $ids, string $at): array
    {
        $from = fn (string $table): Builder => DB::table($table.' as t')->where('t.workspace_id', $this->workspaceId)->whereIn('t.contact_id', $ids)->groupBy('t.contact_id');
        $money = 'CASE WHEN t.currency = (SELECT w.currency FROM workspaces w WHERE w.id = t.workspace_id) THEN %s END';
        $out = [];
        if ($this->has('payment_links')) {
            // Una cotización que se pagó en partes es una sola compra: cuenta desde su primer pago.
            $paid = DB::table('payment_links')->where('workspace_id', $this->workspaceId)->whereIn('contact_id', $ids)->where('status', 'paid')->whereNotNull('counts_in')
                ->whereNotNull('sales_quote_id')->where('paid_at', '<=', $at)->groupBy('sales_quote_id')->selectRaw('sales_quote_id, MIN(paid_at) AS paid_at');
            $out[] = $from('sales_quotes')->joinSub($paid, 'p', 'p.sales_quote_id', '=', 't.id')->where('t.status', 'accepted')->where('t.is_template', false)
                ->selectRaw('t.contact_id, COUNT(*) AS known, SUM(t.saved <= 0) AS full, MAX(p.paid_at) AS last, AVG(CASE WHEN t.saved <= 0 THEN '.sprintf($money, 't.subtotal').' END) AS ticket');
            $out[] = $from('payment_links')->where('t.status', 'paid')->whereNotNull('t.counts_in')->whereNull('t.sales_quote_id')->whereNull('t.booking_id')->whereNull('t.balance_for')
                ->where('t.paid_at', '<=', $at)->selectRaw('t.contact_id, 0 AS known, 0 AS full, MAX(t.paid_at) AS last, NULL AS ticket');
        }
        if ($this->has('package_purchases')) {
            $out[] = $from('package_purchases')->whereNotNull('t.paid_at')->where('t.paid_at', '<=', $at)->whereNull('t.refunded_at')
                ->selectRaw('t.contact_id, 0 AS known, 0 AS full, MAX(t.paid_at) AS last, NULL AS ticket');
        }
        if ($this->has('appointments')) {
            // Pagada al agendar es una compra completa; una que solo se atendió dice que la persona vino, no lo que pagó.
            $paid = "t.payment_status = 'paid' AND t.package_purchase_id IS NULL";
            $out[] = $from('appointments')->whereNotIn('t.status', ['cancelled', 'no_show'])->where(fn ($q) => $q->whereRaw($paid)->orWhere('t.status', 'completed'))
                ->whereRaw('LEAST(t.starts_at, t.created_at) <= ?', [$at])->selectRaw("t.contact_id, SUM({$paid}) AS known, SUM({$paid}) AS full, MAX(LEAST(t.starts_at, ?)) AS last,
                    AVG(CASE WHEN {$paid} THEN ".sprintf($money, 'COALESCE(t.total, t.price)').' END) AS ticket', [$at]);
        }

        return $out;
    }

    private function has(string $table): bool
    {
        return $this->has[$table] ??= DB::table($table)->where('workspace_id', $this->workspaceId)->exists();
    }

    /** @param  list<array{0: float, 1: int}>  $parts  promedio y cuántas compras lo forman */
    private static function average(array $parts): ?float
    {
        $n = array_sum(array_column($parts, 1));

        return $n === 0 ? null : array_sum(array_map(fn (array $p): float => $p[0] * $p[1], $parts)) / $n;
    }
}
