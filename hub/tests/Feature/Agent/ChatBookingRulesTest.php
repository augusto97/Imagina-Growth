<?php

use App\Domain\Bookings\Chat\ChatBookingIds;
use App\Domain\Bookings\Chat\ChatSlots;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingHold;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Rules\BookingDecision;
use App\Domain\Inbox\Models\ChatTask;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Support\PromptBuilder;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Services\Leads\Models\Lead;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Messaging\Support\MessagingFixtures;

require_once __DIR__.'/ChatBookingFixtures.php';

/*
 * La agenda del chat con las reglas de cada servicio (0.79.0, docs/diseno/acciones-chat-citas-pago.md §5.1, §8.6 y §8.8): el
 * agente ofrece a cada persona solo lo suyo, un botón viejo no se salta una regla y a quien no puede no se le dice por qué.
 */
uses(MessagingFixtures::class);

beforeEach(function () {
    $this->setUpMessaging();
    cbrSetUp($this);
});

it('cada persona ve solo lo que puede agendar, con lo que paga y cuándo ofrecerlo', function () {
    [$out] = cbrTool($this, 'list_booking_services');
    $byName = collect($out['services'])->keyBy('name');
    expect($byName->keys()->all())->toBe(['Asesoría para tu página web', 'Soporte por horas'])
        ->and($byName['Soporte por horas'])->toMatchArray(['payment' => 'before', 'price' => '80000.00', 'currency' => 'COP', 'pay_within_min' => 30])
        ->and($byName['Asesoría para tu página web'])->toMatchArray(['payment' => 'none', 'offer_when' => 'Quiere una página web nueva.'])
        ->and(json_encode($out, JSON_UNESCAPED_UNICODE))->not->toContain('Soporte de tu plan')->not->toContain('Plan de soporte');

    cbrTag($this, ['plan de soporte', 'cortesía']);
    cbrAppointment($this, $this->web, '2026-12-14 10:00', ['status' => 'completed']);
    [$out] = cbrTool($this, 'list_booking_services');
    $byName = collect($out['services'])->keyBy('name');
    // Con el plan sale el suyo; la asesoría ya la usó; y lo que no paga va sin precio.
    expect($byName->keys()->all())->toBe(['Soporte de tu plan', 'Soporte por horas'])
        ->and($byName['Soporte por horas']['payment'])->toBe('free')->and($byName['Soporte por horas'])->not->toHaveKey('price');
});

it('sin nada para esa persona, el agente recibe la instrucción de no mencionar otros servicios', function () {
    ($this->in)(fn () => collect([$this->web, $this->hours])->each->update(['on_chat' => false]));
    [$out] = cbrTool($this, 'list_booking_services');
    expect($out['services'])->toBe([])->and($out['note'])->toContain('No menciones otros ni digas por qué');
});

it('al ofrecer horarios vuelve a revisar la regla y no dice cuál es', function () {
    [$out, $run] = cbrTool($this, 'offer_appointment_slots', ['service_id' => $this->plan->publicId()]);
    expect($out)->toMatchArray(['available' => false, 'reason' => 'not_available'])->and($run->interactive)->toBeNull()
        ->and(json_encode($out, JSON_UNESCAPED_UNICODE))->not->toContain('etiqueta')->not->toContain('Plan de soporte')->not->toContain('booking_url');

    cbrAppointment($this, $this->web, '2027-01-05 10:00');
    [$out] = cbrTool($this, 'offer_appointment_slots', ['service_id' => $this->web->publicId()]);
    expect($out)->toMatchArray(['available' => false, 'reason' => 'max_reached']);

    // Sin cuenta de cobros, uno que se paga no queda gratis: no se puede.
    ($this->in)(fn () => $this->money->forceFill(['status' => 'disconnected'])->save());
    [$out] = cbrTool($this, 'offer_appointment_slots', ['service_id' => $this->hours->publicId()]);
    expect($out)->toMatchArray(['available' => false, 'reason' => 'not_available']);
});

it('en uno que se paga antes, las opciones dicen el valor y ninguna empieza antes de que se acabe el tiempo para pagar', function () {
    ($this->in)(fn () => $this->hours->forceFill(['min_notice_hours' => 0, 'hold_minutes' => 120])->save());
    [$out, $run] = cbrTool($this, 'offer_appointment_slots', ['service_id' => $this->hours->publicId()]);
    expect($out)->toMatchArray(['available' => true, 'payment' => 'before', 'price' => '80000.00', 'pay_within_min' => 120, 'delivery' => 'list'])
        ->and($out['note'])->toContain('Se paga antes')->and($out['options'])->toHaveCount(9)
        // 8:00 más dos horas: la de las 10:00 empieza justo cuando se acaba el plazo.
        ->and($out['options'][0]['time'])->toBe('10:15 am');
    $rows = collect($run->interactive['action']['sections'])->flatMap(fn ($s) => $s['rows'])->values();
    expect($rows)->toHaveCount(10)->and($rows[0]['description'])->toBe('Soporte por horas · 60 min · $80.000, se paga antes')
        ->and($rows[9])->toMatchArray(['title' => 'Ver otros días']);
});

it('la prueba del panel no aparta nada ni crea enlaces: dice qué pasaría', function () {
    [$out, $run] = cbrTool($this, 'offer_appointment_slots', ['service_id' => $this->hours->publicId()], isTest: true);
    expect($out)->toMatchArray(['available' => true, 'delivery' => 'link', 'payment' => 'before'])->and($out['booking_url'])->toContain('/reservar/soporte-por-horas')
        ->and($out['note'])->toContain('Es una prueba: no se aparta nada')->and($run->interactive)->toBeNull()
        ->and(($this->in)(fn () => BookingHold::query()->count() + PaymentLink::query()->count()))->toBe(0);
});

it('el enlace de la página no se comparte si ahí le cobrarían o no lo vería', function () {
    cbrTag($this, ['Cortesía']);
    // Un número que no muestra opciones no existe hoy: el enlace va en «no hay horarios».
    ($this->in)(fn () => DB::table('booking_availability')->delete());
    [$out] = cbrTool($this, 'offer_appointment_slots', ['service_id' => $this->hours->publicId()]);
    expect($out)->toMatchArray(['available' => false, 'payment' => 'free'])->not->toHaveKey('booking_url')->and($out['message'])->toBe('No hay horarios libres con eso. Ofrece otro día.');
    [$out] = cbrTool($this, 'offer_appointment_slots', ['service_id' => $this->web->publicId()]);
    expect($out['booking_url'])->toContain('/reservar/asesoria-web');
});

it('sus horas apartadas se responden con hechos: falta el pago, está en proceso o ya pagó y elige hora', function () {
    $hold = cbrHold($this);
    $link = ($this->in)(fn () => PaymentLink::query()->create(['workspace_id' => $this->ws->id, 'payment_account_id' => $this->money->id, 'provider' => 'mercadopago',
        'contact_id' => $this->contact->id, 'conversation_id' => $this->chat->id, 'kind' => 'payment', 'concept' => 'Soporte por horas', 'amount' => '80000', 'currency' => 'COP',
        'url' => 'https://mpago.test/abc', 'status' => 'pending', 'created_via' => 'booking', 'booking_id' => $hold->id]));
    ($this->in)(fn () => $hold->forceFill(['payment_link_id' => $link->id])->save());
    cbrAppointment($this, $this->hours, '2027-01-08 10:00', ['payment_status' => 'paid']);

    [$out] = cbrTool($this, 'my_appointments');
    expect($out['appointments'][0])->toMatchArray(['service' => 'Soporte por horas', 'paid' => true])
        ->and($out['held'])->toBe([['service' => 'Soporte por horas', 'service_id' => $this->hours->publicId(), 'status' => 'waiting', 'when' => 'jueves 7 de enero a las 3:00 pm',
            'price' => '80000.00', 'currency' => 'COP', 'pay_before' => 'lunes 4 de enero a las 8:30 am', 'payment_link' => 'https://mpago.test/abc']]);

    ($this->in)(fn () => $link->forceFill(['processing_at' => now()])->save());
    expect(cbrTool($this, 'my_appointments')[0]['held'][0])->toMatchArray(['status' => 'processing'])->not->toHaveKey('payment_link');

    ($this->in)(fn () => $hold->forceFill(['status' => 'unplaced'])->save());
    expect(cbrTool($this, 'my_appointments')[0]['held'][0])->toMatchArray(['status' => 'paid_choose_time'])->not->toHaveKey('when')->not->toHaveKey('payment_link');
    // Y los horarios que ofrece usan ese pago, sin volver a cobrar.
    [$out, $run] = cbrTool($this, 'offer_appointment_slots', ['service_id' => $this->hours->publicId()]);
    expect($out['payment'])->toBe('already_paid')->and($out)->not->toHaveKey('price')
        ->and($run->interactive['action']['sections'][0]['rows'][0]['id'])->toStartWith('bk1:u:'.$hold->id.':');

    ($this->in)(fn () => $hold->forceFill(['status' => 'expired'])->save());
    expect(cbrTool($this, 'my_appointments')[0])->not->toHaveKey('held');
});

it('antes de cancelar una cita pagada, dice si se devuelve', function (string $at, ?int $hours, string $refund) {
    ($this->in)(fn () => $this->hours->forceFill(['refund_hours' => $hours])->save());
    $appointment = cbrAppointment($this, $this->hours, $at, ['payment_status' => 'paid', 'price' => '80000', 'currency' => 'COP']);
    [$out, $run] = cbrTool($this, 'cancel_appointment', ['appointment_id' => $appointment->publicId()]);
    expect($out['refund'])->toBe($refund)->and($out['note'])->toStartWith('Dile lo de refund antes')
        ->and($run->interactive['footer']['text'])->toBe($refund);
})->with([
    'con tiempo' => ['2027-01-07 15:00', 24, 'Te devolvemos $80.000.'],
    'sin tiempo' => ['2027-01-04 15:00', 24, 'Faltan menos de 24 horas: el pago no se devuelve.'],
    'nunca' => ['2027-01-07 15:00', null, 'El pago no se devuelve.'],
]);

it('en el chat de la web no se sabe quién es: no ve lo del plan, paga lo que se cobra y solo ve lo apartado ahí mismo', function () {
    cbrTag($this, ['Plan de soporte', 'Cortesía']);
    $account = ($this->in)(fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'web', 'provider' => 'web', 'display_name' => 'Web', 'status' => 'active',
        'external_id' => $this->site->publicId()]));
    $chat = cbrChat($this, $account);
    cbrHold($this, ['status' => 'unplaced']);

    [$out] = cbrTool($this, 'list_booking_services', chat: $chat);
    $byName = collect($out['services'])->keyBy('name');
    expect($byName->keys()->all())->toBe(['Asesoría para tu página web', 'Soporte por horas'])->and($byName['Soporte por horas']['payment'])->toBe('before')
        ->and($out['personal_link_url'])->toEndWith('/reservar/mi-enlace')->and($out['personal_link_note'])->toContain('no se lo confirmes');
    expect(cbrTool($this, 'my_appointments', chat: $chat)[0])->not->toHaveKey('held')
        ->and(cbrTool($this, 'offer_appointment_slots', ['service_id' => $this->hours->publicId()], $chat)[0]['payment'])->toBe('before');

    cbrTap($this, ChatBookingIds::book($this->plan->id, cbrAt('2027-01-05 09:00')), $chat);
    expect(($this->in)(fn () => Appointment::query()->count()))->toBe(0)
        ->and(cbrLast($this, $chat)['text'])->toStartWith('Ese servicio ya no se puede agendar por aquí.');
});

it('al elegir un servicio salen sus horarios, y «Ver otros días» muestra los que siguen hasta volver a empezar', function () {
    cbrTap($this, ChatBookingIds::service($this->web->id));
    $first = cbrOptions($this);
    expect(cbrLast($this)['text'])->toStartWith('Estos son los horarios libres para Asesoría para tu página web (30 min). Elige el que te sirva:')
        ->and($first)->toHaveCount(10)->and($first[9]['id'])->toStartWith('bk1:m:'.$this->web->id.':');
    $last = ChatBookingIds::parse($first[8]['id'])['start'];

    cbrTap($this, $first[9]['id']);
    $next = cbrOptions($this);
    expect(ChatBookingIds::parse($next[0]['id'])['start']->greaterThan($last))->toBeTrue()
        ->and(array_intersect(array_column($first, 'id'), array_column($next, 'id')))->toBe([]);

    // Después del último día que se puede agendar, vuelve a los primeros y lo dice.
    cbrTap($this, ChatBookingIds::more($this->web->id, now()->addDays(61)->toImmutable()));
    expect(cbrLast($this)['text'])->toStartWith('No hay más horarios después de esos.')->and(cbrOptions($this)[0]['id'])->toBe($first[0]['id']);

    // La IA sigue en el chat: nadie tuvo que entrar.
    expect(($this->in)(fn () => $this->chat->fresh()->ai_mode))->toBe('auto');
});

it('con pocos horarios van en botones, con «Ver otros días» de último', function () {
    ($this->in)(fn () => DB::table('booking_availability')->delete());
    bookingHours($this->ws, weekdays: [2], start: '09:00', end: '10:00');
    ($this->in)(fn () => $this->web->forceFill(['max_days_ahead' => 14])->save());
    cbrTap($this, ChatBookingIds::service($this->web->id));
    expect(array_column(cbrOptions($this), 'title'))->toBe(['mar 5 · 9:00 am', 'mar 12 · 9:00 am', 'Ver otros días']);
});

it('para elegir servicio: botones si caben y nada se paga; si algo se paga, la lista con su valor', function () {
    $offer = fn (BookingService $service, string $payment = 'none') => ['service' => $service, 'decision' => new BookingDecision(allowed: true, payment: $payment, amount: $payment === 'before' ? '80000.00' : null, currency: $payment === 'before' ? 'COP' : null, holdMinutes: 30)];
    ($this->in)(function () use ($offer): void {
        $short = $offer($this->plan->forceFill(['name' => 'Soporte del plan']));
        expect(ChatSlots::services([$short])['interactive']['type'])->toBe('button')
            ->and(ChatSlots::services([$offer($this->web)])['interactive']['type'])->toBe('list'); // el nombre no cabe en un botón
        $list = ChatSlots::services([$short, $offer($this->hours, 'before')], 'No te entendí bien.');
        expect($list['interactive']['type'])->toBe('list')->and($list['text'])->toStartWith('No te entendí bien. ')->toContain('Soporte por horas')
            ->and($list['interactive']['action']['sections'][0]['rows'][1]['description'])->toContain('$80.000')
            ->and(array_column($list['interactive']['action']['sections'][0]['rows'], 'id'))->toBe([ChatBookingIds::service($this->plan->id), ChatBookingIds::service($this->hours->id)])
            ->and(ChatSlots::services([['service' => $this->web, 'decision' => new BookingDecision(allowed: false, reason: 'restricted')]]))->toBeNull();
    });
});

it('las reglas del agente: solo lo que ve esa persona, el pago antes, sin regalar ni confirmar pagos', function () {
    $prompt = fn (array $tools) => ($this->in)(fn () => app(PromptBuilder::class)->system($this->ws, AgentSettings::current($this->ws->id), Channel::WhatsApp, $tools));
    expect($prompt(['list_booking_services', 'offer_appointment_slots', 'my_appointments']))
        ->toContain('Ofrece solo los servicios de list_booking_services')->toContain('Si payment es before, dilo antes de mostrar horarios')
        ->toContain('ni ofrezcas descuentos, ni digas que un pago entró')->toContain('Si dice que tiene un plan y no ves un servicio sin costo, no prometas nada')
        ->and($prompt(['search_products']))->not->toContain('list_booking_services');
});

it('uno que se paga dice cuánto y cuándo antes de elegir la hora', function () {
    cbrTap($this, ChatBookingIds::service($this->hours->id));
    expect(cbrLast($this)['text'])->toStartWith('Estos son los horarios libres para Soporte por horas (60 min, $80.000). Se paga antes: al elegir te mando el enlace.');
});

it('sin horarios no queda en silencio: sigue una persona', function () {
    ($this->in)(fn () => DB::table('booking_availability')->delete());
    cbrTap($this, ChatBookingIds::service($this->web->id));
    $chat = ($this->in)(fn () => $this->chat->fresh());
    expect(cbrLast($this)['text'])->toBe('Por ahora no hay más horarios libres para Asesoría para tu página web. Una persona del equipo te ayuda en breve.')
        ->and($chat->ai_hold)->toBe('handoff')->and($chat->awaiting_since)->not->toBeNull();
});

it('un botón viejo no se salta la regla: no agenda, no dice por qué y sigue una persona', function () {
    cbrTap($this, ChatBookingIds::book($this->plan->id, cbrAt('2027-01-05 09:00')));
    $text = cbrLast($this)['text'];
    $chat = ($this->in)(fn () => $this->chat->fresh());
    expect(($this->in)(fn () => Appointment::query()->count()))->toBe(0)
        ->and($text)->toBe('Ese servicio ya no se puede agendar por aquí. Una persona del equipo te ayuda en breve.')
        ->and($chat->ai_mode)->toBe('off')->and($chat->ai_hold)->toBe('handoff')->and($chat->handoff_reason)->toBe('needs_person')->and($chat->awaiting_since)->not->toBeNull();

    // Con la etiqueta, el mismo botón sí agenda.
    cbrTag($this, ['PLAN DE SOPORTE']);
    cbrTap($this, ChatBookingIds::book($this->plan->id, cbrAt('2027-01-05 09:00')));
    expect(($this->in)(fn () => Appointment::query()->sole()->service_id))->toBe($this->plan->id);
});

it('si ya usó su máximo y tiene la cita, se la recuerda en vez de agendar otra', function () {
    cbrTap($this, ChatBookingIds::book($this->web->id, cbrAt('2027-01-05 09:00')));
    cbrTap($this, ChatBookingIds::book($this->web->id, cbrAt('2027-01-05 11:00')));
    expect(($this->in)(fn () => Appointment::query()->count()))->toBe(1)
        ->and(cbrLast($this)['text'])->toStartWith('Ya tienes tu cita. Asesoría para tu página web, el martes 5 de enero a las 9:00 am')
        ->and(($this->in)(fn () => $this->chat->fresh()->ai_mode))->toBe('auto');
});

it('la confirmación lleva el enlace para entrar a la videollamada', function () {
    ($this->in)(fn () => $this->web->forceFill(['location' => 'online', 'location_detail' => 'https://meet.example.com/sala'])->save());
    cbrTap($this, ChatBookingIds::book($this->web->id, cbrAt('2027-01-05 09:00')));
    expect(cbrLast($this)['text'])->toMatch('#^¡Listo! Tu cita quedó agendada\. .+ \(.*en línea.*\)\. Entra por aquí: https://\S+ Si necesitas cambiarla#iu');
});

it('el lead guarda el canal por donde escribió', function (string $channel, string $provider, string $expected) {
    $account = ($this->in)(fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => $channel, 'provider' => $provider, 'display_name' => $channel,
        'status' => 'active', 'external_id' => $channel === 'web' ? $this->site->publicId() : '9001', 'config' => ['page_id' => '9001', 'ig_id' => '9001', 'page_token' => 'x', 'access_token' => 'x']]));
    cbrTap($this, ChatBookingIds::book($this->web->id, cbrAt('2027-01-05 09:00')), cbrChat($this, $account));
    expect(($this->in)(fn () => Lead::query()->sole()->source['channel']))->toBe($expected);
})->with([['instagram', 'meta_instagram', 'instagram'], ['messenger', 'meta_messenger', 'messenger'], ['web', 'web', 'web_chat']]);

it('en una acción que inició un asesor, la cita es del equipo y la acción termina una sola vez', function () {
    $task = chatTaskRunning($this->ws, $this->chat, ['started_by' => $this->owner->id]);
    ($this->in)(fn () => $this->chat->forceFill(['ai_mode' => 'off', 'ai_hold' => 'task'])->save());
    cbrTap($this, ChatBookingIds::service($this->web->id));
    expect(($this->in)(fn () => $task->fresh()->status))->toBe('running');
    cbrTap($this, cbrOptions($this)[0]['id']);

    $appointment = ($this->in)(fn () => Appointment::query()->sole());
    $task = ($this->in)(fn () => ChatTask::query()->findOrFail($task->id));
    expect($appointment->channel)->toBe('inbox')->and([$task->status, $task->end_reason, $task->booking_id])->toBe(['done', 'booked', $appointment->id])
        ->and(cbrLast($this)['text'])->toStartWith('¡Listo! Tu cita quedó agendada.');

    // Un botón de antes, con la acción terminada, sigue agendando: ahora como el agente.
    cbrAppointment($this, $this->plan, '2027-01-20 09:00');
    cbrTag($this, ['Plan de soporte']);
    cbrTap($this, ChatBookingIds::book($this->plan->id, cbrAt('2027-01-06 09:00')));
    expect(($this->in)(fn () => Appointment::query()->where('starts_at', cbrAt('2027-01-06 09:00'))->sole()->channel))->toBe('agent');
});

it('una acción de preguntas no cambia los botones de la agenda', function () {
    $task = chatTaskRunning($this->ws, $this->chat, ['kind' => 'questions', 'step' => 'q1']);
    cbrTap($this, ChatBookingIds::book($this->web->id, cbrAt('2027-01-05 09:00')));
    expect(($this->in)(fn () => Appointment::query()->sole()->channel))->toBe('agent')->and(($this->in)(fn () => $task->fresh()->status))->toBe('running');
});

it('los IDs de otra persona o de otro negocio no sirven', function () {
    $other = bookingContact($this->ws, ['email' => 'luis@example.com', 'phone' => '+573009998877']);
    $hold = bookingHold($this->ws, $other, $this->hours, ['status' => 'unplaced']);
    $foreign = $this->workspaceFor($this->userWith2fa(), 'Otra clínica');
    $foreignService = bookingService($foreign);
    foreach ([ChatBookingIds::usePayment($hold->id, cbrAt('2027-01-05 09:00')), ChatBookingIds::service($foreignService->id), ChatBookingIds::more($foreignService->id, now()->toImmutable())] as $id) {
        cbrTap($this, $id);
        expect(cbrLast($this)['text'])->toStartWith('Ese servicio ya no se puede agendar por aquí.');
    }
    expect(Appointment::withoutWorkspaceScope()->count())->toBe(0)->and(($this->in)(fn () => $hold->fresh()->status))->toBe('unplaced');
});
