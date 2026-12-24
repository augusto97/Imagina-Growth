<?php

use App\Domain\Bookings\Chat\ChatBookingIds;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Inbox\Contracts\ConversationAgent;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Message;
use App\Domain\Payments\Models\PaymentLink;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

require_once __DIR__.'/ChatBookingFixtures.php';

/*
 * En qué quedó el pago de una cita cancelada, dicho en el chat (0.85.0, docs/diseno/anticipos-citas.md §5.4): si le devolvieron una parte,
 * cuánto de cuánto, y nunca «no se devuelve» ni la cifra completa. El agente lo lee ya escrito: no calcula nada.
 */
uses(MessagingFixtures::class);

beforeEach(function () {
    $this->setUpMessaging();
    cbrSetUp($this);
});

/** @param array<string, mixed> $money una cita de $80.000 ya cancelada: `refunded_amount`, lo que se le devolvió a medias, y `refund_agreed`, lo que se acordó devolverle */
function crtCancelled($test, string $status, array $money = []): Appointment
{
    $a = cbrAppointment($test, $test->hours, '2027-01-08 10:00', ['status' => 'cancelled', 'payment_status' => $status, 'price' => '80000', 'currency' => 'COP']);
    ($test->in)(fn () => $a->forceFill($money)->save());

    return $a;
}

it('si vuelve a tocar «cancelar», le dice en qué quedó su pago', function (string $status, ?string $back, string $says, ?string $agreed = null) {
    cbrTap($this, ChatBookingIds::cancel(crtCancelled($this, $status, ['refunded_amount' => $back, 'refund_agreed' => $agreed])->id));
    expect(cbrLast($this)['text'])->toBe('Esa cita ya estaba cancelada. '.$says);
})->with([
    'una parte' => ['paid', '60000', 'Te devolvimos $60.000 de $80.000.'],
    'todo' => ['refunded', null, 'Te devolvimos $80.000.'],
    'por devolver' => ['refund_due', null, 'Te devolvemos $80.000; el equipo te confirma cuando salga.'],
    'por devolver lo que falta' => ['refund_due', '60000', 'Ya te devolvimos $60.000. Te devolvemos $20.000; el equipo te confirma cuando salga.'],
    'nada' => ['paid', null, 'El pago no se devuelve.'],
    'por devolver la parte que se acordó' => ['refund_due', null, 'Te devolvemos $60.000 de $80.000; el equipo te confirma cuando salga.', '60000'],
    'la parte que se acordó va por la mitad' => ['refund_due', '30000', 'Te devolvemos $60.000 de $80.000: ya salieron $30.000 y faltan $30.000.', '60000'],
]);

it('una cita que no pagó se responde como siempre', function () {
    $a = cbrAppointment($this, $this->hours, '2027-01-08 10:00', ['status' => 'cancelled']);
    cbrTap($this, ChatBookingIds::cancel($a->id));
    expect(cbrLast($this)['text'])->toBe('Esa cita ya estaba cancelada.');
});

it('el agente ve en qué quedó el pago de las citas canceladas hace poco, ya escrito y sin poder tocarlas', function () {
    expect(cbrTool($this, 'my_appointments')[0])->not->toHaveKey('cancelled');
    crtCancelled($this, 'paid', ['refunded_amount' => '60000']);
    cbrAppointment($this, $this->hours, '2027-01-09 10:00', ['status' => 'cancelled']); // no la había pagado
    [$out] = cbrTool($this, 'my_appointments');
    expect($out['appointments'])->toBe([])
        ->and($out['cancelled'])->toBe([['service' => 'Soporte por horas', 'when' => 'viernes 8 de enero a las 10:00 am', 'refund' => 'Te devolvimos $60.000 de $80.000.']])
        ->and($out['cancelled_note'])->toContain('tal cual');
    // De la que el equipo canceló con una parte por devolver, también cuánto de cuánto.
    ($this->in)(fn () => Appointment::query()->where('payment_status', 'paid')->update(['payment_status' => 'refund_due', 'refunded_amount' => null, 'refund_agreed' => '60000']));
    expect(cbrTool($this, 'my_appointments')[0]['cancelled'][0]['refund'])->toBe('Te devolvemos $60.000 de $80.000; el equipo te confirma cuando salga.');
    // Pasados dos meses ya no.
    $this->travel(61)->days();
    expect(cbrTool($this, 'my_appointments')[0])->not->toHaveKey('cancelled');
});

it('en el chat de la web no dice qué pasó con el pago de otra persona, solo lo que se reservó ahí mismo', function () {
    $account = ($this->in)(fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'web', 'provider' => 'web', 'display_name' => 'Web', 'status' => 'active',
        'external_id' => $this->site->publicId()]));
    $chat = cbrChat($this, $account);
    $a = crtCancelled($this, 'paid', ['refunded_amount' => '60000']);
    expect(cbrTool($this, 'my_appointments', chat: $chat)[0])->not->toHaveKey('cancelled');
    $link = ($this->in)(fn () => PaymentLink::query()->create(['workspace_id' => $this->ws->id, 'payment_account_id' => $this->money->id, 'provider' => 'mercadopago', 'contact_id' => $this->contact->id,
        'conversation_id' => $chat->id, 'kind' => 'payment', 'concept' => 'Soporte por horas', 'amount' => '80000', 'paid_amount' => '20000', 'refunded_amount' => '60000', 'currency' => 'COP',
        'url' => 'https://mpago.test/abc', 'status' => 'paid', 'created_via' => 'booking']));
    ($this->in)(fn () => $a->forceFill(['payment_link_id' => $link->id])->save());
    expect(cbrTool($this, 'my_appointments', chat: $chat)[0]['cancelled'][0]['refund'])->toBe('Te devolvimos $60.000 de $80.000.');
});

it('de punta a punta: responde cuánto le devolvieron; una cifra que no está en los hechos no sale', function () {
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    crtCancelled($this, 'paid', ['refunded_amount' => '60000']);
    $say = function (string $text): AgentTurn {
        $inbound = ($this->in)(fn () => Message::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel_account_id' => $this->chat->channel_account_id, 'channel' => 'whatsapp',
            'provider' => 'meta_cloud', 'provider_message_id' => 'wamid.'.Str::random(8), 'direction' => 'in', 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'received',
            'payload' => ['type' => 'text', 'text' => $text], 'conversation_id' => $this->chat->id]));
        ($this->in)(fn () => app(ConversationAgent::class)->onInbound($this->chat->fresh(), $inbound));

        return ($this->in)(fn () => AgentTurn::query()->where('inbound_message_id', $inbound->id)->firstOrFail());
    };
    FakeAiGateway::install()->callTool('my_appointments', [])->reply('De esa cita te devolvimos $60.000 de los $80.000 que pagaste.');
    expect($say('¿Cuánto me devolvieron de la cita que cancelé?')->status)->toBe('replied')->and(cbrLast($this)['text'])->toContain('$60.000 de los $80.000');
    FakeAiGateway::install()->callTool('my_appointments', [])->reply('Te devolvimos $70.000.')->reply('Te devolvimos $70.000.')->reply('Te devolvimos $70.000.');
    expect($say('¿Cuánto me devolvieron entonces?')->status)->not->toBe('replied');
});
