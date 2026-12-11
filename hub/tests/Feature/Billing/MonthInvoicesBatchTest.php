<?php

use App\Domain\Billing\Invoices\IssueMonthInvoices;
use App\Domain\Billing\Mail\InvoiceMail;
use App\Domain\Billing\Models\BillingInvoice;
use App\Domain\Workspaces\Models\Account;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/*
 * Facturar el mes en lote desde la consola de Plataforma (0.34.0, revisión de módulos A14, modulos.md M21): la misma
 * regla de la factura sugerida (los negocios cerrados no se facturan), solo cuentas activas o en gracia con un plan que
 * cuesta, idempotente por mes y con auditoría.
 */

beforeEach(function () {
    Storage::fake('local');
    Mail::fake();
    config(['igr-plans.invoices.payment_link_provider' => 'fake']);
    $this->travelTo(now()->setDate(2027, 1, 12)->setTime(10, 0));
    $this->artisan('igr:plans:sync')->assertSuccessful();
    $this->admin = $this->userWith2fa(['is_platform_admin' => true]);

    // Colombia, Conversaciones, activa, dos negocios abiertos y uno cerrado: 2 × el precio en COP.
    $this->co = $this->workspaceFor($this->userWith2fa(), 'Tienda CO');
    $second = $this->workspaceFor($this->userWith2fa(), 'Sede norte');
    $closed = $this->workspaceFor($this->userWith2fa(), 'Cerrado');
    DB::table('workspaces')->whereIn('id', [$second->id, $closed->id])->update(['account_id' => $this->co->account_id]);
    DB::table('workspaces')->where('id', $closed->id)->update(['status' => 'closed', 'closed_at' => now(), 'purge_at' => now()->addDays(60)]);
    DB::table('accounts')->where('id', $this->co->account_id)->update(['name' => 'Cuenta CO', 'country' => 'CO', 'plan_id' => 'conversaciones', 'billing_status' => 'active', 'billing_email' => 'cobros@tienda.co']);
    // México, en gracia: en USD.
    $this->mx = $this->workspaceFor($this->userWith2fa(), 'Tienda MX');
    DB::table('accounts')->where('id', $this->mx->account_id)->update(['name' => 'Cuenta MX', 'country' => 'MX', 'plan_id' => 'tienda_inicio', 'billing_status' => 'grace']);
    // Suspendida y de prueba: no se facturan.
    $this->sus = $this->workspaceFor($this->userWith2fa(), 'Suspendida');
    DB::table('accounts')->where('id', $this->sus->account_id)->update(['country' => 'CO', 'plan_id' => 'conversaciones', 'billing_status' => 'suspended']);
    $this->trial = $this->workspaceFor($this->userWith2fa(), 'Prueba');
    DB::table('accounts')->where('id', $this->trial->account_id)->update(['country' => 'CO', 'plan_id' => 'conversaciones', 'billing_status' => 'trial']);
});

function batchPrice(string $plan, string $column): string
{
    return (string) DB::table('plans')->where('id', $plan)->value($column);
}

it('muestra lo que facturaría sin emitir nada', function () {
    $res = $this->actingAs($this->admin)->getJson('/api/platform/invoices/batch?period=2027-01')->assertOk();

    $cop = number_format(2 * (float) batchPrice('conversaciones', 'price_cop'), 2, '.', '');
    $usd = number_format((float) batchPrice('tienda_inicio', 'price_usd'), 2, '.', '');
    expect($res->json('period'))->toBe('2027-01')
        ->and(collect($res->json('accounts'))->pluck('name')->all())->toBe(['Cuenta CO', 'Cuenta MX'])
        ->and($res->json('accounts.0.quantity'))->toBe(2)
        ->and($res->json('accounts.0.currency'))->toBe('COP')
        ->and($res->json('accounts.0.total'))->toBe($cop)
        ->and($res->json('accounts.1.currency'))->toBe('USD')
        ->and($res->json('totals'))->toBe([['currency' => 'COP', 'amount' => $cop], ['currency' => 'USD', 'amount' => $usd]])
        ->and($res->json('skipped.trial'))->toBe(1)
        ->and($res->json('skipped.suspended'))->toBe(1)
        ->and($res->json('skipped.invoiced'))->toBe(0)
        ->and(BillingInvoice::query()->count())->toBe(0);
});

it('factura el mes: una por cuenta, con la regla de la sugerida, y deja la auditoría', function () {
    $res = $this->actingAs($this->admin)->postJson('/api/platform/invoices/batch', ['period' => '2027-01'])->assertCreated();

    expect($res->json('created'))->toBe(2)->and($res->json('numbers'))->toHaveCount(2);
    $co = BillingInvoice::query()->where('account_id', $this->co->account_id)->sole();
    expect($co->status)->toBe('draft')
        ->and($co->currency)->toBe('COP')
        ->and($co->period->format('Y-m-d'))->toBe('2027-01-01')
        ->and($co->lines[0]['quantity'])->toEqual(2)
        ->and($co->issued_by)->toBe($this->admin->id)
        ->and(BillingInvoice::query()->where('account_id', $this->mx->account_id)->value('currency'))->toBe('USD')
        ->and(BillingInvoice::query()->whereIn('account_id', [$this->sus->account_id, $this->trial->account_id])->count())->toBe(0);
    Mail::assertNothingSent();

    $batch = DB::table('audit_logs')->where('action', 'platform.invoices_batch')->sole();
    expect(json_decode((string) $batch->changes, true))->toMatchArray(['period' => '2027-01', 'created' => 2, 'sent' => false])
        ->and($batch->user_id)->toBe($this->admin->id)
        ->and(DB::table('audit_logs')->where('action', 'platform.invoice_created')->where('account_id', $this->co->account_id)->count())->toBe(1);
});

it('es idempotente por mes: un segundo lote no repite y una factura hecha a mano cuenta', function () {
    // La de México ya se hizo a mano para enero; una anulada de Colombia no cuenta.
    DB::table('billing_invoices')->insert([
        ['id' => strtoupper((string) Str::ulid()), 'account_id' => $this->mx->account_id, 'number' => 'IGR-2027-9001', 'period' => '2027-01-01', 'lines' => '[]', 'total' => 10, 'currency' => 'USD', 'status' => 'sent', 'created_at' => now(), 'updated_at' => now()],
        ['id' => strtoupper((string) Str::ulid()), 'account_id' => $this->co->account_id, 'number' => 'IGR-2027-9002', 'period' => '2027-01-01', 'lines' => '[]', 'total' => 10, 'currency' => 'COP', 'status' => 'void', 'created_at' => now(), 'updated_at' => now()],
    ]);

    $first = $this->actingAs($this->admin)->postJson('/api/platform/invoices/batch', ['period' => '2027-01'])->assertCreated();
    $again = $this->actingAs($this->admin)->postJson('/api/platform/invoices/batch', ['period' => '2027-01'])->assertCreated();

    expect($first->json('created'))->toBe(1)
        ->and($first->json('skipped.invoiced'))->toBe(1)
        ->and($again->json('created'))->toBe(0)
        ->and($again->json('skipped.invoiced'))->toBe(2)
        ->and(BillingInvoice::query()->where('account_id', $this->co->account_id)->where('status', '!=', 'void')->count())->toBe(1)
        ->and(BillingInvoice::query()->where('account_id', $this->mx->account_id)->count())->toBe(1);
    // Febrero es otro mes: se factura aparte.
    $this->travelTo(now()->setDate(2027, 2, 2));
    expect($this->actingAs($this->admin)->postJson('/api/platform/invoices/batch')->assertCreated()->json('created'))->toBe(2);
});

it('con «enviar» las manda por correo al crearlas', function () {
    $this->actingAs($this->admin)->postJson('/api/platform/invoices/batch', ['period' => '2027-01', 'send' => true])->assertCreated();

    expect(BillingInvoice::query()->where('account_id', $this->co->account_id)->value('status'))->toBe('sent');
    Mail::assertSent(InvoiceMail::class, fn (InvoiceMail $m) => $m->hasTo('cobros@tienda.co'));
});

it('no factura un plan gratis ni una cuenta sin plan', function () {
    DB::table('plans')->where('id', 'tienda_inicio')->update(['price_usd' => 0, 'price_cop' => 0]);
    DB::table('accounts')->where('id', $this->co->account_id)->update(['plan_id' => null]);

    $res = $this->actingAs($this->admin)->getJson('/api/platform/invoices/batch?period=2027-01')->assertOk();

    expect($res->json('accounts'))->toBe([])
        ->and($res->json('skipped.free'))->toBe(1)
        ->and($res->json('skipped.without_plan'))->toBeGreaterThanOrEqual(1);
});

it('no deja dos lotes del mismo mes a la vez', function () {
    $lock = Cache::lock('igr:billing:invoices-batch:2027-01', 60);
    expect($lock->get())->toBeTrue();

    $this->actingAs($this->admin)->postJson('/api/platform/invoices/batch', ['period' => '2027-01'])->assertStatus(409);
    expect(BillingInvoice::query()->count())->toBe(0);
    $lock->release();
});

it('rechaza un mes que todavía no empieza o mal escrito', function () {
    $this->actingAs($this->admin)->getJson('/api/platform/invoices/batch?period=2027-02')->assertUnprocessable()->assertJsonValidationErrors('period');
    $this->actingAs($this->admin)->postJson('/api/platform/invoices/batch', ['period' => '2027-13'])->assertUnprocessable()->assertJsonValidationErrors('period');
    expect(fn () => app(IssueMonthInvoices::class)->plan('enero'))->toThrow(InvalidArgumentException::class);
});

it('solo el superadmin de la plataforma factura en lote', function () {
    $owner = Account::query()->find($this->co->account_id)?->users()->first() ?? $this->userWith2fa();
    $this->actingAs($this->userWith2fa())->getJson('/api/platform/invoices/batch')->assertForbidden();
    $this->actingAs($owner)->postJson('/api/platform/invoices/batch', ['period' => '2027-01'])->assertForbidden();
    expect(BillingInvoice::query()->count())->toBe(0)
        ->and(DB::table('audit_logs')->where('action', 'platform.invoices_batch')->count())->toBe(0);
});
