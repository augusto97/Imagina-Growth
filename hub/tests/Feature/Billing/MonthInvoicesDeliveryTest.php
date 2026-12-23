<?php

use App\Domain\Billing\Jobs\SendInvoiceJob;
use App\Domain\Billing\Mail\InvoiceMail;
use App\Domain\Billing\Models\BillingInvoice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

/*
 * «Facturar el mes» con correo no hace esperar ni queda a medias (0.84.0, P18): las facturas se crean al confirmar y cada correo (con
 * su PDF, que es lo que tarda) sale por la cola, con el avance a la vista. Antes iba todo en una petición y con 60 a 100 cuentas pasaba
 * del corte de 60 segundos.
 */

beforeEach(function () {
    Storage::fake('local');
    Mail::fake();
    Queue::fake([SendInvoiceJob::class]);
    $this->travelTo(now()->setDate(2027, 1, 12)->setTime(10, 0));
    $this->artisan('igr:plans:sync')->assertSuccessful();
    $this->admin = $this->userWith2fa(['is_platform_admin' => true]);
    $this->accounts = [];
    foreach (['Café Sierra', 'Dental Sonrisa', 'Moda Andina'] as $i => $name) {
        $ws = $this->workspaceFor($this->userWith2fa(), $name);
        DB::table('accounts')->where('id', $ws->account_id)->update(['name' => $name, 'country' => 'CO', 'plan_id' => 'conversaciones', 'billing_status' => 'active', 'billing_email' => "cobros{$i}@cliente.co"]);
        $this->accounts[$name] = $ws->account_id;
    }
    $this->issue = fn (bool $send = true) => $this->actingAs($this->admin)->postJson('/api/platform/invoices/batch', ['period' => '2027-01', 'send' => $send]);
    $this->run = fn () => $this->actingAs($this->admin)->getJson('/api/platform/invoices/run')->assertOk()->json('run');
    $this->invoice = fn (string $name): BillingInvoice => BillingInvoice::query()->where('account_id', $this->accounts[$name])->sole();
    /** Hace lo que haría la cola con cada factura; si el trabajo falla en todos sus intentos, avisa como Horizon. */
    $this->work = function (): void {
        $jobs = Queue::pushed(SendInvoiceJob::class);
        Queue::fake([SendInvoiceJob::class]);
        foreach ($jobs as $job) {
            try {
                app()->call([$job, 'handle']);
            } catch (Throwable $e) {
                $job->failed($e);
            }
        }
    };
});

it('crea las facturas al confirmar y deja los correos para la cola', function () {
    $res = ($this->issue)()->assertCreated();

    expect($res->json('created'))->toBe(3)->and($res->json('sending'))->toBe(3)->and($res->json('failed'))->toBe([])
        ->and(BillingInvoice::query()->where('status', 'draft')->count())->toBe(3)
        ->and(Storage::disk('local')->allFiles('billing'))->toBe([]);
    Mail::assertNothingSent();
    Queue::assertPushed(SendInvoiceJob::class, 3);
    expect(($this->run)())->toMatchArray(['total' => 3, 'sent' => 0, 'sending' => 3, 'failed' => []]);
});

it('cada correo sale con su PDF y el avance termina solo', function () {
    ($this->issue)();
    $first = Queue::pushed(SendInvoiceJob::class)->first();
    app()->call([$first, 'handle']);
    expect(($this->run)())->toMatchArray(['total' => 3, 'sent' => 1, 'sending' => 2]);

    ($this->work)();

    expect(($this->run)())->toMatchArray(['total' => 3, 'sent' => 3, 'sending' => 0, 'failed' => []])
        ->and(($this->invoice)('Café Sierra')->status)->toBe('sent')
        ->and(Storage::disk('local')->allFiles('billing'))->toHaveCount(3);
    // La primera pasó dos veces por la cola y no se envió dos veces.
    foreach (['cobros0@cliente.co', 'cobros1@cliente.co', 'cobros2@cliente.co'] as $to) {
        expect(Mail::sent(InvoiceMail::class, fn (InvoiceMail $m) => $m->hasTo($to)))->toHaveCount(1);
    }
});

it('una sin correo no frena a las demás y dice qué le falta', function () {
    DB::table('accounts')->where('id', $this->accounts['Dental Sonrisa'])->update(['billing_email' => null]);
    DB::table('workspace_user')->whereIn('workspace_id', DB::table('workspaces')->where('account_id', $this->accounts['Dental Sonrisa'])->pluck('id'))->delete();
    ($this->issue)();
    ($this->work)();

    $run = ($this->run)();
    $invoice = ($this->invoice)('Dental Sonrisa');
    expect($run)->toMatchArray(['total' => 3, 'sent' => 2, 'sending' => 0])
        ->and($run['failed'])->toBe([['id' => $invoice->publicId(), 'number' => $invoice->number, 'account' => 'Dental Sonrisa', 'reason' => 'no_email']])
        ->and($invoice->status)->toBe('draft');
});

it('si el correo no sale, se intenta otra vez; al final queda en borrador y se puede reenviar', function () {
    ($this->issue)();
    $mailer = Mail::getFacadeRoot();
    Mail::swap(new class
    {
        public function to(mixed $to): never
        {
            throw new RuntimeException('smtp');
        }
    });
    $job = Queue::pushed(SendInvoiceJob::class)->first();
    expect($job->tries)->toBe(3)->and(fn () => app()->call([$job, 'handle']))->toThrow(RuntimeException::class)
        ->and(($this->run)()['sending'])->toBe(3);
    ($this->work)();
    expect(collect(($this->run)()['failed'])->pluck('reason')->all())->toBe(['mail', 'mail', 'mail'])
        ->and(BillingInvoice::query()->where('status', 'draft')->count())->toBe(3);

    Mail::swap($mailer);
    $this->actingAs($this->admin)->postJson('/api/platform/invoices/run/retry')->assertOk()->assertJsonPath('run.sending', 3)->assertJsonPath('run.failed', []);
    ($this->work)();
    expect(($this->run)())->toMatchArray(['sent' => 3, 'sending' => 0, 'failed' => []]);
});

it('una que se anuló o se pagó mientras esperaba no se envía', function () {
    ($this->issue)();
    ($this->invoice)('Moda Andina')->forceFill(['status' => 'void'])->save();
    ($this->work)();

    expect(($this->run)())->toMatchArray(['total' => 3, 'sending' => 0, 'failed' => []])
        ->and(($this->invoice)('Moda Andina')->status)->toBe('void');
    Mail::assertSentCount(2 * 2); // el correo de cobro y el dueño de cada una de las otras dos
});

it('si no se puede crear la de un cliente, las demás salen y dice cuál faltó', function () {
    $bad = $this->accounts['Dental Sonrisa'];
    DB::connection()->beforeExecuting(function (string $sql, array $bindings) use ($bad): void {
        if (str_starts_with($sql, 'insert into `billing_invoices`') && in_array($bad, $bindings, true)) {
            throw new RuntimeException('se dañó');
        }
    });
    $res = ($this->issue)()->assertCreated();

    expect($res->json('created'))->toBe(2)->and($res->json('failed'))->toBe(['Dental Sonrisa'])
        ->and(BillingInvoice::query()->count())->toBe(2)
        ->and(($this->run)()['total'])->toBe(2);
});

it('sin enviar no hay nada en la cola, y el PDF se arma al bajarlo', function () {
    ($this->issue)(false)->assertJsonPath('sending', 0);
    Queue::assertNothingPushed();
    expect(($this->run)())->toBeNull();

    $invoice = ($this->invoice)('Café Sierra');
    expect($invoice->toPublicArray()['has_pdf'])->toBeTrue();
    $this->actingAs($this->admin)->get('/api/platform/invoices/'.$invoice->publicId().'/pdf')->assertOk()->assertHeader('content-type', 'application/pdf');
    expect(Storage::disk('local')->allFiles('billing'))->toHaveCount(1);
});

it('solo quien administra la plataforma ve el avance y reenvía', function () {
    $this->actingAs($this->userWith2fa())->getJson('/api/platform/invoices/run')->assertForbidden();
    $this->actingAs($this->userWith2fa())->postJson('/api/platform/invoices/run/retry')->assertForbidden();
});
