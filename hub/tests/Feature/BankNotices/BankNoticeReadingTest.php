<?php

use App\Domain\BankNotices\Models\BankNoticePattern;
use App\Domain\BankNotices\Models\BankNoticeSender;
use App\Domain\BankNotices\Models\BankPayment;
use App\Domain\Messaging\Models\InboundEmail;
use App\Domain\Notices\Models\Notice;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use Tests\Feature\BankNotices\Support\BankNoticeFixtures;

uses(BankNoticeFixtures::class);

beforeEach(function () {
    $this->travelTo(now('America/Bogota')->setTime(15, 42));
    $this->setUpBank();
});

it('el primero se enseña y los siguientes se leen solos', function () {
    $first = $this->bank($this->notice($this->noticeText('ANA GOMEZ R', '$120.000', 'M0042917')));
    expect($first->state)->toBe('unread')->and($first->reason)->toBe('new')->and($first->amount)->toBeNull()
        ->and(Notice::withoutWorkspaceScope()->where('kind', 'payment.bank_teach')->count())->toBe(1);
    $fields = ['amount' => '120.000', 'payer' => 'ANA GOMEZ R', 'reference' => 'M0042917'];
    // Se puede leer de dos formas: lo dice la persona.
    $this->teach($first, $fields, do: 'check')->assertOk()->assertJsonPath('data.amount', null)->assertJsonPath('data.options', ['120000.00', '120.00']);
    $this->teach($first, $fields)->assertStatus(422)->assertJsonValidationErrors('value');
    $this->teach($first, $fields, '120000')->assertOk()->assertJsonPath('read', 1);
    $first->refresh();
    expect($first->state)->toBe('open')->and($first->amount)->toBe('120000.00')->and($first->currency)->toBe('COP')->and($first->payer)->toBe('ANA GOMEZ R')->and($first->reference)->toBe('M0042917')
        ->and($first->to_proven)->toBeTrue();

    $next = $this->bank($this->notice($this->noticeText('INVERSIONES DEL SUR DE LOS ANDES SAS', '$2.350.800')));
    expect($next->state)->toBe('open')->and($next->amount)->toBe('2350800.00')->and($next->payer)->toBe('INVERSIONES DEL SUR DE LOS ANDES SAS');
    $row = BankPayment::withoutWorkspaceScope()->toBase()->where('id', $next->id)->first();
    expect($row->payer)->not->toContain('INVERSIONES')->and($row->reference)->not->toBe($next->reference);
});

it('sin la firma del banco no se usa, aunque diga lo mismo', function (string $from, ?string $signer) {
    $this->knownBank();
    $payment = $this->bank($this->notice($this->noticeText(), signer: $signer, from: $from));
    expect($payment->state)->toBe('unproven')->and($payment->amount)->toBeNull()->and($payment->payer)->toBeNull();
    $this->actingAs($this->owner)->getJson("{$this->api}/bank-notices/payments/{$payment->publicId()}/words")->assertStatus(410);
    $this->actingAs($this->owner)->postJson("{$this->api}/bank-notices/payments/{$payment->publicId()}/teach", ['fields' => ['amount' => [1, 1]]])->assertStatus(409);
})->with([['Banco de Ejemplo <avisos@banco.example>', null], ['Banco de Ejemplo <avisos@banco.example>', 'otro-banco.example'], ['Banco de Ejemplo <avisos@alertas.banco.example>', null]]);

it('uno que se hace pasar por el banco desde otro dominio se pregunta, y se dice que se parece', function () {
    $this->knownBank();
    $payment = $this->bank($this->notice($this->noticeText(), signer: 'banc0.example', from: 'Banco de Ejemplo <avisos@banc0.example>'));
    expect($payment->state)->toBe('unread')->and($payment->reason)->toBe('new')->and($payment->amount)->toBeNull();
    $this->actingAs($this->owner)->getJson("{$this->api}/bank-notices")->assertOk()->assertJsonPath('waiting.0.domain', 'banc0.example')->assertJsonPath('waiting.0.like', 'banco.example')
        ->assertJsonPath('senders.0.domain', 'banco.example');
});

it('un aviso verdadero que le llegó a otra persona no cuenta', function () {
    $this->knownBank();
    $payment = $this->bank($this->notice($this->noticeText(), to: 'otra@persona.example'));
    expect($payment->state)->toBe('unread')->and($payment->reason)->toBe('recipient')->and($payment->amount)->toBeNull();
    // Y si le agregan encima el correo del negocio, la firma no lo cubre.
    $raw = "To: ventas@tienda.co\r\n".$this->notice($this->noticeText(), to: 'otra@persona.example');
    expect($this->bank($raw)->amount)->toBeNull();
});

it('el asunto que el banco no firmó no se lee', function () {
    $this->knownBank();
    $raw = preg_replace('/^Subject: .*$/m', "Subject: Transferencia rechazada\r\nSubject: Recibiste una transferencia", $this->notice($this->noticeText()), 1);
    expect($this->bank($raw)->covers('subject'))->toBeFalse();
});

it('el mismo aviso tres veces es un pago', function () {
    $this->knownBank();
    $raw = $this->notice($this->noticeText('ANA GOMEZ R', '$80.000', 'M555111'), id: 'uno@banco.example');
    $this->bank($raw);
    $this->bank($raw);
    // El banco lo volvió a mandar: otro correo, la misma referencia y la misma hora.
    expect($this->bank($this->notice($this->noticeText('ANA GOMEZ R', '$80.000', 'M555111'), id: 'dos@banco.example')))->toBeNull()
        ->and($this->bankPayments())->toHaveCount(1);
    // Con otra referencia es otro pago.
    $this->bank($this->notice($this->noticeText('ANA GOMEZ R', '$80.000', 'M555112')));
    expect($this->bankPayments())->toHaveCount(2)->and($this->bankPayments()[1]->maybe_same_as)->toBeNull();
    // Con la misma referencia y otra hora, se pregunta.
    $third = $this->bank($this->notice($this->noticeText('ANA GOMEZ R', '$80.000', 'M555112', at: now('America/Bogota')->subHours(5)->format('d/m/Y H:i'))));
    expect($third->maybe_same_as)->toBe($this->bankPayments()[1]->id);
});

it('una compra con la tarjeta se dice una vez que no es, y no vuelve ni queda guardada', function () {
    $this->knownBank();
    $buy = fn (string $shop): string => "Hola, PINTURAS LA 14\n\nRecibiste un cobro: realizaste una compra con tu tarjeta *1234 en {$shop}.\n\nValor  $35.000,00";
    $first = $this->bank($this->notice($buy('TIENDA UNO'), 'Compra con tu tarjeta'));
    expect($first->state)->toBe('unread')->and($first->reason)->toBe('changed');
    $this->actingAs($this->owner)->postJson("{$this->api}/bank-notices/payments/{$first->publicId()}/ignore")->assertOk();
    expect($this->bank($this->notice($buy('OTRO LOCAL'), 'Compra con tu tarjeta')))->toBeNull()
        ->and($this->bankPayments())->toHaveCount(0);
    $mail = InboundEmail::withoutWorkspaceScope()->orderByDesc('id')->firstOrFail();
    expect($mail->state)->toBe('taken')->and($mail->reason)->toBe('bank_ignored')->and($mail->subject)->toBeNull()->and($mail->content())->toBeNull()->and($mail->stored)->toBeFalse();
    expect($this->bank($this->notice($this->noticeText()))->state)->toBe('open');
});

it('si el banco cambia el correo lo dice una vez, y al enseñarlo se leen todos los que esperaban', function () {
    $this->knownBank();
    $new = fn (string $name, string $amount): string => "Pinturas La 14, te llegó plata\n\nTe enviaron una transferencia.\n\nMonto recibido: \${$amount}\nQuién envía: {$name}";
    $one = $this->bank($this->notice($new('ANA GOMEZ', '50.000,00'), 'Te llegó plata'));
    $two = $this->bank($this->notice($new('LUIS PEREZ', '70.000,00'), 'Te llegó plata'));
    expect($one->state)->toBe('unread')->and($one->reason)->toBe('changed')
        ->and(Notice::withoutWorkspaceScope()->where('kind', 'payment.bank_teach')->get()->filter(fn (Notice $n): bool => str_contains((string) $n->title, 'no sabemos leer')))->toHaveCount(1);
    $this->teach($one, ['amount' => '50.000,00', 'payer' => 'ANA GOMEZ'])->assertOk()->assertJsonPath('read', 2);
    expect($two->refresh()->amount)->toBe('70000.00')->and($two->payer)->toBe('LUIS PEREZ')
        // Los de antes se siguen leyendo.
        ->and($this->bank($this->notice($this->noticeText()))->state)->toBe('open')
        ->and(BankNoticeSender::withoutWorkspaceScope()->count())->toBe(1)->and(BankNoticePattern::withoutWorkspaceScope()->count())->toBe(2);
});

it('lo de un cliente, un boletín o un correo gratuito sigue su camino', function () {
    expect($this->arrives($this->mail('Hola, ya les transferí $120.000 del pedido 1042. ¿Me confirman?'))->state)->toBe('chat')
        ->and($this->bank($this->notice($this->noticeText(), signer: null, from: 'Banco <banco@gmail.com>')))->toBeNull()
        ->and($this->bank($this->notice("Ya puedes ver tu extracto de diciembre.\nSaldo: $900.000,00", 'Tu extracto', from: 'Banco <no-responder@banco.example>')))->toBeNull()
        ->and($this->bankPayments())->toHaveCount(0);
});

it('en una dirección donde no llegan avisos del banco no se mira nada', function () {
    ($this->in)(fn () => $this->box->forceFill(['bank_notices' => false])->save());
    expect($this->bank($this->notice($this->noticeText())))->toBeNull();
});

it('no aprende si no puede volver a leer lo mismo', function () {
    $payment = $this->bank($this->notice("Recibiste una transferencia.\n\nMonto: $5.000,00 $9.000,00 $7.000,00\nFecha: hoy", from: 'Banco <no-responder@banco.example>'));
    $this->teach($payment, ['amount' => '9.000,00'])->assertStatus(422);
    $this->teach($payment, ['amount' => 'Fecha'])->assertStatus(422);
    expect(BankNoticePattern::withoutWorkspaceScope()->count())->toBe(0);
});

it('solo enseña quien administra el negocio', function () {
    $payment = $this->bank($this->notice($this->noticeText()));
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->actingAs($agent)->getJson("{$this->api}/bank-notices")->assertOk()->assertJsonPath('waiting', [])->assertJsonPath('can.manage', false);
    $this->actingAs($agent)->getJson("{$this->api}/bank-notices/payments/{$payment->publicId()}/words")->assertForbidden();
    $this->actingAs($agent)->postJson("{$this->api}/bank-notices/payments/{$payment->publicId()}/ignore")->assertForbidden();
});
