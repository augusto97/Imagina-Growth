<?php

use App\Domain\Agency\Reports\MonthlyReports;
use App\Domain\Billing\Invoices\InvoiceLifecycle;
use App\Domain\Billing\Invoices\IssueInvoice;
use App\Domain\Billing\Mail\InvoiceMail;
use App\Domain\Billing\Usage\BillingRecipients;
use App\Domain\Notices\Support\PlatformMail;
use App\Domain\Platform\Support\PlatformSupport;
use App\Domain\Reports\Mail\WeeklyReportMail;
use App\Domain\Reports\SendWeeklyReport;
use App\Domain\Workspaces\Enums\AccountType;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\Account;
use App\Domain\Workspaces\Support\WorkspaceOwners;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

/** 0.81.0: lo que es «para el dueño» llega a los administradores si el negocio no tiene dueño, y uno de ellos ve el plan y paga. */
beforeEach(function () {
    Storage::fake('local');
    Mail::fake();
    $this->artisan('igr:plans:sync')->assertSuccessful();
    $this->owner = $this->userWith2fa(['email' => 'duena@panaderia.co'])->refresh();
    $this->ws = $this->workspaceFor($this->owner, 'Panadería');
    $this->admin = $this->userWith2fa(['email' => 'admin@panaderia.co'])->refresh();
    $this->ws->users()->attach($this->admin->id, ['role' => 'admin']);
    $this->addMember($this->ws, WorkspaceRole::Marketing);
    DB::table('accounts')->where('id', $this->ws->account_id)->update(['plan_id' => 'tienda_inicio', 'billing_email' => null, 'country' => 'CO']);
    $this->account = Account::query()->find($this->ws->account_id);
    $this->withoutOwner = fn () => DB::table('workspace_user')->where('workspace_id', $this->ws->id)->where('user_id', $this->owner->id)->delete();
});

it('una sola regla: los dueños y, si no hay, los administradores', function () {
    expect(WorkspaceOwners::emails($this->ws))->toBe(['duena@panaderia.co'])
        ->and(BillingRecipients::for($this->account))->toBe(['duena@panaderia.co']);
    ($this->withoutOwner)();
    expect(WorkspaceOwners::emails($this->ws))->toBe(['admin@panaderia.co'])
        ->and(BillingRecipients::for($this->account))->toBe(['admin@panaderia.co'])
        ->and(MonthlyReports::recipients($this->ws)->pluck('email')->all())->toBe(['admin@panaderia.co'])
        ->and(app(CurrentWorkspace::class)->run($this->ws, fn () => PlatformMail::replyTo($this->ws)))->toBe('admin@panaderia.co');
    app(CurrentWorkspace::class)->run($this->ws, fn () => app(SendWeeklyReport::class)->handle($this->ws));
    Mail::assertQueued(WeeklyReportMail::class, fn ($m) => $m->hasTo('admin@panaderia.co'));
});

it('un dueño que apagó el informe no se lo pasa a los administradores', function () {
    DB::table('workspace_user')->where('workspace_id', $this->ws->id)->where('user_id', $this->owner->id)->update(['notifications' => json_encode(['monthly_report' => false])]);
    expect(MonthlyReports::recipients($this->ws)->all())->toBe([]);
});

it('sin dueño, el administrador ve las facturas, descarga el PDF, pide un plan y recibe el correo con el enlace para pagar', function () {
    $url = '/api/w/'.$this->ws->publicId().'/billing';
    $invoice = app(IssueInvoice::class)->handle($this->account, '2026-11', [['concept' => 'Plan', 'quantity' => 1, 'unit_price' => 149000]]);
    $abilities = fn () => collect($this->actingAs($this->admin)->getJson('/api/me')->assertOk()->json('workspaces'))->firstWhere('name', 'Panadería')['abilities'];
    expect($abilities())->not->toContain('manageBilling');
    $this->getJson($url)->assertOk()->assertJsonPath('can_manage_billing', false)->assertJsonPath('invoices', null);

    ($this->withoutOwner)();
    expect(app(InvoiceLifecycle::class)->send($invoice))->toBe(1);
    Mail::assertSent(InvoiceMail::class, fn (InvoiceMail $m) => $m->hasTo('admin@panaderia.co'));
    expect($abilities())->toContain('manageBilling');
    $this->getJson($url)->assertOk()->assertJsonPath('can_manage_billing', true)->assertJsonCount(1, 'invoices');
    $this->get($url.'/invoices/'.$invoice->publicId().'/pdf')->assertOk();
    $this->postJson($url.'/plan-request', ['plan_id' => 'crecimiento'])->assertCreated();
    // Marketing y el soporte de la plataforma no hacen las veces del dueño.
    $support = $this->userWith2fa(['is_platform_admin' => true])->refresh();
    app(PlatformSupport::class)->enter($support, $this->ws, 'Revisar su plan', '203.0.113.9');
    $this->actingAs($support)->getJson($url)->assertOk()->assertJsonPath('can_manage_billing', false);
});

it('en una agencia la factura le llega a la agencia, no a sus clientes, y sin dueña paga su equipo', function () {
    $agency = Account::query()->create(['type' => AccountType::Agency, 'name' => 'Agencia Sur', 'country' => 'CO', 'status' => 'active', 'plan_id' => 'tienda_inicio']);
    DB::table('workspaces')->where('id', $this->ws->id)->update(['account_id' => $agency->id]);
    $ws = $this->ws->refresh();
    $boss = $this->userWith2fa(['email' => 'jefa@agencia.co'])->refresh();
    $member = $this->userWith2fa(['email' => 'equipo@agencia.co'])->refresh();
    $agency->users()->attach($boss->id, ['role' => 'agency_owner']);
    $agency->users()->attach($member->id, ['role' => 'agency_member']);
    expect(BillingRecipients::for($agency))->toBe(['jefa@agencia.co'])
        ->and(BillingRecipients::for($agency, $ws))->toBe(['duena@panaderia.co', 'jefa@agencia.co']);

    $url = '/api/w/'.$ws->publicId().'/billing';
    $this->actingAs($member)->getJson($url)->assertOk()->assertJsonPath('can_manage_billing', false);
    $agency->users()->detach($boss->id);
    expect(BillingRecipients::for($agency))->toBe(['equipo@agencia.co']);
    $this->actingAs($member)->getJson($url)->assertOk()->assertJsonPath('can_manage_billing', true);
    // El administrador de un cliente nunca paga lo de la agencia, tenga o no dueño ese negocio.
    ($this->withoutOwner)();
    $this->actingAs($this->admin)->getJson($url)->assertOk()->assertJsonPath('can_manage_billing', false);
});
