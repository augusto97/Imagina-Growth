<?php

use App\Domain\Billing\Contracts\Entitlements;
use App\Domain\Billing\Invoices\InvoiceLifecycle;
use App\Domain\Billing\Invoices\IssueMonthInvoices;
use App\Domain\Billing\Mail\BillingNoticeMail;
use App\Domain\Billing\Mail\CollectionsAlertMail;
use App\Domain\Billing\Models\BillingInvoice;
use App\Domain\Billing\Models\BillingSubscription;
use App\Domain\Billing\Plans\AssignPlan;
use App\Domain\Billing\Plans\PlanResolver;
use App\Domain\Billing\Usage\BillingStatus;
use App\Domain\Billing\Usage\EvaluateBillingStatus;
use App\Domain\Billing\Usage\UsageCalculator;
use App\Domain\Workspaces\Enums\AccountType;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\Account;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** El estado de cobro desde la 0.81.0: el volumen frena al negocio, la factura a la cuenta, y lo puesto a mano no se deshace solo. */
beforeEach(function () {
    Storage::fake('local');
    Mail::fake();
    $this->artisan('igr:plans:sync')->assertSuccessful();
    $this->admin = $this->userWith2fa(['is_platform_admin' => true, 'email' => 'equipo@imagina.co']);
    // Una agencia con dos clientes y una cuenta directa de un solo negocio.
    $this->agency = Account::query()->create(['type' => AccountType::Agency, 'name' => 'Agencia Sur', 'country' => 'CO', 'status' => 'active', 'plan_id' => 'tienda_inicio']);
    $this->agencyOwner = $this->userWith2fa(['email' => 'agencia@sur.co'])->refresh();
    $this->agency->users()->attach($this->agencyOwner->id, ['role' => 'agency_owner']);
    $this->clientOwner = $this->userWith2fa(['email' => 'duena@cliente.co'])->refresh();
    $this->busy = $this->workspaceFor($this->clientOwner, 'Negocio lleno');
    $this->calm = $this->workspaceFor($this->userWith2fa(['email' => 'otro@cliente.co']), 'Negocio tranquilo');
    Workspace::query()->whereKey([$this->busy->id, $this->calm->id])->update(['account_id' => $this->agency->id]);
    $this->busy->refresh();
    $this->calm->refresh();
    $this->direct = $this->workspaceFor($this->userWith2fa(['email' => 'duena@directa.co']), 'Directa');
    DB::table('accounts')->where('id', $this->direct->account_id)->update(['plan_id' => 'tienda_inicio', 'name' => 'Cuenta directa']);
    $this->directAccount = Account::query()->find($this->direct->account_id);
    foreach ([$this->busy, $this->calm, $this->direct] as $ws) {
        app(PlanResolver::class)->refresh($ws);
    }
});

function statusOrders(Workspace $ws, int $orders): void
{
    DB::table('usage_counters')->updateOrInsert(['workspace_id' => $ws->id, 'period' => UsageCalculator::currentPeriod($ws)], ['orders' => $orders, 'computed_at' => now()]);
}

function statusOverdue(Account $account): BillingInvoice
{
    return BillingInvoice::query()->create(['account_id' => $account->id, 'number' => 'IGR-T-'.Str::random(6), 'period' => now()->startOfMonth()->toDateString(), 'lines' => [],
        'total' => '149000', 'currency' => 'COP', 'status' => 'sent', 'sent_at' => now()->subDays(20), 'due_at' => now()->subDay()]);
}

function statusReview($test): void
{
    $test->artisan('igr:billing:status')->assertSuccessful();
}

/** @return array{0: string, 1: bool} el estado que rige en el negocio y si puede enviar marketing */
function statusOf(Workspace $ws): array
{
    return [BillingStatus::forWorkspace($ws), app(Entitlements::class)->allows($ws, 'marketing_sends')];
}

function statusSet($test, Account $account, array $data)
{
    return $test->actingAs($test->admin)->putJson('/api/platform/accounts/'.$account->publicId().'/billing-status', $data);
}

it('en una agencia, el que se pasa del volumen se frena solo él; los demás clientes siguen enviando', function () {
    statusOrders($this->busy, 400);
    statusOrders($this->calm, 5);
    $this->artisan('igr:billing:usage')->assertSuccessful(); // recuenta desde los pedidos: sin pedidos no se pasa
    expect(statusOf($this->busy))->toBe([BillingStatus::ACTIVE, true]);

    statusOrders($this->busy, 400);
    app(EvaluateBillingStatus::class)->handle($this->agency);
    expect(statusOf($this->busy))->toBe([BillingStatus::GRACE, true])
        ->and(statusOf($this->calm))->toBe([BillingStatus::ACTIVE, true])
        ->and(BillingStatus::of($this->agency->id))->toBe(BillingStatus::ACTIVE);
    // El correo habla de ese negocio y va a su gente y a quien paga, no a los otros clientes.
    Mail::assertSent(BillingNoticeMail::class, fn (BillingNoticeMail $m) => $m->accountName === 'Negocio lleno' && $m->reason === 'overage' && $m->hasTo('duena@cliente.co'));
    Mail::assertSent(BillingNoticeMail::class, fn (BillingNoticeMail $m) => $m->hasTo('agencia@sur.co'));
    Mail::assertNotSent(BillingNoticeMail::class, fn (BillingNoticeMail $m) => $m->hasTo('otro@cliente.co'));

    $this->travel(8)->days();
    statusOrders($this->busy, 400);
    statusReview($this);
    expect(statusOf($this->busy))->toBe([BillingStatus::SUSPENDED, false])
        ->and(statusOf($this->calm))->toBe([BillingStatus::ACTIVE, true]);

    // La agencia ve el freno en ese cliente y no en los otros.
    $clients = collect($this->actingAs($this->agencyOwner)->getJson('/api/me')->assertOk()->json('workspaces'))->keyBy('name');
    expect($clients['Negocio lleno']['billing'])->toMatchArray(['status' => 'suspended', 'reason' => 'overage'])
        ->and($clients['Negocio tranquilo']['billing'])->toMatchArray(['status' => 'active', 'reason' => null]);

    // Mes nuevo por debajo del límite: se suelta solo.
    statusOrders($this->busy, 10);
    statusReview($this);
    expect(statusOf($this->busy))->toBe([BillingStatus::ACTIVE, true]);
});

it('una factura vencida frena a todos los negocios de la cuenta, y pagarla no suelta al que además se pasó del volumen', function () {
    $invoice = statusOverdue($this->agency);
    statusReview($this);
    expect(statusOf($this->calm)[0])->toBe(BillingStatus::GRACE)->and(statusOf($this->busy)[0])->toBe(BillingStatus::GRACE);
    // La factura es de la agencia: el aviso le llega a ella y no a sus clientes.
    Mail::assertSent(BillingNoticeMail::class, fn (BillingNoticeMail $m) => $m->hasTo('agencia@sur.co') && $m->reason === 'overdue');
    Mail::assertNotSent(BillingNoticeMail::class, fn (BillingNoticeMail $m) => $m->hasTo('duena@cliente.co') || $m->hasTo('otro@cliente.co'));

    $this->travel(8)->days();
    statusOrders($this->busy, 400);
    statusReview($this);
    expect(statusOf($this->calm))->toBe([BillingStatus::SUSPENDED, false])->and(statusOf($this->busy))->toBe([BillingStatus::SUSPENDED, false]);

    app(InvoiceLifecycle::class)->markPaid($invoice->refresh());
    expect(statusOf($this->calm))->toBe([BillingStatus::ACTIVE, true])
        ->and(statusOf($this->busy))->toBe([BillingStatus::GRACE, true]); // le quedan sus días de gracia por volumen
});

it('una cuenta suspendida a mano sigue así aunque pague, y el freno manda en todos sus negocios', function () {
    $invoice = statusOverdue($this->agency);
    statusSet($this, $this->agency, ['status' => 'suspended'])->assertStatus(422)->assertJsonValidationErrors('reason');
    statusSet($this, $this->agency, ['status' => 'suspended', 'reason' => 'Uso indebido'])->assertOk()->assertJsonPath('billing_status', 'suspended');
    app(InvoiceLifecycle::class)->markPaid($invoice->refresh());
    statusReview($this);
    $this->artisan('igr:billing:usage')->assertSuccessful();
    expect(statusOf($this->calm))->toBe([BillingStatus::SUSPENDED, false])->and(statusOf($this->busy))->toBe([BillingStatus::SUSPENDED, false]);

    // Se ve en la ficha: quién, por qué y hasta cuándo.
    $this->getJson('/api/platform/accounts/'.$this->agency->publicId())->assertOk()
        ->assertJsonPath('account.by_hand.reason', 'Uso indebido')->assertJsonPath('account.by_hand.by', $this->admin->name)->assertJsonPath('account.by_hand.until', null);
    $row = collect($this->getJson('/api/platform/overview')->assertOk()->json('accounts'))->firstWhere('id', $this->agency->publicId());
    expect($row['by_hand']['reason'])->toBe('Uso indebido');
    // El motivo es de la plataforma: el cliente ve que está frenada, no por qué.
    $me = collect($this->actingAs($this->clientOwner)->getJson('/api/me')->assertOk()->json('workspaces'))->firstWhere('name', 'Negocio lleno');
    expect($me['billing'])->toMatchArray(['status' => 'suspended', 'reason' => 'manual'])->and(json_encode($me))->not->toContain('Uso indebido');

    statusSet($this, $this->agency, ['status' => 'auto'])->assertOk()->assertJsonPath('billing_status', 'active');
    expect(statusOf($this->calm))->toBe([BillingStatus::ACTIVE, true]);
    $log = DB::table('audit_logs')->where('action', 'platform.billing_status')->orderBy('id')->pluck('changes')->map(fn ($c) => json_decode((string) $c, true));
    expect($log[0])->toMatchArray(['to' => 'suspended', 'reason' => 'Uso indebido'])->and($log[1])->toMatchArray(['from' => 'suspended', 'to' => 'auto']);
});

it('una cuenta activada a mano hasta una fecha no se frena por factura ni por volumen, y después vuelve a la regla', function () {
    statusOverdue($this->directAccount);
    statusOrders($this->direct, 400);
    statusReview($this);
    app(EvaluateBillingStatus::class)->handle($this->directAccount);
    expect(statusOf($this->direct)[0])->toBe(BillingStatus::GRACE);

    statusSet($this, $this->directAccount, ['status' => 'active', 'reason' => 'Paga el viernes', 'until' => now()->addDays(10)->toDateString()])->assertOk();
    Mail::fake();
    $this->travel(9)->days();
    statusOrders($this->direct, 400);
    statusReview($this);
    app(EvaluateBillingStatus::class)->handle($this->directAccount);
    expect(statusOf($this->direct))->toBe([BillingStatus::ACTIVE, true]);
    Mail::assertNothingSent();

    $this->travel(2)->days();
    statusReview($this);
    $row = DB::table('accounts')->where('id', $this->directAccount->id)->first();
    expect($row->billing_status)->toBe(BillingStatus::GRACE)->and($row->billing_manual_at)->toBeNull()->and($row->billing_manual_reason)->toBeNull();
});

it('los días de gracia dados a mano duran lo que se dijo y se levantan antes si paga', function () {
    $invoice = statusOverdue($this->directAccount);
    statusReview($this);
    statusSet($this, $this->directAccount, ['status' => 'grace', 'grace_days' => 20, 'reason' => 'Le dimos más plazo'])->assertOk();
    $this->travel(15)->days();
    statusReview($this);
    expect(statusOf($this->direct)[0])->toBe(BillingStatus::GRACE);
    $this->travel(6)->days();
    statusReview($this);
    expect(statusOf($this->direct))->toBe([BillingStatus::SUSPENDED, false]);

    statusSet($this, $this->directAccount, ['status' => 'grace', 'grace_days' => 5, 'reason' => 'Otra vez'])->assertOk();
    app(InvoiceLifecycle::class)->markPaid($invoice->refresh());
    expect(statusOf($this->direct))->toBe([BillingStatus::ACTIVE, true]);
});

it('la prueba avisa tres días antes, al vencer pasa a gracia y nunca se factura', function () {
    statusSet($this, $this->directAccount, ['status' => 'trial'])->assertStatus(422)->assertJsonValidationErrors('until');
    statusSet($this, $this->directAccount, ['status' => 'trial', 'until' => now()->toDateString()])->assertStatus(422);
    statusSet($this, $this->directAccount, ['status' => 'trial', 'until' => now()->addDays(10)->toDateString()])->assertOk()->assertJsonPath('billing_status', 'trial');
    statusReview($this);
    Mail::assertNotSent(BillingNoticeMail::class);

    $this->travel(8)->days();
    statusReview($this);
    statusReview($this);
    Mail::assertSent(BillingNoticeMail::class, 1);
    Mail::assertSent(BillingNoticeMail::class, fn (BillingNoticeMail $m) => $m->status === 'trial' && $m->hasTo('duena@directa.co') && str_contains($m->render(), 'Tu prueba termina el'));
    expect(statusOf($this->direct))->toBe([BillingStatus::TRIAL, true]);

    $this->travel(3)->days();
    statusReview($this);
    expect(statusOf($this->direct))->toBe([BillingStatus::GRACE, true]);
    Mail::assertSent(BillingNoticeMail::class, fn (BillingNoticeMail $m) => $m->status === 'grace' && $m->reason === 'trial' && str_contains($m->render(), 'Terminó la prueba'));
    // En esos días de gracia el lote del mes tampoco la factura: nadie eligió pagar.
    $batch = app(IssueMonthInvoices::class)->plan(now()->format('Y-m'));
    expect(collect($batch['to_invoice'])->pluck('account.id'))->not->toContain($this->directAccount->id)->and($batch['skipped']['trial'])->toBe(1);
    $this->travel(8)->days();
    statusReview($this);
    expect(statusOf($this->direct))->toBe([BillingStatus::SUSPENDED, false])
        ->and(BillingInvoice::query()->count())->toBe(0);

    // «Automático»: la prueba terminó y ya es un cliente normal.
    statusSet($this, $this->directAccount, ['status' => 'auto'])->assertOk()->assertJsonPath('billing_status', 'active');
    statusReview($this);
    expect(statusOf($this->direct))->toBe([BillingStatus::ACTIVE, true]);
});

it('pagar una factura, asignar un plan o el cobro automático terminan la prueba; cambiar la forma de pago, no', function () {
    $until = ['status' => 'trial', 'until' => now()->addDays(10)->toDateString()];
    statusSet($this, $this->directAccount, $until)->assertOk();
    app(AssignPlan::class)->handle($this->directAccount->refresh(), 'tienda_inicio', $this->admin, 'annual');
    expect(BillingStatus::of($this->directAccount->id))->toBe(BillingStatus::TRIAL);
    app(AssignPlan::class)->handle($this->directAccount->refresh(), 'tienda_crece', $this->admin);
    expect(BillingStatus::of($this->directAccount->id))->toBe(BillingStatus::ACTIVE);

    // Pagó durante la prueba: al llegar la fecha no se frena.
    statusSet($this, $this->directAccount, $until)->assertOk();
    app(InvoiceLifecycle::class)->markPaid(statusOverdue($this->directAccount));
    $this->travel(12)->days();
    statusReview($this);
    expect(statusOf($this->direct))->toBe([BillingStatus::ACTIVE, true]);

    // Con el cobro automático ya autorizado, sigue sola y sin avisos.
    statusSet($this, $this->directAccount, ['status' => 'trial', 'until' => now()->addDays(2)->toDateString()])->assertOk();
    BillingSubscription::query()->forceCreate(['id' => strtoupper((string) Str::ulid()), 'account_id' => $this->directAccount->id, 'provider' => 'paypal', 'status' => 'active', 'plan_id' => 'tienda_crece', 'cycle' => 'monthly',
        'months' => 1, 'currency' => 'USD', 'amount' => '149', 'businesses' => 1, 'extras' => 0, 'lines' => [], 'activated_at' => now(), 'test' => false]);
    Mail::fake();
    $this->travel(3)->days();
    statusReview($this);
    expect(statusOf($this->direct))->toBe([BillingStatus::ACTIVE, true]);
    Mail::assertNotSent(BillingNoticeMail::class);
});

it('una factura vencida frena una prueba, y al anularla la prueba sigue hasta su fecha', function () {
    statusSet($this, $this->directAccount, ['status' => 'trial', 'until' => now()->addDays(30)->toDateString()])->assertOk();
    $invoice = statusOverdue($this->directAccount);
    statusReview($this);
    expect(statusOf($this->direct)[0])->toBe(BillingStatus::GRACE);
    app(InvoiceLifecycle::class)->void($invoice->refresh());
    expect(statusOf($this->direct)[0])->toBe(BillingStatus::TRIAL);
});

it('las pruebas de antes, sin fecha, siguen igual y se le avisa una sola vez a la plataforma', function () {
    DB::table('accounts')->where('id', $this->directAccount->id)->update(['billing_status' => 'trial']);
    statusReview($this);
    $this->travel(40)->days();
    statusReview($this);
    expect(statusOf($this->direct))->toBe([BillingStatus::TRIAL, true]);
    Mail::assertSent(CollectionsAlertMail::class, 1);
    Mail::assertSent(CollectionsAlertMail::class, fn (CollectionsAlertMail $m) => $m->kind === 'trials' && $m->hasTo('equipo@imagina.co') && $m->accounts === ['Cuenta directa'] && str_contains($m->render(), 'Cuenta directa'));
    Mail::assertNotSent(BillingNoticeMail::class);
});

it('al actualizar, lo frenado por volumen pasa a sus negocios y nadie queda frenado de más', function () {
    // Como estaba antes: la agencia suspendida porque un cliente se pasó, y la directa en gracia por una factura.
    DB::table('accounts')->where('id', $this->agency->id)->update(['billing_status' => 'suspended', 'grace_ends_at' => now()->subDay()]);
    DB::table('accounts')->where('id', $this->directAccount->id)->update(['billing_status' => 'grace', 'grace_ends_at' => now()->addDays(2)]);
    statusOverdue($this->directAccount)->forceFill(['status' => 'overdue'])->save();
    $old = $this->workspaceFor($this->userWith2fa(), 'Prueba vieja');
    DB::table('accounts')->where('id', $old->account_id)->update(['billing_status' => 'trial', 'trial_ends_at' => now()->subMonth()]);
    statusOrders($this->busy, 400);
    statusOrders($this->calm, 5);

    $migration = require database_path('migrations/2027_10_19_810203_move_volume_brake_to_businesses.php');
    $migration->up();
    expect(BillingStatus::of($this->agency->id))->toBe(BillingStatus::ACTIVE)->and(statusOf($this->busy))->toBe([BillingStatus::SUSPENDED, false])
        ->and(statusOf($this->direct)[0])->toBe(BillingStatus::GRACE)->and(statusOf($old)[0])->toBe(BillingStatus::TRIAL);

    statusReview($this);
    expect(statusOf($this->busy))->toBe([BillingStatus::SUSPENDED, false])->and(statusOf($this->calm))->toBe([BillingStatus::ACTIVE, true])
        ->and(statusOf($this->direct)[0])->toBe(BillingStatus::GRACE)->and(statusOf($old)[0])->toBe(BillingStatus::TRIAL);

    $migration->down();
    expect(BillingStatus::of($this->agency->id))->toBe(BillingStatus::SUSPENDED);
});

it('una cuenta de un solo negocio frenado por volumen se cuenta y se factura como antes', function () {
    DB::table('workspaces')->where('id', $this->direct->id)->update(['usage_status' => 'suspended']);
    DB::table('workspaces')->where('id', $this->busy->id)->update(['usage_status' => 'suspended']);
    $all = BillingStatus::overallFor();
    expect($all[$this->directAccount->id])->toBe(BillingStatus::SUSPENDED)
        ->and($all[$this->agency->id])->toBe(BillingStatus::ACTIVE); // tiene otro cliente que sigue
    $this->actingAs($this->admin)->getJson('/api/platform/summary')->assertOk()->assertJsonPath('billing.suspended', 1);
});

it('un miembro sin permisos de la plataforma no cambia el estado', function () {
    $member = $this->addMember($this->direct, WorkspaceRole::Admin, twoFactor: true);
    $this->actingAs($member)->putJson('/api/platform/accounts/'.$this->directAccount->publicId().'/billing-status', ['status' => 'auto'])->assertForbidden();
});
