<?php

declare(strict_types=1);

use App\Domain\Billing\Models\BillingInvoice;
use App\Domain\Billing\Usage\BillingStatus;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * Los vencimientos y las suspensiones se revisan cuenta por cuenta (0.84.0): un dato dañado en una no deja sin revisar a las
 * que vienen detrás, y la que falló se revisa otra vez en la siguiente vuelta.
 */
beforeEach(function () {
    Mail::fake();
    $this->broken = $this->workspaceFor($this->userWith2fa(), 'Negocio con un dato dañado');
    $this->ws = $this->workspaceFor($this->userWith2fa());
    $this->fails = true;
    Workspace::retrieved(fn (Workspace $w) => throw_if($this->fails && $w->id === $this->broken->id, new RuntimeException('dato dañado')));
});

/** Cómo quedó el cobro de las dos cuentas: la dañada y la otra. */
function billingBoth($test): array
{
    return array_map(fn (Workspace $w): string => (string) DB::table('accounts')->where('id', $w->account_id)->value('billing_status'), [$test->broken, $test->ws]);
}

it('la prueba que termina en una cuenta dañada no deja sin revisar a las demás', function () {
    DB::table('accounts')->whereIn('id', [$this->broken->account_id, $this->ws->account_id])->update(['billing_status' => BillingStatus::TRIAL, 'trial_ends_at' => now()->subHour(), 'trial_notice_at' => now()]);
    $this->artisan('igr:billing:status')->assertSuccessful();
    expect(billingBoth($this)[1])->toBe(BillingStatus::GRACE);
});

it('una factura vencida de una cuenta dañada no frena las demás, y ella se revisa en la siguiente vuelta', function () {
    foreach ([$this->broken, $this->ws] as $i => $ws) {
        DB::table('accounts')->where('id', $ws->account_id)->update(['billing_status' => BillingStatus::ACTIVE, 'trial_ends_at' => null]);
        BillingInvoice::query()->create(['account_id' => $ws->account_id, 'number' => 'IG-90'.$i, 'period' => now()->startOfMonth(),
            'currency' => 'COP', 'total' => 100, 'status' => 'sent', 'due_at' => now()->subDay(), 'lines' => []]);
    }
    $this->artisan('igr:billing:status')->assertSuccessful();
    expect(BillingInvoice::query()->where('status', 'overdue')->count())->toBe(2)->and(billingBoth($this)[1])->toBe(BillingStatus::GRACE);

    $this->fails = false;
    $this->artisan('igr:billing:status')->assertSuccessful();
    expect(billingBoth($this))->toBe([BillingStatus::GRACE, BillingStatus::GRACE]);
});
