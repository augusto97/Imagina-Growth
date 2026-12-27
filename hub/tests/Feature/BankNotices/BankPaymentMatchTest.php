<?php

use App\Domain\BankNotices\Matching\PaymentMatcher;
use App\Domain\BankNotices\Models\BankPayment;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Support\Pipelines;
use Illuminate\Support\Facades\DB;
use Tests\Feature\BankNotices\Support\BankNoticeFixtures;

uses(BankNoticeFixtures::class);

/*
 * De quién es cada pago (0.96.0): uno claro, varios posibles o ninguno son tres cosas distintas, y entre dos que pueden ser nunca se escoge.
 */
beforeEach(function () {
    $this->travelTo(now('America/Bogota')->setTime(15, 42));
    $this->setUpBank();
    $this->knownBank();
    $this->ana = $this->person('Ana', 'Gómez');
    $this->luis = $this->person('Luis', 'Pérez');
    $this->paid = fn (string $name, string $amount = '$120.000', ?string $ref = null): BankPayment => $this->bank($this->notice($this->noticeText($name, $amount, $ref)));
});

it('uno solo espera ese valor, y se llama igual', function () {
    $this->order($this->ana, '120000', '1042');
    $this->order($this->luis, '90000', '1043');
    expect($this->owners(($this->paid)('GOMEZ RUIZ ANA M')))->toBe(['one', 'Pedido #1042 · same']);
});

it('lo paga otra persona: se propone, y se dice que el nombre no es el mismo', function () {
    $this->order($this->ana, '120000', '1042');
    expect($this->owners(($this->paid)('LUIS PEREZ')))->toBe(['one', 'Pedido #1042 · other']);
});

it('dos personas con el mismo valor: el nombre lo decide; sin nombre, se pregunta', function () {
    $this->order($this->ana, '120000', '1042');
    $this->order($this->luis, '120000', '1043');
    expect($this->owners(($this->paid)('LUIS PEREZ')))->toBe(['one', 'Pedido #1043 · same', 'Pedido #1042 · other'])
        ->and($this->owners(($this->paid)('CARLOS RUIZ'))[0])->toBe('several');
    // Otra Ana Gómez con el mismo valor.
    $this->order($this->person('Ana María', 'Gómez'), '120000', '1044');
    expect($this->owners(($this->paid)('ANA GOMEZ'))[0])->toBe('several');
    // De uno no se sabe el nombre completo: no se puede descartar.
    $this->order($this->person('Lucho'), '80000', '1045');
    $this->order($this->luis, '80000', '1046');
    expect($this->owners(($this->paid)('LUIS PEREZ', '$80.000'))[0])->toBe('several');
});

it('el comprobante del chat con la misma referencia pesa más que el nombre', function () {
    $this->order($this->ana, '120000', '1042');
    $this->order($this->luis, '120000', '1043');
    $this->receipt($this->chatOf($this->ana), '120000', 'M-0042917');
    expect($this->owners(($this->paid)('LUIS PEREZ', ref: 'M0042917')))->toBe(['one', 'Pedido #1042 · other · reference', 'Pedido #1043 · same'])
        // Con otra referencia, ese comprobante es de otro pago.
        ->and($this->owners(($this->paid)('LUIS PEREZ', ref: 'M0042999')))->toBe(['one', 'Pedido #1043 · same', 'Pedido #1042 · other']);
    // Un comprobante sin referencia y el nombre de otro: se pregunta.
    $this->receipt($this->chatOf($this->person('Rosa', 'Díaz')), '120000');
    $this->order($this->person('Marta', 'León'), '55000', '1050');
    $marta = $this->order($this->person('Marta', 'Ríos'), '55000', '1051');
    $this->receipt($this->chatOf($marta->contact_id === null ? $this->ana : Contact::withoutWorkspaceScope()->findOrFail($marta->contact_id)), '55000');
    expect($this->owners(($this->paid)('MARTA LEON', '$55.000'))[0])->toBe('several');
});

it('un valor que no es justo dice cuánto falta o cuánto sobra, y no se da por hecho', function () {
    $this->order($this->ana, '125000', '1042');
    expect($this->owners(($this->paid)('ANA GOMEZ')))->toBe(['none', 'Pedido #1042 · same · -5000.00'])
        ->and($this->owners(($this->paid)('ANA GOMEZ', '$130.000')))->toBe(['none', 'Pedido #1042 · same · 5000.00'])
        ->and($this->owners(($this->paid)('CARLOS RUIZ')))->toBe(['none']);
    // El valor justo es de otra persona, y quien paga debe algo parecido: hay duda.
    $this->order($this->luis, '120000', '1043');
    expect($this->owners(($this->paid)('ANA GOMEZ'))[0])->toBe('several');
});

it('no propone lo cancelado, lo de contraentrega, lo de otra moneda, lo muy viejo ni lo que se pidió después', function () {
    $this->order($this->ana, '120000', '1', ['status' => 'cancelled']);
    $this->order($this->ana, '120000', '2', ['is_cod' => true]);
    $this->order($this->ana, '120000', '3', ['currency' => 'USD']);
    $this->order($this->ana, '120000', '4', ['created_at' => now()->subDays(21)]);
    $payment = ($this->paid)('ANA GOMEZ');
    $this->travel(5)->hours();
    $this->order($this->ana, '120000', '5', ['created_at' => now()]);
    expect($this->owners($payment))->toBe(['none']);
});

it('lo que ya se pagó por otro lado se dice', function () {
    $this->order($this->ana, '120000', '1042', ['is_paid' => true, 'status' => 'processing', 'paid_at' => now()->subHour()]);
    $this->order($this->luis, '120000', '1043', ['is_paid' => true, 'status' => 'processing', 'paid_at' => now()->subHour()]);
    expect($this->owners(($this->paid)('ANA GOMEZ')))->toBe(['none', 'Pedido #1042 · same · paid']);
});

it('un enlace de cobro también espera; con su pago en camino en la pasarela, no', function () {
    $this->payLink($this->ana, '120000', 'Asesoría');
    $this->payLink($this->luis, '300000', 'Curso', ['processing_at' => now()]);
    expect($this->owners(($this->paid)('ANA GOMEZ')))->toBe(['one', 'Asesoría · same'])
        ->and($this->owners(($this->paid)('LUIS PEREZ', '$300.000')))->toBe(['none']);
});

it('quien mandó el comprobante sin deber nada aparece con su venta abierta', function () {
    ($this->in)(fn () => Lead::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->ana->id, 'pipeline_id' => Pipelines::default($this->ws->id)->id, 'stage' => 'new', 'service' => 'Pintar la sala', 'origin' => 'manual']));
    $this->receipt($this->chatOf($this->ana), '120000');
    $this->receipt($this->chatOf($this->luis), '120000');
    expect($this->owners(($this->paid)('ANA GOMEZ')))->toBe(['none', 'Su venta abierta: Pintar la sala · same · amount', 'Sin nada pendiente · other · amount']);
});

it('cruza muchos pagos sin una consulta por cada uno', function () {
    foreach (range(1, 6) as $n) {
        $this->order($this->ana, (string) (10000 * $n), "20{$n}");
        ($this->paid)('ANA GOMEZ', '$'.(10 * $n).'.000');
    }
    $payments = $this->bankPayments()->all();
    ($this->in)(function () use ($payments): void {
        DB::enableQueryLog();
        $matcher = PaymentMatcher::for($this->ws->id, ...$payments);
        foreach ($payments as $payment) {
            expect($matcher->match($payment)->state)->toBe('one');
        }
        expect(count(DB::getQueryLog()))->toBeLessThanOrEqual(10);
    });
});
