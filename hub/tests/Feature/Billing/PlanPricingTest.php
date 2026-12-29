<?php

use App\Domain\Billing\Invoices\InvoiceLifecycle;
use App\Domain\Billing\Invoices\InvoiceSuggestion;
use App\Domain\Billing\Invoices\IssueInvoice;
use App\Domain\Billing\Invoices\IssueMonthInvoices;
use App\Domain\Billing\Models\BillingInvoice;
use App\Domain\Billing\Models\Plan;
use App\Domain\Billing\Plans\PlanPricing;
use App\Domain\Billing\Plans\PlanResolver;
use App\Domain\Billing\Queries\PlatformReturn;
use App\Domain\Billing\Queries\PlatformSummary;
use App\Domain\Workspaces\Enums\AccountType;
use App\Domain\Workspaces\Models\Account;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/*
 * Planes nuevos (0.72.0, modulos.md M21): medida por pedidos o contactos según el negocio, plan de agencia con clientes
 * incluidos e IA por consumo, y pago anual con descuento.
 */

beforeEach(function () {
    Storage::fake('local');
    Mail::fake();
    config(['igr-plans.annual_discount_pct' => 20]);
    $this->travelTo('2027-03-10 12:00:00');
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->account = Account::query()->find($this->ws->account_id);
});

function pricingAccount(Account $account, string $plan, string $cycle = 'monthly', string $country = 'CO'): void
{
    DB::table('accounts')->where('id', $account->id)->update(['plan_id' => $plan, 'billing_cycle' => $cycle, 'country' => $country, 'billing_status' => 'active']);
    app()->forgetScopedInstances();
}

/** Negocios abiertos de más en la cuenta. */
function pricingWorkspaces(Account $account, int $count): void
{
    for ($i = 0; $i < $count; $i++) {
        $ws = Workspace::query()->where('account_id', $account->id)->firstOrFail()->replicate(['ch_id']);
        $ws->forceFill(['id' => strtoupper((string) Str::ulid()), 'name' => 'Cliente '.$i, 'slug' => 'cliente-'.Str::lower((string) Str::ulid())])->save();
    }
}

function pricingLines(Account $account, string $period = '2027-03'): array
{
    return array_map(fn (array $l) => [$l['concept'], $l['quantity'], $l['unit_price']], InvoiceSuggestion::for($account, $period)->lines);
}

function pricingAi(string $workspaceId, string $date, float $cost, string $source = 'platform'): void
{
    DB::table('ai_usage')->insert(['workspace_id' => $workspaceId, 'date' => $date, 'feature' => 'agent', 'model' => 'modelo-de-prueba', 'source' => $source, 'cost_usd' => $cost]);
}

// ---- Los planes ----------------------------------------------------------------------------------------------

it('una instalación nueva ofrece los cinco planes, ninguno gratis, y deja archivados los anteriores', function () {
    expect(Plan::query()->offered(true)->orderBy('price_usd')->pluck('id')->all())->toBe(['inicio', 'conversaciones', 'agencias', 'crecimiento', 'pro'])
        ->and(Plan::query()->offered(true)->where('price_usd', '<=', 0)->exists())->toBeFalse()
        ->and(Plan::query()->offered()->pluck('id')->all())->not->toContain('agencias')
        ->and(Plan::query()->whereKey(['tienda_inicio', 'tienda_crece', 'tienda_pro', 'servicios_inicio', 'servicios_pro', 'agencia'])->whereNull('archived_at')->count())->toBe(0);

    $agency = Plan::query()->findOrFail('agencias');
    expect($agency->clients_included)->toBe(3)
        ->and((string) $agency->extra_client_cop)->toBe('99000.00')
        ->and($agency->ai_by_consumption)->toBeTrue();
});

it('al actualizar archiva los planes anteriores que nadie tocó y respeta los editados', function () {
    $migration = require database_path('migrations/2027_08_16_720100_plans_either_agency_and_annual.php');
    Plan::query()->update(['archived_at' => null]);
    Plan::query()->whereKey('tienda_crece')->update(['price_cop' => 450000]);
    Plan::query()->whereKey('inicio')->delete();

    $migration->up();

    expect(Plan::query()->findOrFail('tienda_crece')->archived_at)->toBeNull()
        ->and(Plan::query()->findOrFail('tienda_pro')->archived_at)->not->toBeNull()
        ->and((string) Plan::query()->findOrFail('inicio')->price_cop)->toBe('149000.00');
});

it('sincronizar cambia los datos pero no archiva ni restaura', function () {
    Plan::query()->whereKey('tienda_pro')->update(['archived_at' => null, 'name' => 'Otro']);
    Plan::query()->whereKey('pro')->update(['archived_at' => now()]);
    $this->artisan('igr:plans:sync')->assertSuccessful();

    expect(Plan::query()->findOrFail('tienda_pro')->archived_at)->toBeNull()
        ->and(Plan::query()->findOrFail('tienda_pro')->name)->not->toBe('Otro')
        ->and(Plan::query()->findOrFail('pro')->archived_at)->not->toBeNull();
});

// ---- La medida ------------------------------------------------------------------------------------------------

it('un plan para todos mide por pedidos si hay tienda y por contactos si no', function () {
    pricingAccount($this->account, 'crecimiento');
    $plans = app(PlanResolver::class);
    expect($plans->metric($this->ws))->toBe('contacts')
        ->and($plans->limit($this->ws, 'contacts'))->toBe(5000)
        ->and($plans->limit($this->ws, 'orders'))->toBeNull();

    $this->connectedSite($this->ws);
    $plans->refresh($this->ws);
    expect($plans->metric($this->ws))->toBe('orders')
        ->and($plans->limit($this->ws, 'orders'))->toBe(1500)
        ->and($plans->limit($this->ws, 'contacts'))->toBeNull();

    $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/billing")->assertOk()
        ->assertJsonPath('plan.metric', 'orders')->assertJsonPath('plan.included', 1500)->assertJsonPath('plan.either', true)
        ->assertJsonPath('usage.meters.0.metric', 'orders')->assertJsonPath('usage.meters.0.limit', 1500);
});

// ---- Precio y factura -----------------------------------------------------------------------------------------

it('la agencia paga un precio con tres clientes, los demás aparte y la IA que consumieron el mes anterior', function () {
    pricingAccount($this->account, 'agencias');
    pricingWorkspaces($this->account, 3);
    expect(pricingLines($this->account))->toBe([['Plan Agencia', 1, '390000.00']]);

    pricingWorkspaces($this->account, 2);
    DB::table('fx_rates')->insert(['date' => '2027-02-28', 'base' => 'USD', 'quote' => 'COP', 'rate' => 4000, 'source' => 'prueba']);
    pricingAi($this->ws->id, '2027-02-05', 6.0);
    pricingAi($this->ws->id, '2027-02-28', 1.5);
    pricingAi($this->ws->id, '2027-02-10', 50.0, 'own');
    pricingAi($this->ws->id, '2027-03-01', 9.0);
    $other = $this->workspaceFor($this->userWith2fa(), 'Ajena');
    pricingAi($other->id, '2027-02-10', 70.0);

    expect(pricingLines($this->account))->toBe([
        ['Plan Agencia', 1, '390000.00'],
        ['Clientes adicionales', 2, '99000.00'],
        ['Consumo de inteligencia artificial de febrero de 2027', 1, '30000.00'],
    ]);
});

it('el pago anual cobra doce meses con el descuento, una sola vez, y no vuelve a cobrar el plan mientras cubra', function () {
    pricingAccount($this->account, 'crecimiento', 'annual');
    $suggestion = InvoiceSuggestion::for($this->account, '2027-03');
    expect($suggestion->months)->toBe(12)
        ->and($suggestion->lines)->toBe([['concept' => 'Plan Crecimiento, pago anual de marzo de 2027 a febrero de 2028 (20 % de descuento)', 'quantity' => 1, 'unit_price' => '4790400.00']]);

    $issued = app(IssueMonthInvoices::class)->handle('2027-03', $this->owner);
    $invoice = BillingInvoice::query()->where('account_id', $this->account->id)->sole();
    expect($issued['created'])->toHaveCount(1)
        ->and($invoice->months)->toBe(12)->and($invoice->businesses)->toBe(1)
        ->and($invoice->paidUntil())->toBe('2028-02')
        ->and($invoice->periodText())->toBe('marzo 2027 a febrero 2028');

    // El mes siguiente no se cobra nada, y sale con su razón.
    $next = app(IssueMonthInvoices::class)->plan('2027-04');
    expect($next['to_invoice'])->toBe([])->and($next['skipped']['annual'])->toBe(1);
    // Aunque haya vuelto a pagar mes a mes: lo pagado, pagado está.
    pricingAccount($this->account, 'crecimiento');
    expect(pricingLines($this->account, '2028-02'))->toBe([])
        ->and(pricingLines($this->account, '2028-03'))->toBe([['Plan Crecimiento', 1, '499000.00']]);

    // Un negocio que se abre después paga su mes; y si la factura anual se anula, el plan se vuelve a cobrar.
    pricingWorkspaces($this->account, 1);
    expect(pricingLines($this->account, '2027-05'))->toBe([['Plan Crecimiento, negocios nuevos', 1, '499000.00']]);
    app(InvoiceLifecycle::class)->void($invoice);
    expect(pricingLines($this->account, '2027-05'))->toBe([['Plan Crecimiento', 2, '499000.00']]);
});

it('una agencia que paga el año sigue pagando mes a mes los clientes adicionales', function () {
    pricingAccount($this->account, 'agencias', 'annual');
    pricingWorkspaces($this->account, 4);
    expect(pricingLines($this->account))->toBe([
        ['Plan Agencia, pago anual de marzo de 2027 a febrero de 2028 (20 % de descuento)', 1, '3744000.00'],
        ['Clientes adicionales', 1, '99000.00'],
    ]);
    app(IssueInvoice::class)->handle($this->account, '2027-03', InvoiceSuggestion::for($this->account, '2027-03')->lines, 'COP', months: 12, businesses: 5);
    expect(pricingLines($this->account, '2027-04'))->toBe([['Clientes adicionales', 1, '99000.00']]);
});

it('sin descuento anual configurado el año cuesta doce meses', function () {
    config(['igr-plans.annual_discount_pct' => 0]);
    expect(PlanPricing::annual('100.00'))->toBe('1200.00');
});

it('el resumen y «Lo que te devolvió» usan el mismo precio', function () {
    DB::table('accounts')->where('id', '!=', $this->account->id)->update(['billing_status' => 'trial']);
    pricingAccount($this->account, 'agencias');
    pricingWorkspaces($this->account, 4);
    $monthly = fn () => collect(app(PlatformSummary::class)->handle()['monthly'])->firstWhere('currency', 'COP')['amount'];
    expect($monthly())->toBe('489000.00');

    // A cada cliente de la agencia le toca su parte.
    $price = new ReflectionMethod(PlatformReturn::class, 'planPrice');
    expect($price->invoke(app(PlatformReturn::class), $this->ws, Plan::query()->find('agencias'))[0]['amount'])->toBe(97800.0);

    pricingAccount($this->account, 'inicio', 'annual');
    expect($monthly())->toBe('596000.00');
});

// ---- Pedidos y panel ------------------------------------------------------------------------------------------

it('el dueño pide pagar el año y el superadmin lo aplica', function () {
    pricingAccount($this->account, 'inicio');
    $url = "/api/w/{$this->ws->publicId()}/billing";
    $this->actingAs($this->owner)->getJson($url)->assertOk()->assertJsonPath('annual_discount_pct', 20)
        ->assertJsonPath('account.billing_cycle', 'monthly')->assertJsonPath('account.paid_until', null);
    // El mismo plan y la misma forma de pago no se piden.
    $this->postJson($url.'/plan-request', ['plan_id' => 'inicio', 'billing_cycle' => 'monthly'])->assertStatus(422);
    $this->postJson($url.'/plan-request', ['plan_id' => 'inicio', 'billing_cycle' => 'semestral'])->assertStatus(422);
    $id = $this->postJson($url.'/plan-request', ['plan_id' => 'inicio', 'billing_cycle' => 'annual'])->assertCreated()->json('id');

    $admin = $this->userWith2fa(['is_platform_admin' => true]);
    $this->actingAs($admin)->getJson('/api/platform/overview')->assertJsonPath('plan_requests.0.billing_cycle', 'annual');
    $this->postJson("/api/platform/plan-requests/{$id}/apply")->assertOk();
    $account = $this->account->refresh();
    expect($account->billing_cycle)->toBe('annual')->and($account->plan_id)->toBe('inicio')
        ->and(DB::table('audit_logs')->where('action', 'platform.billing_cycle')->count())->toBe(1)
        ->and(DB::table('audit_logs')->where('action', 'platform.plan_assigned')->count())->toBe(0);

    $draft = $this->getJson('/api/platform/accounts/'.$account->publicId().'/invoice-draft')->assertOk()->assertJsonPath('months', 12);
    $this->postJson('/api/platform/accounts/'.$account->publicId().'/invoices', ['period' => '2027-03', 'lines' => $draft->json('lines'), 'months' => 12, 'businesses' => 1])
        ->assertCreated()->assertJsonPath('months', 12)->assertJsonPath('period_end', '2028-02');
    $row = collect($this->getJson('/api/platform/overview')->json('accounts'))->firstWhere('id', $account->publicId());
    expect($row['billing_cycle'])->toBe('annual')->and($row['paid_until'])->toBe('2028-02');
});

it('una cuenta con un plan anterior lo conserva y solo puede cambiar su forma de pago', function () {
    pricingAccount($this->account, 'tienda_crece');
    $url = "/api/w/{$this->ws->publicId()}/billing";
    $res = $this->actingAs($this->owner)->getJson($url)->assertOk()->assertJsonPath('plan.id', 'tienda_crece');
    expect(collect($res->json('plans'))->pluck('id')->all())->toBe(['inicio', 'conversaciones', 'crecimiento', 'pro']);
    $this->postJson($url.'/plan-request', ['plan_id' => 'tienda_crece', 'billing_cycle' => 'annual'])->assertCreated();

    $admin = $this->userWith2fa(['is_platform_admin' => true]);
    $plan = '/api/platform/accounts/'.$this->account->publicId().'/plan';
    $this->actingAs($admin)->putJson($plan, ['plan_id' => 'tienda_crece', 'billing_cycle' => 'annual'])->assertOk()->assertJsonPath('billing_cycle', 'annual');
    $this->putJson($plan, ['plan_id' => 'tienda_pro'])->assertStatus(422);
    $this->putJson($plan, ['plan_id' => 'pro', 'billing_cycle' => 'semestral'])->assertStatus(422);
});

it('una agencia ve su plan y el panel guarda los de agencia completos', function () {
    DB::table('accounts')->where('id', $this->account->id)->update(['type' => AccountType::Agency->value]);
    $ids = collect($this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/billing")->json('plans'))->pluck('id');
    expect($ids)->toContain('agencias');

    $admin = $this->userWith2fa(['is_platform_admin' => true]);
    $body = ['name' => 'Agencia Plus', 'metric' => 'either', 'included' => 2000, 'included_contacts' => 6000, 'modules' => ['inbox', 'ai'], 'limits' => ['ai_agents' => 2],
        'price_usd' => 200, 'price_cop' => 700000, 'clients_included' => 5, 'extra_client_usd' => 25, 'extra_client_cop' => 90000, 'ai_by_consumption' => true, 'public' => true];
    $this->actingAs($admin)->postJson('/api/platform/plans', ['id' => 'agencia_plus'] + $body)->assertCreated()
        ->assertJsonPath('plan.clients_included', 5)->assertJsonPath('plan.included_contacts', 6000)->assertJsonPath('plan.extra_client_cop', '90000.00')->assertJsonPath('plan.ai_by_consumption', true);
    // Quitar los clientes incluidos lo vuelve un plan por negocio, sin precios sueltos.
    $this->patchJson('/api/platform/plans/agencia_plus', array_merge($body, ['metric' => 'orders', 'clients_included' => null]))->assertOk()
        ->assertJsonPath('plan.extra_client_usd', null)->assertJsonPath('plan.included_contacts', null);
    $this->patchJson('/api/platform/plans/agencia_plus', array_diff_key($body, ['included_contacts' => 1]))->assertStatus(422);
});

it('los planes dicen si llevan IVA, y se cobra el precio que dicen', function () {
    expect(Plan::query()->findOrFail('inicio')->toPublicArray()['plus_tax'])->toBeTrue();
    pricingAccount($this->account, 'inicio');
    $with = pricingLines($this->account->refresh());
    $admin = $this->userWith2fa(['is_platform_admin' => true]);
    $plan = collect($this->actingAs($admin)->getJson('/api/platform/plans')->assertOk()->json('plans'))->firstWhere('id', 'inicio');
    $this->patchJson('/api/platform/plans/inicio', ['plus_tax' => false] + $plan)->assertOk()->assertJsonPath('plan.plus_tax', false)->assertJsonPath('plan.price_cop', $plan['price_cop']);
    expect(pricingLines($this->account->refresh()))->toBe($with);
    // Quien guarda sin decirlo (una pantalla anterior) no lo cambia.
    $this->patchJson('/api/platform/plans/inicio', array_diff_key($plan, ['plus_tax' => 1]))->assertOk()->assertJsonPath('plan.plus_tax', false);
});
