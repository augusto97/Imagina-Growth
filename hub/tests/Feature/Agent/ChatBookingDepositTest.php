<?php

use App\Domain\Bookings\Chat\BalanceAgentTool;
use App\Domain\Bookings\Chat\BookingAgentTools;
use App\Domain\Bookings\Chat\ChatBookingIds;
use App\Domain\Bookings\Holds\ConfirmPaidHold;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Inbox\Contracts\ConversationAgent;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Support\AgentRun;
use App\Domain\Intelligence\Ai\Agent\Support\PromptBuilder;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Payments\Models\PaymentLink;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

require_once __DIR__.'/ChatBookingFixtures.php';

/*
 * Anticipos en el chat (0.82.0, docs/diseno/anticipos-citas.md §3): la persona ve siempre las dos cifras, y el agente responde
 * «¿cuánto me falta?» con la de la cita y da el enlace para pagarlo. «Soporte por horas» vale $80.000 y se reserva con $24.000.
 */
uses(MessagingFixtures::class);

beforeEach(function () {
    $this->setUpMessaging();
    cbrSetUp($this);
});

/** El servicio pide un anticipo del 30%. */
function cbdDeposit($test): void
{
    ($test->in)(fn () => $test->hours->forceFill(['deposit_type' => 'percent', 'deposit_value' => '30'])->save());
}

/** @param array<string, mixed> $attrs una cita reservada con $24.000 a la que le faltan $56.000 */
function cbdOwes($test, string $at = '2027-01-08 10:00', array $attrs = []): Appointment
{
    $money = ['balance_due' => $attrs['balance_due'] ?? '56000', 'balance_paid' => $attrs['balance_paid'] ?? '0'];
    $a = cbrAppointment($test, $test->hours, $at, array_diff_key($attrs, $money) + ['payment_status' => 'paid', 'price' => '24000', 'total' => '80000', 'currency' => 'COP']);
    ($test->in)(fn () => $a->forceFill($money)->save());

    return $a;
}

/** @return array{0: array<string, mixed>, 1: AgentRun} */
function cbdPay($test, Appointment $a, bool $organizing = true, bool $isTest = false, ?Conversation $chat = null): array
{
    return ($test->in)(function () use ($test, $a, $organizing, $isTest, $chat): array {
        $run = new AgentRun($test->ws, AgentSettings::current($test->ws->id), $test->site, ($chat ?? $test->chat)->fresh(), $test->contact->fresh(), $isTest);
        $run->organizing = $organizing;
        $tool = collect(app(BookingAgentTools::class)->for($run))->firstWhere('name', BalanceAgentTool::NAME);

        return [($tool->handler)(['appointment_id' => $a->publicId()]), $run];
    });
}

/** @return list<string> */
function cbdTools($test): array
{
    return ($test->in)(fn () => array_map(fn ($t) => $t->name, app(BookingAgentTools::class)
        ->for(new AgentRun($test->ws, AgentSettings::current($test->ws->id), $test->site, $test->chat->fresh(), $test->contact->fresh(), false))));
}

function cbdLinks($test): int
{
    return ($test->in)(fn () => PaymentLink::query()->count());
}

it('un negocio que cobra todo tiene las mismas herramientas y las mismas reglas de siempre', function () {
    $prompt = fn (array $tools) => ($this->in)(fn () => app(PromptBuilder::class)->system($this->ws, AgentSettings::current($this->ws->id), Channel::WhatsApp, $tools));
    $before = ['list_booking_services', 'offer_appointment_slots', 'my_appointments', 'reschedule_appointment', 'cancel_appointment'];
    expect(cbdTools($this))->toBe($before)->and($prompt($before))->not->toContain('anticipo')->not->toContain('due de my_appointments');

    cbdDeposit($this);
    expect(cbdTools($this))->toBe([...$before, 'pay_appointment_balance'])
        ->and($prompt([...$before, 'pay_appointment_balance']))->toContain('di siempre las dos cifras')->toContain('responde con due de my_appointments, sin hacer cuentas');
});

it('ofrece el servicio con las dos cifras ya calculadas', function () {
    cbdDeposit($this);
    $byName = collect(cbrTool($this, 'list_booking_services')[0]['services'])->keyBy('name');
    expect($byName['Soporte por horas'])->toMatchArray(['payment' => 'before', 'price' => '80000.00', 'deposit' => '24000.00', 'pay_later' => '56000.00', 'currency' => 'COP', 'pay_within_min' => 30]);

    [$out, $run] = cbrTool($this, 'offer_appointment_slots', ['service_id' => $this->hours->publicId()]);
    expect($out)->toMatchArray(['price' => '80000.00', 'deposit' => '24000.00', 'pay_later' => '56000.00'])->and($out['note'])->toContain('Se reserva con un anticipo')->not->toContain('Se paga antes')
        ->and($run->interactive['action']['sections'][0]['rows'][0]['description'])->toBe('Soporte por horas · 60 min · $80.000, reservas con $24.000');
});

it('en el chat: la hora con las dos cifras, el enlace del anticipo y la cita con lo que queda', function () {
    cbdDeposit($this);
    cbrTap($this, ChatBookingIds::service($this->hours->id));
    expect(cbrLast($this)['text'])->toStartWith('Estos son los horarios libres para Soporte por horas (60 min, $80.000). Se reserva con $24.000: al elegir te mando el enlace.');

    cbrTap($this, ChatBookingIds::book($this->hours->id, cbrAt('2027-01-07 15:00')));
    $link = ($this->in)(fn () => PaymentLink::query()->sole());
    expect($link->amount)->toBe('24000.00')
        ->and(cbrLast($this)['text'])->toStartWith('Aparté tu hora: Soporte por horas, el jueves 7 de enero a las 3:00 pm. Para confirmarla, paga $24.000 aquí antes de las 8:30 am: ')
        ->toContain("\nLos \$56.000 que faltan los pagas después.\nCuando entre el pago te confirmo por aquí.");

    [$out] = cbrTool($this, 'my_appointments');
    expect($out['held'][0])->toMatchArray(['status' => 'waiting', 'price' => '80000.00', 'deposit' => '24000.00', 'pay_later' => '56000.00', 'payment_link' => $link->url]);

    ($this->in)(function () use ($link): void {
        $link->forceFill(['status' => 'paid', 'paid_at' => now(), 'paid_amount' => $link->amount, 'provider_payment_id' => '9001'])->save();
        ConfirmPaidHold::dispatchSync($this->ws->id, $link->id);
    });
    expect(cbrLast($this)['text'])->toStartWith('¡Recibimos tu pago de $24.000! Tu cita quedó confirmada: Soporte por horas')
        ->toEndWith("\nQuedan \$56.000 por pagar. Puedes pagarlos en ese mismo enlace o el día de la cita.");
});

it('si pagó el anticipo y su hora se ocupó, elige otra sin volver a pagar y se le dice lo que queda', function () {
    cbdDeposit($this);
    $hold = cbrHold($this, ['status' => 'unplaced', 'price' => '24000', 'total' => '80000']);
    expect(cbrTool($this, 'my_appointments')[0]['held'][0])->toMatchArray(['status' => 'paid_choose_time', 'price' => '80000.00', 'amount_paid' => '24000.00', 'pay_later' => '56000.00']);
    [$out, $run] = cbrTool($this, 'offer_appointment_slots', ['service_id' => $this->hours->publicId()]);
    expect($out)->toMatchArray(['payment' => 'already_paid', 'amount_paid' => '24000.00', 'pay_later' => '56000.00'])->not->toHaveKey('deposit')
        ->and($out['note'])->toContain('Ya pagó el anticipo')
        ->and($run->interactive['action']['sections'][0]['rows'][0]['description'])->toBe('Soporte por horas · ya pagaste $24.000')
        ->and($run->interactive['action']['sections'][0]['rows'][0]['id'])->toStartWith('bk1:u:'.$hold->id.':');
});

it('«¿cuánto me falta?»: la cifra sale de la cita, con lo que ya pagó y si hay un pago en proceso', function () {
    $full = cbrAppointment($this, $this->hours, '2027-01-07 10:00', ['payment_status' => 'paid', 'price' => '80000', 'currency' => 'COP']);
    expect(cbrTool($this, 'my_appointments')[0])->not->toHaveKey('due_note')->and(cbrTool($this, 'my_appointments')[0]['appointments'][0]['paid'])->toBeTrue();

    $a = cbdOwes($this);
    [$out] = cbrTool($this, 'my_appointments');
    $rows = collect($out['appointments'])->keyBy('appointment_id');
    expect($rows[$full->publicId()])->toMatchArray(['paid' => true])->not->toHaveKey('due')
        ->and($rows[$a->publicId()])->toMatchArray(['payment' => 'deposit_paid', 'total' => '80000.00', 'due' => '56000.00', 'currency' => 'COP', 'due_status' => 'waiting'])->not->toHaveKey('paid')
        ->and($out['due_note'])->toContain('pay_appointment_balance')->and($out)->not->toHaveKey('past_with_due');

    // Una que ya pasó y todavía debe va aparte: se puede pagar, no reprogramar. Pasados 30 días ya no se paga por aquí.
    ($this->in)(fn () => $a->forceFill(['starts_at' => cbrAt('2027-01-02 10:00'), 'ends_at' => cbrAt('2027-01-02 11:00'), 'status' => 'completed'])->save());
    [$out] = cbrTool($this, 'my_appointments');
    expect($out['past_with_due'])->toHaveCount(1)->and($out['past_with_due'][0])->toMatchArray(['appointment_id' => $a->publicId(), 'service' => 'Soporte por horas', 'due' => '56000.00'])
        ->and(collect($out['appointments'])->pluck('appointment_id')->all())->toBe([$full->publicId()]);
    ($this->in)(fn () => $a->forceFill(['starts_at' => cbrAt('2026-11-02 10:00'), 'ends_at' => cbrAt('2026-11-02 11:00')])->save());
    expect(cbrTool($this, 'my_appointments')[0])->not->toHaveKey('past_with_due')->and(cbdPay($this, $a)[0])->toMatchArray(['ok' => false])->and(cbdLinks($this))->toBe(0);
});

it('el enlace de lo que falta: el mismo si lo vuelve a pedir, sin prender los cobros de la IA', function () {
    $a = cbdOwes($this);
    [$out, $run] = cbdPay($this, $a);
    $link = ($this->in)(fn () => PaymentLink::query()->sole());
    expect($out)->toMatchArray(['ok' => true, 'service' => 'Soporte por horas', 'when' => 'viernes 8 de enero a las 10:00 am', 'due' => '56000.00', 'currency' => 'COP', 'url' => $link->url])
        ->and([$link->kind, $link->amount, $link->balance_for, $link->contact_id])->toBe(['balance', '56000.00', $a->id, $this->contact->id])
        ->and($run->requiredLink)->toBe($link->url)->and($run->charge?->id)->toBe($link->id)
        ->and(cbdPay($this, $a)[0]['url'])->toBe($link->url)->and(cbdLinks($this))->toBe(1);

    ($this->in)(fn () => $link->forceFill(['processing_at' => now()])->save());
    expect(cbdPay($this, $a)[0])->toMatchArray(['ok' => false])->and(cbdPay($this, $a)[0]['note'])->toContain('Ya hay un pago en proceso')
        ->and(collect(cbrTool($this, 'my_appointments')[0]['appointments'])->firstWhere('appointment_id', $a->publicId())['due_status'])->toBe('processing');
});

it('en una sugerencia o en la prueba no crea nada: da la página de su cita', function (bool $organizing, bool $isTest) {
    [$out, $run] = cbdPay($this, cbdOwes($this), $organizing, $isTest);
    expect($out)->toMatchArray(['ok' => true, 'due' => '56000.00'])->and($out['url'])->toContain('/cita/')->and($run->charge)->toBeNull()->and($run->requiredLink)->toBeNull()
        ->and(cbdLinks($this))->toBe(0);
})->with(['sugerencia' => [false, false], 'prueba del panel' => [true, true]]);

it('sin deuda, de otra persona o con la pasarela caída, no promete un enlace', function () {
    cbdDeposit($this);
    expect(cbdPay($this, cbdOwes($this, attrs: ['balance_due' => '0', 'balance_paid' => '56000']))[0])->toMatchArray(['ok' => false])
        ->and(cbdPay($this, cbdOwes($this, '2027-01-08 11:00', ['status' => 'cancelled']))[0])->toMatchArray(['ok' => false]);
    $other = bookingContact($this->ws, ['email' => 'luis@example.com', 'phone' => '+573009998877']);
    expect(fn () => cbdPay($this, cbdOwes($this, '2027-01-08 12:00', ['contact_id' => $other->id])))->toThrow(InvalidArgumentException::class, 'no es de esta persona');

    $this->mpFails = true;
    [$out, $run] = cbdPay($this, cbdOwes($this, '2027-01-08 14:00'));
    expect($out)->toMatchArray(['ok' => false])->not->toHaveKey('url')->and($out['note'])->toContain('No se pudo crear el enlace')->and($run->charge)->toBeNull();
});

it('en el chat de la web no dice cuánto debe otra persona, solo lo que se reservó ahí mismo', function () {
    $account = ($this->in)(fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'web', 'provider' => 'web', 'display_name' => 'Web', 'status' => 'active',
        'external_id' => $this->site->publicId()]));
    $chat = cbrChat($this, $account);
    $a = cbdOwes($this);
    $row = cbrTool($this, 'my_appointments', chat: $chat)[0]['appointments'][0];
    expect($row)->not->toHaveKey('due')->not->toHaveKey('total')->not->toHaveKey('amount_paid')->and($row['payment_note'])->toContain('no digas cifras')
        ->and(cbdPay($this, $a, chat: $chat)[0])->toMatchArray(['ok' => false])->and(cbdLinks($this))->toBe(0);

    $deposit = ($this->in)(fn () => PaymentLink::query()->create(['workspace_id' => $this->ws->id, 'payment_account_id' => $this->money->id, 'provider' => 'mercadopago', 'contact_id' => $this->contact->id,
        'conversation_id' => $chat->id, 'kind' => 'payment', 'concept' => 'Soporte por horas', 'amount' => '24000', 'paid_amount' => '24000', 'currency' => 'COP', 'url' => 'https://mpago.test/abc',
        'status' => 'paid', 'created_via' => 'booking']));
    ($this->in)(fn () => $a->forceFill(['payment_link_id' => $deposit->id])->save());
    expect(cbrTool($this, 'my_appointments', chat: $chat)[0]['appointments'][0])->toMatchArray(['due' => '56000.00', 'amount_paid' => '24000.00'])
        ->and(cbdPay($this, $a, chat: $chat)[0])->toMatchArray(['ok' => true, 'due' => '56000.00'])->and(cbdLinks($this))->toBe(2);
});

it('de punta a punta: responde cuánto falta y manda el enlace; una cifra que no está en los hechos no sale', function () {
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    $say = function (string $text): AgentTurn {
        $inbound = ($this->in)(fn () => Message::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel_account_id' => $this->chat->channel_account_id, 'channel' => 'whatsapp',
            'provider' => 'meta_cloud', 'provider_message_id' => 'wamid.'.Str::random(8), 'direction' => 'in', 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'received',
            'payload' => ['type' => 'text', 'text' => $text], 'conversation_id' => $this->chat->id]));
        ($this->in)(fn () => app(ConversationAgent::class)->onInbound($this->chat->fresh(), $inbound));

        return ($this->in)(fn () => AgentTurn::query()->where('inbound_message_id', $inbound->id)->firstOrFail());
    };
    $a = cbdOwes($this);
    FakeAiGateway::install()->callTool('my_appointments', [])->reply('De tu cita del viernes 8 de enero a las 10:00 am te faltan $56.000. ¿Quieres pagarlos ahora?');
    expect($say('¿Cuánto me falta por pagar de mi cita?')->status)->toBe('replied')->and(cbrLast($this)['text'])->toContain('te faltan $56.000')->and(cbdLinks($this))->toBe(0);

    FakeAiGateway::install()->callTool('pay_appointment_balance', ['appointment_id' => $a->publicId()])->reply('¡Claro! Aquí puedes pagar los $56.000 que faltan.');
    expect($say('Sí, mándame el enlace para pagar')->status)->toBe('replied');
    $link = ($this->in)(fn () => PaymentLink::query()->sole());
    expect(cbrLast($this)['text'])->toContain('$56.000')->toContain('https://go.test/c/') // el enlace corto de siempre
        ->and([$link->kind, $link->amount])->toBe(['balance', '56000.00']);

    FakeAiGateway::install()->callTool('my_appointments', [])->reply('Te faltan $50.000.')->reply('Te faltan $50.000.')->reply('Te faltan $50.000.');
    expect($say('¿Y cuánto era?')->status)->not->toBe('replied');
});
