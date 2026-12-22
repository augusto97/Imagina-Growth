<?php

use App\Domain\Bookings\Chat\ChatBookingIds;
use App\Domain\Bookings\Contracts\BookingChatMessages;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingAvailability;
use App\Domain\Bookings\Models\BookingHold;
use App\Domain\Bookings\Support\ManageToken;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Payments\Models\PaymentAccount;
use App\Domain\Payments\Models\PaymentLink;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

require_once __DIR__.'/BookingFixtures.php';

/*
 * Los mensajes de una hora apartada en el chat (0.79.0, docs/diseno/acciones-chat-citas-pago.md §5.1): textos fijos con los
 * datos reales, solo con la ventana de 24 horas abierta y sin repetirse. Con el despachador real y la Cloud API simulada.
 */
uses(MessagingFixtures::class);

beforeEach(function () {
    $this->setUpMessaging();
    // Lunes 4 de enero de 2027, 10:15 a. m. en Bogotá.
    $this->travelTo(CarbonImmutable::parse('2027-01-04 10:15:00', 'America/Bogota'));
    $this->connectedSite($this->ws);
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->graph = [];
    Http::fake(['graph.test/*' => function (HttpRequest $request) {
        $this->graph[] = json_decode($request->body(), true);

        return Http::response(['messages' => [['id' => 'wamid.OUT'.Str::random(8)]]]);
    }]);
    $this->service = bookingService($this->ws, ['name' => 'Soporte por horas', 'slug' => 'soporte-por-horas', 'location' => 'online', 'payment_mode' => 'before']);
    bookingHours($this->ws, start: '09:00', end: '17:00');
    $this->chat = ($this->in)(fn () => Conversation::query()->create(['workspace_id' => $this->ws->id, 'channel_account_id' => $this->wa->id, 'contact_id' => $this->contact->id,
        'status' => 'open', 'ai_mode' => 'auto', 'last_message_at' => now(), 'last_inbound_at' => now(), 'window_expires_at' => now()->addDay()]));
    $this->hold = bookingHold($this->ws, $this->contact, $this->service, ['conversation_id' => $this->chat->id, 'starts_at' => CarbonImmutable::parse('2027-01-07 15:00', 'America/Bogota')->utc(), 'channel' => 'agent']);
    $this->link = hcmLink($this);
    $this->messages = app(BookingChatMessages::class);
    $this->say = fn (string $what, ...$args) => ($this->in)(fn () => $this->messages->{$what}($this->ws, $this->hold->refresh(), ...$args));
});

function hcmLink($test): PaymentLink
{
    return bookingIn($test->ws, function () use ($test) {
        $account = PaymentAccount::query()->create(['workspace_id' => $test->ws->id, 'provider' => 'mercadopago', 'mode' => 'production', 'currency' => 'COP',
            'country' => 'CO', 'is_default' => true, 'status' => 'active', 'config' => ['access_token' => 'token-de-prueba']]);

        return PaymentLink::query()->create(['workspace_id' => $test->ws->id, 'payment_account_id' => $account->id, 'provider' => 'mercadopago', 'contact_id' => $test->contact->id,
            'conversation_id' => $test->chat->id, 'kind' => 'payment', 'concept' => 'Soporte por horas', 'amount' => '80000', 'currency' => 'COP', 'url' => 'https://mpago.test/abc',
            'status' => 'pending', 'created_via' => 'booking', 'booking_id' => $test->hold->id]);
    });
}

/** La cita que deja un apartado pagado: el mismo ID y el mismo token. */
function hcmAppointment($test, array $attrs = []): Appointment
{
    return bookingIn($test->ws, function () use ($test, $attrs) {
        $a = new Appointment($attrs + ['workspace_id' => $test->ws->id, 'contact_id' => $test->contact->id, 'service_id' => $test->service->id, 'starts_at' => $test->hold->starts_at,
            'ends_at' => $test->hold->ends_at, 'status' => 'booked', 'manage_token' => $test->hold->manage_token, 'channel' => 'agent']);
        $a->forceFill(['id' => $test->hold->id])->save();

        return $a;
    });
}

function hcmLast($test): string
{
    $out = end($test->graph) ?: [];

    return (string) ($out['text']['body'] ?? $out['interactive']['body']['text'] ?? '');
}

it('«Aparté tu hora» lleva el servicio, la hora, el valor, hasta cuándo pagar y el enlace; repetir la llamada no lo repite', function () {
    expect(($this->say)('held', $this->link))->toBeTrue();
    $text = ($this->in)(fn () => Message::query()->where('direction', 'out')->sole());
    expect(hcmLast($this))->toStartWith('Aparté tu hora: Soporte por horas, el jueves 7 de enero a las 3:00 pm. Para confirmarla, paga $80.000 aquí antes de las 10:45 am: https://')
        ->toEndWith('Cuando entre el pago te confirmo por aquí.')
        ->and($text->kind->value)->toBe('service')->and($text->conversation_id)->toBe($this->chat->id)
        ->and(($this->in)(fn () => ConversationEvent::query()->where('conversation_id', $this->chat->id)->where('kind', 'message')->pluck('actor')->all()))->toBe(['ai']);

    // El segundo toque seguido no repite nada; si lo reenvían más tarde, sí sale.
    expect(($this->say)('held', $this->link))->toBeTrue()->and($this->graph)->toHaveCount(1);
    $this->travel(5)->minutes();
    expect(($this->say)('held', $this->link))->toBeTrue()->and($this->graph)->toHaveCount(2);
});

it('si cambió la hora del mismo apartado, dice que el enlace es el mismo, también al volver a la primera', function () {
    ($this->say)('held', $this->link);
    foreach (['2027-01-08 09:00' => 'viernes 8 de enero a las 9:00 am', '2027-01-07 15:00' => 'jueves 7 de enero a las 3:00 pm'] as $at => $when) {
        ($this->in)(fn () => $this->hold->forceFill(['starts_at' => CarbonImmutable::parse($at, 'America/Bogota')->utc()])->save());
        expect(($this->say)('held', $this->link))->toBeTrue()
            ->and(hcmLast($this))->toContain('Listo, cambié tu hora al '.$when.'. El enlace de pago es el mismo');
    }
    expect($this->graph)->toHaveCount(3);
});

it('si el plazo termina otro día, lo dice', function () {
    ($this->in)(fn () => $this->hold->forceFill(['pay_until' => CarbonImmutable::parse('2027-01-05 13:05', 'America/Bogota')->utc()])->save());
    ($this->say)('held', $this->link);
    expect(hcmLast($this))->toContain('paga $80.000 aquí antes del martes 5 de enero a las 1:05 pm: ');
});

it('recuerda, extiende y vence: cada uno sale una sola vez y no le quita el turno a quien espera respuesta', function () {
    $waiting = now()->subMinutes(3)->startOfSecond();
    ($this->in)(fn () => $this->chat->forceFill(['ai_mode' => 'off', 'ai_hold' => 'handoff', 'awaiting_since' => $waiting])->save());
    $this->travel(20)->minutes();

    expect(($this->say)('reminder', $this->link))->toBeTrue()
        ->and(hcmLast($this))->toStartWith('Tu hora del jueves 7 de enero a las 3:00 pm se libera en 10 minutos. Si todavía la quieres, paga aquí: https://');
    ($this->in)(fn () => $this->hold->forceFill(['pay_until' => now()->addMinutes(40)])->save());
    expect(($this->say)('extended'))->toBeTrue()->and(hcmLast($this))->toBe('Tu pago está en proceso. Te guardo la hora hasta las 11:15 am.');
    expect(($this->say)('expired'))->toBeTrue();
    $out = end($this->graph);
    expect($out['interactive']['body']['text'])->toBe('No alcanzó a entrar el pago y liberamos tu hora del jueves 7 de enero a las 3:00 pm. Si todavía la quieres, toca «Ver horarios».')
        ->and($out['interactive']['action']['buttons'])->toBe([['type' => 'reply', 'reply' => ['id' => ChatBookingIds::service($this->service->id), 'title' => 'Ver horarios']]]);

    foreach (['reminder' => [$this->link], 'extended' => [], 'expired' => []] as $what => $args) {
        expect(($this->say)($what, ...$args))->toBeTrue();
    }
    expect($this->graph)->toHaveCount(3)
        ->and(($this->in)(fn () => $this->chat->fresh()->awaiting_since->getTimestamp()))->toBe($waiting->getTimestamp());
});

it('al pagar, un solo mensaje con el pago, la cita y el enlace para entrar', function () {
    $appointment = hcmAppointment($this, ['meeting_url' => 'https://meet.google.com/abc-defg-hij', 'meeting_provider' => 'google_meet']);
    expect(($this->say)('confirmed', $appointment))->toBeTrue()
        ->and(hcmLast($this))->toStartWith('¡Recibimos tu pago de $80.000! Tu cita quedó confirmada: Soporte por horas, el jueves 7 de enero a las 3:00 pm (en línea por Google Meet). Entra por aquí: ')
        ->and(($this->in)(fn () => Message::query()->where('direction', 'out')->sole()->payload['text']))->toContain('Si necesitas cambiarla o cancelarla');
    ($this->say)('confirmed', $appointment);
    expect($this->graph)->toHaveCount(1);
});

it('si pagó y su hora se ocupó, ofrece otras que usan ese pago; al elegir no se le repite que pagó', function () {
    ($this->in)(fn () => $this->hold->forceFill(['status' => 'unplaced'])->save());
    expect(($this->say)('unplaced'))->toBeTrue();
    $out = end($this->graph);
    $rows = collect($out['interactive']['action']['sections'])->flatMap(fn ($s) => $s['rows'])->values();
    expect($out['interactive']['body']['text'])->toBe('¡Recibimos tu pago de $80.000! Tu hora del jueves 7 de enero a las 3:00 pm se ocupó mientras llegaba. No tienes que pagar otra vez: elige otra aquí.')
        ->and($rows)->toHaveCount(10)
        ->and($rows->slice(0, 9)->every(fn ($r) => str_starts_with($r['id'], 'bk1:u:'.$this->hold->id.':') && str_contains($r['description'], 'ya está pagada')))->toBeTrue()
        ->and($rows[9]['title'])->toBe('Ver otros días')->and($rows[9]['id'])->toStartWith('bk1:m:'.$this->service->id.':');

    expect(($this->say)('confirmed', hcmAppointment($this)))->toBeTrue()->and(hcmLast($this))->toStartWith('¡Listo! Tu cita quedó confirmada: Soporte por horas');
});

it('sin horarios libres, el pago sin hora lleva el enlace para elegirla', function () {
    ($this->in)(fn () => BookingAvailability::query()->delete());
    ($this->in)(fn () => $this->hold->forceFill(['status' => 'unplaced'])->save());
    expect(($this->say)('unplaced'))->toBeTrue()->and(hcmLast($this))->toContain('No tienes que pagar otra vez: elige otra aquí. https://');
});

it('no escribe si se cerró la ventana de 24 horas, si no nació en un chat o si el chat ya es de otra persona: va el correo', function (string $case) {
    ($this->in)(fn () => match ($case) {
        'ventana' => $this->chat->forceFill(['window_expires_at' => now()->subMinute(), 'last_inbound_at' => now()->subDays(2)])->save(),
        'sin chat' => $this->hold->forceFill(['conversation_id' => null])->save(),
        'otra persona' => $this->chat->forceFill(['contact_id' => bookingContact($this->ws, ['email' => 'otra@example.com', 'phone' => '+573009998877'])->id])->save(),
        'número caído' => $this->wa->forceFill(['status' => 'disconnected'])->save(),
    });
    $appointment = hcmAppointment($this);
    foreach (['held' => [$this->link], 'reminder' => [$this->link], 'extended' => [], 'confirmed' => [$appointment], 'expired' => [], 'unplaced' => []] as $what => $args) {
        expect(($this->say)($what, ...$args))->toBeFalse($what);
    }
    expect($this->graph)->toBe([]);
})->with(['ventana', 'sin chat', 'otra persona', 'número caído']);

it('un fallo no rompe a quien cobra: responde false', function () {
    $broken = new BookingHold(['workspace_id' => $this->ws->id, 'conversation_id' => $this->chat->id, 'contact_id' => $this->contact->id, 'service_id' => $this->service->id,
        'price' => '80000', 'currency' => 'COP', 'manage_token' => ManageToken::generate()]);
    expect(($this->in)(fn () => $this->messages->held($this->ws, $broken, $this->link)))->toBeFalse()->and($this->graph)->toBe([]);
});
