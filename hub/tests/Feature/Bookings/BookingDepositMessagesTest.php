<?php

use App\Domain\Bookings\Actions\AppointmentNotifier;
use App\Domain\Bookings\Actions\ChangeAppointment;
use App\Domain\Bookings\Chat\HoldChatMessages;
use App\Domain\Bookings\Holds\HoldNotifier;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Templates\Liquid\LiquidSandbox;
use App\Domain\Templates\Rendering\TemplateVariables;
use App\Domain\Templates\Support\VariableCatalog;

require_once __DIR__.'/BalanceFixtures.php';

/*
 * Lo que se le escribe a quien reservó con un anticipo (0.82.0, docs/diseno/anticipos-citas.md §3): la confirmación y los
 * recordatorios dicen cuánto queda, y quien paga lo que faltaba recibe «¡Recibimos tu pago…!». Uno que paga todo recibe los
 * textos de siempre.
 */

/** @return list<array<string, mixed>> lo que se le mandó a la persona por ese canal, en orden */
function depositSent($test, string $channel): array
{
    return array_values(array_map(fn ($m) => $m->context, array_filter($test->mailer->dispatched, fn ($m) => $m->channel->value === $channel)));
}

function depositLastMail($test): array
{
    $mails = depositSent($test, 'email');

    return end($mails) ?: [];
}

/** @return array<string, string> tipo de aviso => texto de WhatsApp de esa cita */
function depositText($test, Appointment $a, string $kind): string
{
    return bookingIn($test->ws, function () use ($test, $a, $kind): string {
        $payment = (new ReflectionMethod(AppointmentNotifier::class, 'payment'))->invoke(null, $a->refresh(), $test->service, $kind);

        return AppointmentNotifier::whatsAppText($test->ws, $kind, AppointmentNotifier::vars($test->ws, $a, $test->service), $test->service, $payment, $a->status === 'confirmed');
    });
}

it('la confirmación y los recordatorios dicen lo que pagó y lo que queda, hasta que ya no debe nada', function () {
    balanceSetup($this);
    $a = balanceBooked($this);
    $mail = depositLastMail($this);
    expect($mail['text'])->toContain('Recibimos tu pago de $24.000. Quedan $56.000 por pagar.')->toContain('Ver mi cita o pagar lo que falta: ')->and($mail['html'])->toContain('Ver mi cita o pagar lo que falta');

    $url = '/cita/'.$a->manage_token;
    expect(depositText($this, $a, 'confirmation'))->toContain('Recibimos tu pago de $24.000. Quedan $56.000 por pagar. Tu cita con')
        ->and(depositText($this, $a, 'reminder_24h'))->toContain('. Quedan $56.000 por pagar. Puedes pagarlos aquí: ')->toContain($url.' Responde «Reprogramar»');

    // De verdad: el recordatorio del día antes, por un WhatsApp sin plantillas.
    bookingIn($this->ws, fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'imagina_whats', 'display_name' => 'Ventas', 'status' => 'active', 'is_default' => true]));
    $this->travelTo($this->at->subHours(23));
    $this->artisan('igr:bookings:tick')->assertSuccessful();
    $reminder = collect($this->mailer->dispatched)->first(fn ($m) => str_contains((string) $m->idempotencyKey, ':reminder_') && $m->channel->value === 'whatsapp');
    expect($reminder?->context['text'])->toContain('Quedan $56.000 por pagar.');

    balanceCash($this, $a, '56000');
    expect(depositText($this, $a, 'reminder_24h'))->not->toContain('por pagar')->and(depositText($this, $a, 'confirmation'))->toContain('Recibimos tu pago de $80.000. Tu cita con');
});

it('una cita que se pagó completa recibe exactamente los textos de siempre', function () {
    balanceSetup($this, ['deposit_type' => 'full', 'deposit_value' => null]);
    $held = paidBook($this, $this->ana, $this->at);
    $sent = bookingIn($this->ws, fn () => HoldChatMessages::heldText($this->ws, $held->hold, $held->link));
    expect($sent)->toBe('Aparté tu hora: Soporte por horas, el miércoles 6 de enero a las 3:00 pm. Para confirmarla, paga $80.000 aquí antes de las 8:30 am: '.$held->link->url
        ."\nCuando entre el pago te confirmo por aquí.");
    bookingIn($this->ws, fn () => app(HoldNotifier::class)->unplaced($this->ws, $held->hold));
    expect(depositLastMail($this)['text'])->toContain('No tienes que pagar otra vez: elige otra aquí.')->not->toContain('Quedan');
    paidPay($this, $held->link);
    $a = paidAppointments($this)[0];
    $mail = depositLastMail($this);
    expect($mail['text'])->toContain("\n\nRecibimos tu pago de \$80.000.\n\n")->toContain('Ver, reprogramar o cancelar: ')->not->toContain('Quedan')
        ->and(depositText($this, $a, 'reminder_24h'))->toMatch('/^Te recordamos tu cita con Pinturas La 14: Soporte por horas, el .+\. Responde «Reprogramar» si necesitas otra hora\.$/u')
        ->and(depositText($this, $a, 'confirmation'))->toStartWith('¡Hola! Recibimos tu pago de $80.000. Tu cita con Pinturas La 14 quedó agendada')
        ->and(bookingIn($this->ws, fn () => AppointmentNotifier::vars($this->ws, $a, $this->service)['saldo']))->toBe('');
});

it('los correos de la hora apartada dicen lo que queda para después', function () {
    balanceSetup($this);
    $held = paidBook($this, $this->ana, $this->at);
    $mails = function (string $what, mixed ...$args) use ($held): string {
        bookingIn($this->ws, fn () => app(HoldNotifier::class)->{$what}($this->ws, $held->hold->refresh(), ...$args));

        return (string) (depositLastMail($this)['text'] ?? '');
    };
    expect($mails('held', $held->link))->toContain('$24.000')->toContain('Quedan $56.000 para el día de la cita.')
        ->and($mails('unplaced'))->toContain('No tienes que pagar otra vez: elige otra aquí. Quedan $56.000 para el día de la cita.');
});

it('al pagar lo que faltaba le escribe por el chat donde reservó, una sola vez', function () {
    balanceSetup($this);
    $chat = paidChat($this, $this->ana);
    $a = balanceBooked($this, request: ['conversation' => $chat]);
    $mails = count(depositSent($this, 'email'));
    $link = balanceLink($this, $a);
    expect($link->conversation_id)->toBe($chat->id);
    paidPay($this, $link, '9002');
    $said = array_column(depositSent($this, 'whatsapp'), 'text');
    expect($said)->toBe(['¡Recibimos tu pago de $56.000! Ya no debes nada de tu cita de Soporte por horas.'])->and(depositSent($this, 'email'))->toHaveCount($mails);
    paidNotify($this, '9002')->assertOk();
    expect(depositSent($this, 'whatsapp'))->toHaveCount(1);
});

it('si por el chat ya no se puede (se cerraron las 24 horas), va por correo', function () {
    balanceSetup($this);
    $a = balanceBooked($this, request: ['conversation' => paidChat($this, $this->ana)]);
    $link = balanceLink($this, $a);
    $this->mailer->respondWith(fn (OutboundMessage $m) => $m->channel->value === 'whatsapp' ? DispatchResult::denied('no_window') : null);
    paidPay($this, $link, '9002');
    expect(depositLastMail($this)['text'])->toContain('¡Recibimos tu pago de $56.000!')->toContain('Ya no debes nada de esta cita.');
});

it('sin chat va por correo, con lo que queda si fue solo una parte', function () {
    balanceSetup($this);
    $a = balanceBooked($this);
    // El equipo registró $20.000 en el negocio: eso no le escribe a nadie. El enlace cobra lo que queda.
    $before = count($this->mailer->dispatched);
    balanceCash($this, $a, '20000');
    expect($this->mailer->dispatched)->toHaveCount($before);
    $link = balanceLink($this, $a);
    // Mientras pagaba, el negocio le subió el precio: queda una parte.
    bookingIn($this->ws, fn () => Appointment::query()->whereKey($a->id)->update(['total' => '90000']));
    paidPay($this, $link, '9002');
    $mail = depositLastMail($this);
    expect($mail['subject'])->toBe('Recibimos tu pago: Soporte por horas')->and($mail['text'])->toContain('¡Recibimos tu pago de $36.000!')->toContain('Quedan $10.000 por pagar.')->toContain('Ver mi cita: ')->toContain('/cita/'.$a->manage_token);
});

it('si pagó algo que ya no debía, no le dice que «ya no debe nada»: el equipo recibe el aviso de devolverlo', function () {
    balanceSetup($this);
    $chat = paidChat($this, $this->ana);
    $a = balanceBooked($this, request: ['conversation' => $chat]);
    $link = balanceLink($this, $a);
    balanceCash($this, $a, '56000'); // pagó en el negocio con el enlace abierto
    paidPay($this, $link, '9002');
    expect(depositSent($this, 'whatsapp'))->toBe([])->and(implode(' ', balanceNotices($this)))->toContain('$56.000');
});

it('un cobro que no es de una cita no manda el mensaje del saldo', function () {
    balanceSetup($this);
    $chat = paidChat($this, $this->ana);
    $link = bookingIn($this->ws, fn () => PaymentLink::query()->create(['workspace_id' => $this->ws->id, 'payment_account_id' => $this->account->id, 'provider' => 'mercadopago', 'contact_id' => $this->ana->id,
        'conversation_id' => $chat->id, 'kind' => 'payment', 'concept' => 'Galón de pintura', 'amount' => '50000', 'currency' => 'COP', 'url' => 'https://mpago.test/x', 'external_id' => 'pref-x',
        'status' => 'pending', 'created_via' => 'inbox', 'expires_at' => now()->addDay()]));
    paidPay($this, $link, '9003');
    $said = array_column(depositSent($this, 'whatsapp'), 'text');
    expect($said)->toHaveCount(1)->and($said[0])->not->toContain('cita')->toContain('$50.000');
});

it('al cancelar, el aviso dice que se devuelve todo lo que pagó', function () {
    balanceSetup($this);
    $a = balanceBooked($this);
    balanceCash($this, $a, '20000');
    bookingIn($this->ws, fn () => app(ChangeAppointment::class)->cancel($this->ws, $a->refresh(), 'contact'));
    expect(depositLastMail($this)['text'])->toContain('$44.000')->not->toContain('Quedan');
});

it('las plantillas tienen lo que falta de la cita, y «$0» si no debe nada', function () {
    balanceSetup($this);
    $a = balanceBooked($this);
    $expr = collect(bookingIn($this->ws, fn () => VariableCatalog::groups($this->ws)))->firstWhere('key', 'cita')['items'][6]['expr'];
    // Como en la prueba real: la expresión del catálogo, con lo de la cita, en la moneda del negocio.
    $render = fn (): string => bookingIn($this->ws, fn () => app(LiquidSandbox::class)->render('Falta: '.$expr, ['cita' => AppointmentNotifier::vars($this->ws, $a->refresh(), $this->service)], app(TemplateVariables::class)->register($this->ws)));
    expect(preg_replace('/\s+/u', '', $render()))->toBe('Falta:$56.000');
    balanceCash($this, $a, '56000');
    expect($render())->toBe('Falta: $0');
});
