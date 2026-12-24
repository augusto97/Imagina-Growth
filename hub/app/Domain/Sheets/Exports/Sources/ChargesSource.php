<?php

declare(strict_types=1);

namespace App\Domain\Sheets\Exports\Sources;

use App\Domain\Payments\Actions\ReportShortPayment;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Payments\Queries\ChargeList;
use App\Domain\Payments\Support\PaymentTexts;
use App\Domain\Sheets\Exports\ExportRecord;
use App\Domain\Sheets\Exports\ExportScope;
use App\Domain\Workspaces\Models\User;
use Illuminate\Support\Facades\DB;

/** Los cobros por enlace, como en Cobros: los que se mandaron desde esa fecha y los que se pagaron desde esa fecha aunque sean de antes. */
final class ChargesSource extends ExportSource
{
    public function columns(ExportScope $scope): array
    {
        $foreign = PaymentLink::query()->where('currency', '<>', $scope->currency())->exists();
        $decimals = $foreign ? 2 : self::decimals($scope->currency());
        $deposits = PaymentLink::query()->whereIn('kind', ['deposit', PaymentLink::BALANCE])->exists();

        return [
            self::column('created_at', 'datetime', true, title: 'sent_at'),
            ...array_values(self::personColumns('customer', email: false)),
            self::column('concept', 'text', true),
            self::column('kind', 'text', $deposits, title: 'charge_kind'),
            self::column('amount', 'money', true, $decimals, 'value'),
            self::column('currency', 'text', $foreign),
            self::column('status', 'text', true),
            self::column('received', 'money', true, $decimals),
            self::column('missing', 'money', false, $decimals),
            self::column('paid_at', 'datetime', true),
            self::column('method', 'text', true),
            self::column('refunded', 'money', false, $decimals),
            self::column('expires_at', 'datetime'),
            self::column('sent_by'),
            self::column('payment_id'),
        ];
    }

    public function values(ExportScope $scope, array $ids): array
    {
        $charges = PaymentLink::query()->whereIn('id', $ids['charge'] ?? [])->get();
        $people = self::people($charges->pluck('contact_id'));
        $users = User::query()->whereIn('id', $charges->pluck('created_by')->filter()->unique()->values()->all())->pluck('name', 'id')->all();
        $out = [];
        foreach ($charges as $c) {
            $by = ChargeList::sentBy($c, $users);
            $out[$c->id] = new ExportRecord([
                'created_at' => self::time($scope, $c->created_at),
                ...self::person($people[(string) $c->contact_id] ?? null),
                'concept' => $c->concept,
                'kind' => (string) match ($c->kind) {
                    'deposit' => __('Anticipo'), PaymentLink::BALANCE => __('Saldo'), default => __('Pago')
                },
                'amount' => self::money($c->amount),
                'currency' => strtoupper($c->currency),
                'status' => self::word('sheets.charge', $c->overdue() ? 'expired' : $c->status),
                'received' => self::money($c->paid_amount ?? $c->received_amount),
                'missing' => $c->received_amount !== null && $c->status !== 'paid' ? self::money(ReportShortPayment::missing($c)) : null,
                'paid_at' => self::time($scope, $c->paid_at),
                'method' => $c->payment_method !== null ? PaymentTexts::method($c->payment_method) : ($c->paid_at !== null ? PaymentTexts::provider($c->provider) : null),
                'refunded' => self::money($c->status === 'refunded' ? $c->paid_amount : $c->refunded_amount),
                'expires_at' => self::time($scope, $c->expires_at),
                'sent_by' => match ($by['kind']) {
                    'user' => $by['name'], 'ai' => (string) __('El agente con IA'), 'api' => (string) __('Otro sistema'),
                    'booking', 'chat_booking' => (string) ($c->package_purchase_id !== null ? __('Compra de un paquete') : __('Reserva de cita')), default => null,
                },
                'payment_id' => $c->provider !== PaymentLink::MANUAL ? $c->provider_payment_id : null,
            ], $c->contact_id, $scope->reaches($c->created_at) || $scope->reaches($c->paid_at));
        }

        return $out;
    }

    protected function parts(ExportScope $scope): array
    {
        // Pagarse es lo más nuevo que le pasa a un cobro: por esa fecha entra uno que se mandó antes.
        return [['record' => 'charge', 'query' => DB::table('payment_links')->where('payment_links.workspace_id', $scope->workspace->id), 'id' => 'payment_links.id',
            'at' => 'GREATEST(payment_links.created_at, COALESCE(payment_links.paid_at, payment_links.created_at))', 'contact' => 'payment_links.contact_id']];
    }
}
