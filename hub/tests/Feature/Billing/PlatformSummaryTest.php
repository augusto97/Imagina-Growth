<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Resumen del negocio en la consola de Plataforma (0.34.0, revisión de módulos A14, modulos.md M21): clientes por estado
 * de cobro, negocios abiertos y cerrados, lo que se factura al mes según los planes y lo que falta por cobrar.
 */

beforeEach(function () {
    $this->travelTo(now()->setDate(2027, 1, 12)->setTime(10, 0));
    $this->artisan('igr:plans:sync')->assertSuccessful();
    $this->admin = $this->userWith2fa(['is_platform_admin' => true]);
});

function invoiceRow(string $account, string $status, float $total, string $currency, ?string $paidAt = null): void
{
    DB::table('billing_invoices')->insert([
        'id' => strtoupper((string) Str::ulid()), 'account_id' => $account, 'number' => 'IGR-2027-'.Str::random(6), 'period' => '2027-01-01',
        'lines' => '[]', 'total' => $total, 'currency' => $currency, 'status' => $status, 'paid_at' => $paidAt, 'created_at' => now(), 'updated_at' => now(),
    ]);
}

it('suma clientes, cobro, lo del mes por moneda y lo que falta por cobrar', function () {
    // Colombia, plan Conversaciones, activa, dos negocios abiertos y uno cerrado: 2 × 239.000 COP.
    $co = $this->workspaceFor($this->userWith2fa(), 'Tienda CO');
    $second = $this->workspaceFor($this->userWith2fa(), 'Sede norte');
    $closed = $this->workspaceFor($this->userWith2fa(), 'Cerrado');
    DB::table('workspaces')->whereIn('id', [$second->id, $closed->id])->update(['account_id' => $co->account_id]);
    DB::table('workspaces')->where('id', $closed->id)->update(['status' => 'closed', 'closed_at' => now(), 'purge_at' => now()->addDays(60)]);
    DB::table('accounts')->where('id', $co->account_id)->update(['country' => 'CO', 'plan_id' => 'conversaciones', 'billing_status' => 'active']);

    // México, Tienda · Inicio, en gracia: 49 USD.
    $mx = $this->workspaceFor($this->userWith2fa(), 'Tienda MX');
    DB::table('accounts')->where('id', $mx->account_id)->update(['country' => 'MX', 'plan_id' => 'tienda_inicio', 'billing_status' => 'grace']);
    // Suspendida y de prueba: no suman al mes.
    $sus = $this->workspaceFor($this->userWith2fa(), 'Suspendida');
    DB::table('accounts')->where('id', $sus->account_id)->update(['country' => 'CO', 'plan_id' => 'conversaciones', 'billing_status' => 'suspended']);
    $trial = $this->workspaceFor($this->userWith2fa(), 'Prueba');
    DB::table('accounts')->where('id', $trial->account_id)->update(['type' => 'agency', 'country' => 'CO', 'plan_id' => null, 'billing_status' => 'trial', 'created_at' => now()->subMonths(2)]);

    invoiceRow($co->account_id, 'sent', 239000, 'COP');
    invoiceRow($sus->account_id, 'overdue', 239000, 'COP');
    invoiceRow($mx->account_id, 'paid', 49, 'USD', now()->subDays(3)->toDateTimeString());
    invoiceRow($mx->account_id, 'paid', 49, 'USD', now()->subMonth()->toDateTimeString());

    $res = $this->actingAs($this->admin)->getJson('/api/platform/summary')->assertOk();

    // Las cuentas del administrador y de los dueños de prueba también cuentan: se compara con lo que hay en la base.
    $accounts = DB::table('accounts')->count();
    expect($res->json('clients.total'))->toBe($accounts)
        ->and($res->json('clients.agencies'))->toBe(1)
        ->and($res->json('clients.without_plan'))->toBe($accounts - 3)
        ->and($res->json('billing.grace'))->toBe(1)
        ->and($res->json('billing.suspended'))->toBe(1)
        ->and($res->json('billing.trial'))->toBe(1)
        ->and($res->json('workspaces.closed'))->toBe(1)
        ->and($res->json('monthly'))->toBe([
            ['currency' => 'COP', 'amount' => '478000.00', 'accounts' => 1],
            ['currency' => 'USD', 'amount' => '49.00', 'accounts' => 1],
        ])
        ->and($res->json('open_invoices.count'))->toBe(2)
        ->and($res->json('open_invoices.overdue'))->toBe(1)
        ->and($res->json('open_invoices.by_currency'))->toBe([['currency' => 'COP', 'amount' => '478000.00']])
        ->and($res->json('paid_this_month'))->toBe([['currency' => 'USD', 'amount' => '49.00']])
        ->and($res->json('month'))->toBe('2027-01');

    // La factura sugerida tampoco cobra el negocio cerrado.
    $draft = $this->actingAs($this->admin)->getJson('/api/platform/accounts/'.$co->account->publicId().'/invoice-draft')->assertOk();
    expect($draft->json('lines.0.quantity'))->toBe(2);
});

it('solo el administrador de la plataforma ve el resumen', function () {
    $owner = $this->userWith2fa();
    $ws = $this->workspaceFor($owner);
    $this->actingAs($owner)->getJson('/api/platform/summary')->assertForbidden();

    $agency = $this->userWith2fa();
    $ws->account->users()->attach($agency->id, ['role' => 'agency_owner']);
    $this->actingAs($agency)->getJson('/api/platform/summary')->assertForbidden();
    $this->actingAs($this->admin)->getJson('/api/platform/summary')->assertOk();
});
