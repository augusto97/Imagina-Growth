<?php

declare(strict_types=1);

namespace App\Domain\Sheets\Exports\Sources;

use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Commerce\Models\Order;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Payments\Support\PaymentTexts;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Sheets\Exports\ExportColumn;
use App\Domain\Sheets\Exports\ExportRecord;
use App\Domain\Sheets\Exports\ExportScope;
use App\Support\Money\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder as Query;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Las ventas, con la misma regla de Resultados (`MoneyGenerated`): los pedidos pagados, los clientes interesados que ganó el equipo y los
 * cobros por enlace, cada uno en la fecha en que entró el dinero. Sumar «Valor» en la hoja da lo mismo que ver Ventas en la app: una que
 * dejó de contar (se devolvió, se canceló, se reabrió) queda en cero y su estado dice por qué.
 */
final class SalesSource extends ExportSource
{
    public function columns(ExportScope $scope): array
    {
        $orders = Order::query()->where('is_paid', true)->exists();
        $others = Lead::query()->whereNotNull('won_at')->exists() || PaymentLink::query()->where('status', 'paid')->exists();
        $foreign = Order::query()->where('currency', '<>', $scope->currency())->exists();
        $returned = Order::query()->where('is_paid', true)->where('refunded', '>', 0)->exists()
            || PaymentLink::query()->where(fn (Query $q) => $q->where('status', 'refunded')->orWhere('refunded_amount', '>', 0))->exists();
        $decimals = self::decimals($scope->currency());

        return [
            self::column('sold_at', 'datetime', true),
            self::column('kind', 'text', $orders && $others),
            self::column('number', 'text', $orders),
            ...array_values(self::personColumns('customer')),
            self::column('detail', 'text', true),
            $foreign ? new ExportColumn('value', (string) __('sheets.columns.value_in', ['currency' => $scope->currency()]), 'money', true, $decimals) : self::column('value', 'money', true, $decimals),
            self::column('charged', 'money', $foreign, 2),
            self::column('currency', 'text', $foreign),
            self::column('status', 'text', true),
            self::column('refunded', 'money', $returned, $decimals),
            self::column('method', 'text', $orders),
            self::column('coupon'),
            self::column('origin', 'text', true),
            self::column('url'),
        ];
    }

    public function values(ExportScope $scope, array $ids): array
    {
        $orders = Order::query()->whereIn('id', $ids['order'] ?? [])->get();
        $leads = Lead::query()->whereIn('id', $ids['lead'] ?? [])->get();
        $charges = PaymentLink::query()->whereIn('id', $ids['charge'] ?? [])->get();
        $people = self::people([...$orders->pluck('contact_id'), ...$leads->pluck('contact_id'), ...$charges->pluck('contact_id')]);
        $origins = Lead::query()->whereIn('id', $charges->pluck('lead_id')->filter()->unique()->values()->all())->pluck('origin', 'id')->all();
        $items = self::items($scope, $ids['order'] ?? []);
        $counts = $this->counting($scope, $ids);
        $currency = $scope->currency();
        $out = [];
        foreach ($orders as $order) {
            $counted = isset($counts[$order->id]);
            $total = self::money($order->total);
            $worth = self::money($order->total_ws);
            $rate = $total !== null && $total != 0 && $worth !== null ? $worth / $total : 1;
            $refunded = $order->status === 'refunded' ? $total : self::money($order->refunded);
            $out[$order->id] = new ExportRecord([
                'sold_at' => self::time($scope, $order->paid_at ?? $order->created_at),
                'kind' => (string) __('sheets.sale.order'),
                'number' => (string) (($order->getAttribute('number') ?? '') !== '' ? $order->getAttribute('number') : $order->external_id),
                ...self::person($people[(string) $order->contact_id] ?? null),
                'detail' => $items[$order->id] ?? null,
                'value' => $counted ? $worth : 0,
                'charged' => $total,
                'currency' => strtoupper((string) $order->getAttribute('currency')),
                // `trash`: la tienda lo borró, o es de una tienda que el negocio quitó de sus ventas (`RecountSiteSales`).
                'status' => $order->status === 'trash' ? (string) __($order->getAttribute('excluded_status') === null ? 'sheets.sale.deleted' : 'sheets.sale.excluded') : self::word('imagina_base.order_status', $order->status),
                'refunded' => (float) $refunded > 0 ? self::money((string) round($refunded * $rate, 2)) : null,
                'method' => $order->getAttribute('payment_method_title'),
                'coupon' => implode(', ', (array) $order->coupon_codes) ?: null,
                'origin' => self::channel($order->getAttribute('channel_last') ?? $order->getAttribute('channel_first')),
                'url' => $order->contact_id !== null ? $scope->url('contactos/ct_'.$order->contact_id) : null,
            ], $order->contact_id, $counted && $scope->reaches($order->paid_at));
        }
        foreach ($leads as $lead) {
            $counted = isset($counts[$lead->id]);
            $before = $lead->last_win['at'] ?? null;
            $at = $lead->won_at ?? ($before !== null ? CarbonImmutable::parse($before) : null);
            $out[$lead->id] = new ExportRecord([
                'sold_at' => self::time($scope, $at),
                'kind' => (string) __('sheets.sale.lead'),
                ...self::person($people[$lead->contact_id] ?? null),
                'detail' => $lead->service,
                'value' => $counted ? self::money($lead->value_ws) ?? 0 : 0,
                'charged' => self::money($lead->value_ws),
                'currency' => $currency,
                'status' => (string) match (true) {
                    $counted => __('Ganado'), $lead->won_order_id !== null => __('sheets.sale.in_order'), $lead->won_by_payment => __('sheets.sale.in_payments'),
                    $lead->lost_at !== null => __('Perdido'), default => __('sheets.sale.reopened'),
                },
                'origin' => self::word('imagina_base.origin', $lead->origin),
                'url' => $scope->url('leads?lead='.$lead->publicId()),
            ], $lead->contact_id, $counted && $scope->reaches($lead->won_at));
        }
        foreach ($charges as $charge) {
            $counted = isset($counts[$charge->id]);
            $out[$charge->id] = new ExportRecord([
                'sold_at' => self::time($scope, $charge->paid_at ?? $charge->created_at),
                'kind' => (string) __('sheets.sale.charge'),
                ...self::person($people[(string) $charge->contact_id] ?? null),
                'detail' => $charge->concept,
                'value' => $counted ? self::money($charge->paid_amount ?? $charge->amount) : 0,
                'charged' => self::money($charge->paid_amount ?? $charge->amount),
                'currency' => strtoupper($charge->currency),
                'status' => (string) match (true) {
                    $counted => __('Pagado'), $charge->status === 'refunded' => __('Devuelto'), $charge->status === 'paid' => __('sheets.sale.in_lead'), default => __('sheets.sale.uncounted'),
                },
                'refunded' => self::money($charge->status === 'refunded' ? $charge->paid_amount : $charge->refunded_amount),
                'method' => $charge->payment_method !== null ? PaymentTexts::method($charge->payment_method) : PaymentTexts::provider($charge->provider),
                'origin' => self::word('imagina_base.origin', $origins[(string) $charge->lead_id] ?? null) ?? ($charge->created_via === 'booking' ? self::word('imagina_base.origin', 'booking') : null),
                'url' => $charge->contact_id !== null ? $scope->url('contactos/ct_'.$charge->contact_id) : null,
            ], $charge->contact_id, $counted && $scope->reaches($charge->paid_at));
        }

        return $out;
    }

    protected function parts(ExportScope $scope): array
    {
        [$orders, $leads, $charges] = $this->sold($scope, $scope->since);

        return [
            ['record' => 'order', 'query' => $orders, 'id' => 'o.id', 'at' => 'o.paid_at', 'contact' => 'o.contact_id'],
            ['record' => 'lead', 'query' => $leads, 'id' => 'leads.id', 'at' => 'leads.won_at', 'contact' => 'leads.contact_id'],
            ['record' => 'charge', 'query' => $charges, 'id' => 'p.id', 'at' => 'p.paid_at', 'contact' => 'p.contact_id'],
        ];
    }

    /**
     * Las tres partes de «Ventas» desde una fecha: la regla es de `MoneyGenerated`, aquí no se repite.
     *
     * @return array{0: Builder, 1: Builder, 2: Builder}
     */
    private function sold(ExportScope $scope, CarbonImmutable $since): array
    {
        [$ws, $until] = [$scope->workspace->id, CarbonImmutable::parse('2037-12-31', 'UTC')];

        return [MoneyGenerated::paidOrders($ws, $since, $until, 'o'), MoneyGenerated::wonLeads($ws, $since, $until), MoneyGenerated::linkCharges($ws, $since, $until, 'p')];
    }

    /**
     * Cuáles cuentan hoy como venta.
     *
     * @param  array<string, list<string>>  $ids
     * @return array<string, true>
     */
    private function counting(ExportScope $scope, array $ids): array
    {
        [$orders, $leads, $charges] = $this->sold($scope, CarbonImmutable::parse('1971-01-01', 'UTC'));
        $found = [];
        foreach ([[$orders, 'o.id', $ids['order'] ?? []], [$leads, 'leads.id', $ids['lead'] ?? []], [$charges, 'p.id', $ids['charge'] ?? []]] as [$query, $column, $wanted]) {
            foreach ($wanted === [] ? [] : $query->whereIn($column, $wanted)->pluck($column) as $id) {
                $found[(string) $id] = true;
            }
        }

        return $found;
    }

    /**
     * «2 × Camiseta azul, 1 × Gorra», en el orden del pedido.
     *
     * @param  list<string>  $orderIds
     * @return array<string, string>
     */
    private static function items(ExportScope $scope, array $orderIds): array
    {
        $out = [];
        foreach ($orderIds === [] ? [] : DB::table('order_items')->where('workspace_id', $scope->workspace->id)->whereIn('order_id', $orderIds)->orderBy('order_id')->orderBy('id')->get(['order_id', 'name', 'qty']) as $row) {
            $out[(string) $row->order_id][] = rtrim(rtrim(Decimal::of((string) $row->qty), '0'), '.').' × '.trim((string) $row->name);
        }

        return array_map(fn (array $lines): string => implode(', ', $lines), $out);
    }
}
