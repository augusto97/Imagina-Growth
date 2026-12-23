<?php

use App\Domain\Billing\Invoices\InvoiceLifecycle;
use App\Domain\Billing\Invoices\IssueInvoice;
use App\Domain\Billing\Mail\InvoiceMail;
use App\Domain\Billing\Models\BillingInvoice;
use App\Domain\Billing\Models\BillingPayment;
use App\Domain\Billing\Usage\BillingStatus;
use App\Domain\Workspaces\Models\Account;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Plataforma → Facturas (0.81.0): buscarlas, enviarlas diciendo a cuántos llegó, y marcar a mano con vuelta atrás. */
beforeEach(function () {
    Storage::fake('local');
    Mail::fake();
    $this->artisan('igr:plans:sync')->assertSuccessful();
    $this->admin = $this->userWith2fa(['is_platform_admin' => true, 'name' => 'Equipo Plataforma']);
    $this->ws = $this->workspaceFor($this->userWith2fa(['email' => 'duena@pinturas.co']));
    DB::table('accounts')->where('id', $this->ws->account_id)->update(['name' => 'Pinturas 100%', 'legal_name' => 'Colores S.A.S.', 'plan_id' => 'tienda_inicio', 'country' => 'CO', 'billing_email' => 'cobros@pinturas.co']);
    $this->account = Account::query()->find($this->ws->account_id);
    $this->other = Account::query()->find($this->workspaceFor($this->userWith2fa(), 'Ferretería')->account_id);
    DB::table('accounts')->where('id', $this->other->id)->update(['name' => 'Ferretería El Tornillo', 'billing_email' => null]);
    $this->actingAs($this->admin);
});

function platformInvoice(Account $account, string $status = 'draft', array $attributes = []): BillingInvoice
{
    $invoice = app(IssueInvoice::class)->handle($account, '2026-11', [['concept' => 'Plan', 'quantity' => 1, 'unit_price' => 149000]], 'COP');
    $invoice->forceFill(['status' => $status, 'sent_at' => $status === 'draft' ? null : now()] + $attributes)->save();

    return $invoice->refresh();
}

function invoicePost($test, BillingInvoice $invoice, string $action, array $data = [])
{
    return $test->postJson('/api/platform/invoices/'.$invoice->publicId().'/'.$action, $data);
}

it('lista todas con las vencidas primero, buscador, estado y las de un solo cliente', function () {
    $old = platformInvoice($this->account, 'overdue', ['created_at' => now()->subMonths(3)]);
    $paid = platformInvoice($this->account, 'paid', ['created_at' => now()->subDay()]);
    $draft = platformInvoice($this->other, 'draft');
    $numbers = fn (string $query) => $this->getJson('/api/platform/invoices?'.$query)->assertOk()->json('data.*.number');

    expect($numbers(''))->toBe([$old->number, $draft->number, $paid->number])
        ->and($numbers('status=paid'))->toBe([$paid->number])
        ->and($numbers('q=tornillo'))->toBe([$draft->number])
        ->and($numbers('q=colores'))->toBe([$old->number, $paid->number]) // la razón social también
        ->and($numbers('q='.$draft->number))->toBe([$draft->number])
        ->and($numbers('q='.rawurlencode('100%')))->toBe([$old->number, $paid->number])
        ->and($numbers('q='.rawurlencode('%')))->toBe([$old->number, $paid->number]) // el % se busca tal cual
        ->and($numbers('account='.$this->other->publicId()))->toBe([$draft->number]);
    $this->getJson('/api/platform/invoices?account=acc_no_existe')->assertNotFound();
    $this->getJson('/api/platform/invoices?status=inventado')->assertStatus(422);
    $this->getJson('/api/platform/overview')->assertOk()->assertJsonMissingPath('invoices');
});

it('trae el resto con «ver más»', function () {
    $row = platformInvoice($this->account)->getAttributes();
    $rows = [];
    for ($i = 0; $i < 34; $i++) {
        $rows[] = ['id' => strtoupper((string) Str::ulid()), 'number' => 'IGR-T-'.$i] + $row;
    }
    DB::table('billing_invoices')->insert($rows);
    $this->getJson('/api/platform/invoices')->assertOk()->assertJsonCount(30, 'data')->assertJsonPath('total', 35)->assertJsonPath('has_more', true);
    $this->getJson('/api/platform/invoices?page=2')->assertOk()->assertJsonCount(5, 'data')->assertJsonPath('has_more', false);
});

it('dice a cuántos correos salió; si no salió a ninguno, sigue en borrador y se puede reenviar', function () {
    invoicePost($this, platformInvoice($this->account), 'send')->assertOk()->assertJsonPath('sent_to', 2)->assertJsonPath('status', 'sent');

    // Sin correo de cobro ni nadie en el negocio no hay a quién mandarla.
    DB::table('workspace_user')->whereIn('workspace_id', DB::table('workspaces')->where('account_id', $this->other->id)->select('id'))->delete();
    $invoice = platformInvoice($this->other);
    invoicePost($this, $invoice, 'send')->assertOk()->assertJsonPath('sent_to', 0)->assertJsonPath('status', 'draft')->assertJsonPath('sent_at', null);
    $this->postJson('/api/platform/accounts/'.$this->other->publicId().'/invoices', ['period' => '2026-12', 'send' => true, 'lines' => [['concept' => 'Plan', 'quantity' => 1, 'unit_price' => 10]]])
        ->assertCreated()->assertJsonPath('sent_to', 0)->assertJsonPath('status', 'draft');
    $this->patchJson('/api/platform/accounts/'.$this->other->publicId(), ['billing_email' => 'pagos@tornillo.co'])->assertOk();
    invoicePost($this, $invoice, 'send')->assertOk()->assertJsonPath('sent_to', 1)->assertJsonPath('status', 'sent');
    Mail::assertSent(InvoiceMail::class, fn (InvoiceMail $m) => $m->hasTo('pagos@tornillo.co'));
    $log = json_decode((string) DB::table('audit_logs')->where('action', 'platform.invoice_send')->orderBy('id')->skip(1)->value('changes'), true);
    expect($log)->toMatchArray(['number' => $invoice->number, 'sent_to' => 0]);
});

it('si el correo falla no queda como enviada', function () {
    $invoice = platformInvoice($this->account);
    Mail::shouldReceive('to')->andThrow(new RuntimeException('smtp'));
    expect(app(InvoiceLifecycle::class)->send($invoice))->toBe(0)->and($invoice->refresh()->status)->toBe('draft');
});

it('el lote del mes dice cuáles no se pudieron enviar', function () {
    DB::table('accounts')->where('id', $this->other->id)->update(['plan_id' => 'tienda_inicio', 'country' => 'CO', 'billing_email' => null]);
    DB::table('workspace_user')->whereIn('workspace_id', DB::table('workspaces')->where('account_id', $this->other->id)->select('id'))->delete();
    $this->postJson('/api/platform/invoices/batch', ['send' => true])->assertCreated()->assertJsonPath('created', 2)->assertJsonPath('sending', 2);
    // Aquí la cola trabaja de una vez (0.84.0, `MonthInvoicesDeliveryTest`): el avance dice cuál no salió y por qué.
    $failed = $this->getJson('/api/platform/invoices/run')->assertOk()->assertJsonPath('run.sent', 1)->assertJsonCount(1, 'run.failed')->json('run.failed.0');
    expect($failed['reason'])->toBe('no_email')
        ->and(BillingInvoice::query()->where('number', $failed['number'])->sole())->account_id->toBe($this->other->id)->status->toBe('draft');
});

it('marca pagada con fecha y medio, y deshacerla la devuelve a vencida con su freno', function () {
    $invoice = platformInvoice($this->account, 'overdue', ['due_at' => now()->subDays(3)]);
    $this->artisan('igr:billing:status')->assertSuccessful();
    invoicePost($this, $invoice, 'paid', ['paid_at' => now()->addDays(2)->toDateString()])->assertStatus(422);
    invoicePost($this, $invoice, 'paid', ['method' => 'trueque'])->assertStatus(422);
    $day = now()->subDays(2)->toDateString();
    invoicePost($this, $invoice, 'paid', ['paid_at' => $day, 'method' => 'transfer'])->assertOk()->assertJsonPath('status', 'paid');
    expect($invoice->refresh()->paid_at?->toDateString())->toBe($day);

    // Entre el pago y el «Deshacer» la cuenta vuelve a la normalidad; al deshacer, otra vez a gracia.
    $row = $this->getJson('/api/platform/invoices?q='.$invoice->number)->assertOk()->json('data.0');
    expect($row)->toMatchArray(['paid_method' => 'transfer', 'settled_by' => 'Equipo Plataforma', 'can_undo' => true]);
    invoicePost($this, $invoice, 'undo')->assertOk()->assertJsonPath('status', 'overdue')->assertJsonPath('paid_at', null);
    expect(BillingStatus::of($this->account->id))->toBe(BillingStatus::GRACE);
    invoicePost($this, $invoice, 'undo')->assertStatus(422);
    $log = DB::table('audit_logs')->whereIn('action', ['platform.invoice_paid', 'platform.invoice_undo'])->orderBy('id')->get(['action', 'changes', 'user_id']);
    expect($log->pluck('action')->all())->toBe(['platform.invoice_paid', 'platform.invoice_undo'])
        ->and(json_decode((string) $log[0]->changes, true))->toMatchArray(['number' => $invoice->number, 'method' => 'transfer', 'paid_at' => $day]);
});

it('deshacer vuelve cada una a donde estaba: borrador si no se había enviado, enviada si no se ha vencido', function () {
    $draft = platformInvoice($this->account);
    $sent = platformInvoice($this->account, 'sent', ['due_at' => now()->addDays(5)]);
    foreach ([[$draft, 'draft'], [$sent, 'sent']] as [$invoice, $status]) {
        invoicePost($this, $invoice, 'void')->assertOk()->assertJsonPath('status', 'void');
        invoicePost($this, $invoice, 'void')->assertStatus(422);
        invoicePost($this, $invoice, 'undo')->assertOk()->assertJsonPath('status', $status);
    }
});

it('no deshace lo que se pagó en línea, lo de un cobro automático ni lo que ya se reemplazó', function () {
    $online = platformInvoice($this->account, 'sent');
    app(InvoiceLifecycle::class)->markPaid($online); // la cobró una pasarela
    invoicePost($this, $online, 'undo')->assertStatus(422);

    // Marcada a mano, pero además entró dinero por la pasarela (aunque después se devolviera).
    foreach (['approved', 'reversed'] as $status) {
        $both = platformInvoice($this->account, 'sent');
        invoicePost($this, $both, 'paid')->assertOk();
        BillingPayment::query()->create(['account_id' => $this->account->id, 'invoice_id' => $both->id, 'provider' => 'mercadopago', 'kind' => 'payment', 'external_id' => 'mp-'.$status, 'status' => $status, 'amount' => '149000', 'currency' => 'COP', 'test' => false]);
        invoicePost($this, $both, 'undo')->assertStatus(422);
        expect($this->getJson('/api/platform/invoices?q='.$both->number)->json('data.0.can_undo'))->toBeFalse();
    }

    $auto = platformInvoice($this->account, 'sent', ['source' => 'subscription']);
    invoicePost($this, $auto, 'paid')->assertOk();
    invoicePost($this, $auto, 'undo')->assertStatus(422);

    $void = platformInvoice($this->other, 'sent');
    invoicePost($this, $void, 'void')->assertOk();
    $this->travel(1)->minutes();
    platformInvoice($this->other, 'sent');
    invoicePost($this, $void, 'undo')->assertStatus(422)->assertJsonPath('message', 'Ya hay otra factura de ese mes: si revives esta, se cobraría dos veces.');
});

it('solo la plataforma ve y cambia las facturas de todos', function () {
    $invoice = platformInvoice($this->account, 'sent');
    $owner = $this->ws->users()->first();
    $this->actingAs($owner)->getJson('/api/platform/invoices')->assertForbidden();
    invoicePost($this->actingAs($owner), $invoice, 'undo')->assertForbidden();
});
