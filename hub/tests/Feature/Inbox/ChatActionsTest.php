<?php

use App\Domain\Bookings\Chat\ChatBookingIds;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingHold;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Contacts\Models\ContactField;
use App\Domain\Inbox\Actions\SendInboxMessage;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Models\ChatTask;
use App\Domain\Inbox\Realtime\ChatPulse;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Inbox\Tasks\AdvanceChatTask;
use App\Domain\Inbox\Tasks\ChatTaskBlocked;
use App\Domain\Inbox\Tasks\EndChatTask;
use App\Domain\Inbox\Tasks\StartChatTask;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Message;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Messaging\Support\MessagingFixtures;

require_once __DIR__.'/ChatActionsFixtures.php';

/*
 * Las acciones del chat de punta a punta (0.79.0, docs/diseno/acciones-chat-citas-pago.md §16 «Acciones»): el asesor las
 * inicia, la persona responde por su canal y la acción pregunta, agenda, guarda y termina. Es lunes 4 de enero de 2027,
 * 8:00 a. m. en Bogotá; se atiende de lunes a viernes de 9:00 a 5:00.
 */
uses(MessagingFixtures::class);

beforeEach(function () {
    $this->setUpMessaging();
    cbrSetUp($this);
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    $this->ai = FakeAiGateway::install();
    ($this->in)(fn () => $this->chat->forceFill(['opened_at' => now()])->save());
});

it('agenda de punta a punta por WhatsApp oficial: botón, cita del equipo y un solo aviso', function () {
    ctaStart($this, input: ['service' => $this->web->publicId(), 'date' => '2027-01-07', 'part' => 'morning', 'after' => 'team']);
    expect(ctaSent($this)[0])->toContain('Asesoría para tu página web (30 min)')->toContain('jueves 7');
    $chat = $this->chat->fresh();
    expect($chat->ai_hold)->toBe('task')->and($chat->ai_mode)->toBe('off')->and($chat->assignee_id)->toBe($this->owner->id)
        ->and(ctaTask($this)->step)->toBe('time');

    $first = cbrOptions($this)[0];
    ctaSays($this, $first['title'], button: $first['id']);

    ($this->in)(function () {
        $appointment = Appointment::query()->where('contact_id', $this->contact->id)->firstOrFail();
        expect($appointment->starts_at->setTimezone('America/Bogota')->format('Y-m-d H:i'))->toBe('2027-01-07 09:00')
            ->and($appointment->channel)->toBe('inbox')
            ->and(ctaTask($this))->status->toBe('done')->end_reason->toBe('booked')->booking_id->toBe($appointment->id)->active_conversation_id->toBeNull();
    });
    // Sigue el asesor: la IA queda en pausa, igual que si él hubiera escrito.
    expect($this->chat->fresh()->ai_hold)->toBe('team')->and($this->chat->fresh()->ai_mode)->toBe('off');
    // Un mensaje del cliente, una respuesta: la que confirma la cita.
    expect(ctaSent($this))->toHaveCount(2)->and(ctaSent($this)[1])->toContain('jueves 7');
    // Un solo aviso por el hecho: el de la cita, no otro por la acción.
    expect(array_count_values(array_column(ctaNotices($this), 'kind')))->toMatchArray(['appointment.booked' => 1])->not->toHaveKey('conversation.task_ended');
    expect(ctaEvents($this))->toHaveCount(2)
        ->and(ctaEvents($this)[0])->toMatchArray(['actor' => $this->owner->id, 'kind' => 'booking', 'status' => 'running', 'name' => 'Asesoría para tu página web'])
        ->and(ctaEvents($this)[1])->toMatchArray(['status' => 'done', 'reason' => 'booked']);
});

it('agenda en cada canal con lo que ese canal muestra', function (string $channel, string $provider) {
    $chat = ctaChat($this, $channel, $provider);
    ctaStart($this, input: ['service' => $this->web->publicId(), 'after' => 'team'], chat: $chat);
    // Sin botones, los horarios salen numerados y la persona contesta con el número.
    expect(ctaSent($this, $chat)[0])->toContain('Elige el que te sirva:');
    ctaSays($this, '2', $chat);
    ($this->in)(fn () => expect(Appointment::query()->where('contact_id', $this->contact->id)->count())->toBe(1));
    expect(ctaTask($this, $chat)->end_reason)->toBe('booked')->and(ctaSent($this, $chat))->toHaveCount(2);
})->with([['whatsapp', 'imagina_whats'], ['messenger', 'meta_messenger'], ['instagram', 'meta_instagram'], ['web', 'web']]);

it('en un servicio que se paga antes aparta la hora, manda el enlace y termina', function () {
    ctaStart($this, input: ['service' => $this->hours->publicId(), 'after' => 'team']);
    expect(ctaSent($this)[0])->toContain('$80.000')->toContain('Se paga antes');
    $first = cbrOptions($this)[0];
    ctaSays($this, $first['title'], button: $first['id']);
    ($this->in)(fn () => expect(BookingHold::query()->where('contact_id', $this->contact->id)->where('status', 'held')->count())->toBe(1)
        ->and(Appointment::query()->count())->toBe(0));
    expect(ctaTask($this))->status->toBe('done')->end_reason->toBe('held');
    expect(ctaNotes($this)[0])->toContain('apartó Soporte por horas')->toContain('para pagar $80.000')->not->toContain('anticipo');
});

it('con un anticipo, la persona ve las dos cifras antes de elegir y la nota dice que es el anticipo (0.82.0)', function () {
    ($this->in)(fn () => $this->hours->forceFill(['deposit_type' => 'percent', 'deposit_value' => '30'])->save());
    ctaStart($this, input: ['service' => $this->hours->publicId(), 'after' => 'team']);
    expect(ctaSent($this)[0])->toContain('(60 min, $80.000). Se reserva con $24.000: al elegir te mando el enlace.');
    $first = cbrOptions($this)[0];
    ctaSays($this, $first['title'], button: $first['id']);
    expect(end($this->graph)['text']['body'] ?? '')->toContain('paga $24.000 aquí')->toContain('Los $56.000 que faltan los pagas después.')
        ->and(ctaNotes($this)[0])->toContain('para pagar $24.000 de anticipo');
});

it('elige la persona: primero el servicio y después el horario, solo con los que puede agendar', function () {
    ctaStart($this, input: ['after' => 'team']);
    expect(ctaSent($this)[0])->toContain('¿Qué necesitas agendar?')->toContain('Soporte por horas')->not->toContain('Soporte de tu plan');
    // Lo escribe en vez de tocarlo.
    ctaSays($this, 'la asesoría para mi página web');
    expect(ctaTask($this)->step)->toBe('time')->and(ctaSent($this)[1])->toContain('Asesoría para tu página web (30 min)');
    expect($this->ai->requests)->toBeEmpty();
});

it('al tocar un servicio, los horarios son para cuando eligió el asesor', function () {
    ctaStart($this, input: ['date' => '2027-01-07', 'part' => 'afternoon', 'after' => 'team']);
    ctaSays($this, 'Asesoría para tu página…', button: ChatBookingIds::service($this->web->id));
    expect(ctaTask($this)->step)->toBe('time')->and(ctaSent($this))->toHaveCount(2);
    foreach (ctaTask($this)->data['starts'] as $start) {
        expect(CarbonImmutable::createFromTimestamp($start, 'America/Bogota')->format('Y-m-d a'))->toBe('2027-01-07 pm');
    }
});

it('«el viernes en la tarde» lo entiende sin IA', function () {
    ctaStart($this, input: ['service' => $this->web->publicId(), 'after' => 'team']);
    ctaSays($this, 'El viernes en la tarde');
    $starts = ctaTask($this)->data['starts'];
    expect($this->ai->requests)->toBeEmpty()->and($starts)->not->toBeEmpty();
    foreach ($starts as $start) {
        $at = CarbonImmutable::createFromTimestamp($start, 'America/Bogota');
        expect($at->toDateString())->toBe('2027-01-08')->and((int) $at->format('H'))->toBeGreaterThanOrEqual(12);
    }
    expect(ctaSent($this))->toHaveCount(2);
});

it('lo que no entienden las reglas lo lee la IA, y una fecha inventada no pasa', function () {
    ctaStart($this, input: ['service' => $this->web->publicId(), 'after' => 'team']);
    $this->ai->replyJson(['intent' => 'time', 'date' => null, 'part' => 'evening', 'time' => null, 'value' => null]);
    ctaSays($this, 'Me queda mejor saliendo del trabajo');
    expect($this->ai->requests)->toHaveCount(1)->and(ctaSent($this))->toHaveCount(2);
    // El modelo dice un día que no existe: no se ofrece nada con esa fecha, se vuelve a preguntar.
    $this->ai->replyJson(['intent' => 'time', 'date' => '2027-02-31', 'part' => null, 'time' => null, 'value' => null]);
    ctaSays($this, 'cuando pase lo de mi hermana');
    expect(ctaTask($this)->misses)->toBe(1)->and(ctaSent($this)[2])->toStartWith('No te entendí bien.');
});

it('a la segunda respuesta que no entiende, se la pasa al asesor por su nombre y le avisa', function () {
    $this->ai->enabled = false;
    $this->owner->forceFill(['name' => 'Laura Gómez'])->save();
    ctaStart($this, input: ['service' => $this->web->publicId(), 'after' => 'team']);
    ctaSays($this, 'uy eso está como raro');
    ctaSays($this, 'pues quién sabe');
    expect(ctaTask($this)->end_reason)->toBe('not_understood')->and(ctaSent($this)[2])->toBe('Te paso con Laura para seguir.')
        // El chat queda esperando a una persona.
        ->and($this->chat->fresh()->getAttribute('awaiting_since'))->not->toBeNull()
        ->and(array_column(ctaNotices($this), 'title'))->toBe(['No entendimos dos respuestas de Ana']);
});

it('pidió una persona, dijo que ahora no o cambió de tema: termina y dice lo que toca', function (string $says, ?array $ai, string $reason, string $reply) {
    $ai !== null ? $this->ai->replyJson($ai) : null;
    ctaStart($this, input: ['service' => $this->web->publicId(), 'after' => 'team']);
    ctaSays($this, $says);
    expect(ctaTask($this)->end_reason)->toBe($reason)->and(ctaSent($this))->toHaveCount(2)->and(ctaSent($this)[1])->toContain($reply);
})->with([
    'persona' => ['quiero hablar con un asesor', null, 'asked_person', 'para seguir.'],
    'ahora no' => ['no gracias, por ahora no', null, 'not_now', 'Cuando quieras seguir'],
    'otro tema' => ['¿y cuánto vale una tienda en línea?', ['intent' => 'other', 'date' => null, 'part' => null, 'time' => null, 'value' => null], 'other_topic', 'para seguir.'],
    'queja' => ['llevo tres días sin página y nadie responde', ['intent' => 'upset', 'date' => null, 'part' => null, 'time' => null, 'value' => null], 'upset', 'para seguir.'],
]);

it('dos mensajes seguidos cuentan como una respuesta', function () {
    ctaStart($this, input: ['service' => $this->web->publicId(), 'after' => 'team']);
    Queue::fake([AdvanceChatTask::class]);
    $a = ctaSays($this, 'El jueves');
    $b = ctaSays($this, 'en la mañana');
    Queue::assertPushed(AdvanceChatTask::class, 2);
    $run = fn (Message $m) => ($this->in)(fn () => app()->call([new AdvanceChatTask($this->ws->id, $this->chat->id, $m->id), 'handle']));
    $run($a); // el del primero ve que siguió escribiendo y no contesta
    expect(ctaSent($this))->toHaveCount(1);
    $run($b);
    $run($b); // un reintento no la vuelve a contestar
    expect(ctaSent($this))->toHaveCount(2)->and(ctaTask($this)->prompts)->toBe(2);
    foreach (ctaTask($this)->data['starts'] as $start) {
        expect(CarbonImmutable::createFromTimestamp($start, 'America/Bogota')->format('Y-m-d a'))->toBe('2027-01-07 am');
    }
});

it('le ofrecemos una sola hora y dice «sí»: queda agendada', function () {
    ($this->in)(function () {
        foreach (range(4, 7) as $day) { // solo queda libre el viernes a las 4:30 p. m.
            Appointment::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'service_id' => $this->hours->id, 'starts_at' => cbrAt("2027-01-0{$day} 08:00"),
                'ends_at' => cbrAt("2027-01-0{$day} 18:00"), 'status' => 'booked', 'channel' => 'manual', 'manage_token' => 't'.$day]);
        }
        Appointment::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'service_id' => $this->hours->id, 'starts_at' => cbrAt('2027-01-08 09:00'),
            'ends_at' => cbrAt('2027-01-08 16:30'), 'status' => 'booked', 'channel' => 'manual', 'manage_token' => 't8']);
        BookingService::query()->whereKey($this->web->id)->update(['max_days_ahead' => 4]);
    });
    ctaStart($this, input: ['service' => $this->web->publicId(), 'after' => 'team']);
    expect(ctaTask($this)->data['offered'])->toBe(1)->and(ctaSent($this)[0])->toStartWith('Tengo libre el viernes 8 de enero a las 4:30 pm para Asesoría para tu página web (30 min). ¿Te la agendo?');
    ctaSays($this, 'Sí, perfecto');
    expect(ctaTask($this)->end_reason)->toBe('booked');
    ($this->in)(fn () => expect(Appointment::query()->where('service_id', $this->web->id)->count())->toBe(1));
    expect(ctaSent($this))->toHaveCount(2);
});

it('pide los datos uno por uno, guarda cada respuesta donde va y deja el resumen', function () {
    ($this->in)(fn () => ContactField::query()->create(['workspace_id' => $this->ws->id, 'key' => 'sitio_web', 'label' => 'Sitio web', 'type' => 'text', 'source' => 'panel']));
    $set = chatTaskQuestions($this->ws, ['name' => 'Datos para soporte', 'outro' => null, 'questions' => [
        ['id' => 'q1', 'text' => '¿Cuál es tu sitio web?', 'type' => 'text', 'options' => [], 'optional' => false, 'field' => 'sitio_web'],
        ['id' => 'q2', 'text' => '¿Es urgente?', 'type' => 'yes_no', 'options' => [], 'optional' => false, 'field' => null],
        ['id' => 'q3', 'text' => '¿Qué falla?', 'type' => 'choice', 'options' => ['El pago', 'El correo'], 'optional' => false, 'field' => null],
    ]]);
    ctaStart($this, 'questions', ['question_set' => $set->publicId(), 'after' => 'team']);
    expect(ctaSent($this))->toBe(["Te hago unas preguntas cortas.\n\n¿Cuál es tu sitio web?"]);

    ctaSays($this, 'mitienda.com');
    // Se guarda al llegar, no al final.
    expect($this->contact->fresh()->custom_attributes)->toMatchArray(['sitio_web' => 'mitienda.com'])->and(ctaTask($this)->step)->toBe('q2');
    $yes = cbrOptions($this)[0];
    expect($yes['title'])->toBe('Sí');
    ctaSays($this, 'Sí', button: $yes['id']);
    ctaSays($this, 'el pago');

    expect(ctaTask($this))->status->toBe('done')->end_reason->toBe('answered');
    expect(ctaSent($this))->toHaveCount(4)->and(ctaSent($this)[3])->toStartWith('¡Gracias! Ya tengo tus datos. Te paso con');
    expect(ctaNotes($this)[0])->toContain('Sitio web: mitienda.com')->toContain('Es urgente: Sí')->toContain('El pago');
    expect(ctaNotices($this)[0]['title'])->toContain('respondió «Datos para soporte»');
    expect($this->ai->requests)->toBeEmpty();
});

it('en un canal sin botones, un «1» a «¿cuántos productos tienes?» se guarda como 1 y «saltar» la salta', function () {
    $chat = ctaChat($this, 'whatsapp', 'imagina_whats');
    $set = chatTaskQuestions($this->ws, ['questions' => [
        ['id' => 'q1', 'text' => '¿Cuántos productos tienes?', 'type' => 'number', 'options' => [], 'optional' => true, 'field' => null],
        ['id' => 'q2', 'text' => '¿Cuántas sedes tienes?', 'type' => 'number', 'options' => [], 'optional' => true, 'field' => null],
    ]]);
    ctaStart($this, 'questions', ['question_set' => $set->publicId(), 'after' => 'team'], $chat);
    expect(ctaSent($this, $chat)[0])->toContain('Si no lo tienes, escribe «saltar».')->not->toContain('1.');
    ctaSays($this, '1', $chat);
    ctaSays($this, 'saltar', $chat);
    expect(ctaTask($this, $chat))->end_reason->toBe('answered')->and(ctaTask($this, $chat)->data['answers'])->toBe(['q1' => '1']);
});

it('no pisa lo que escribió una persona ni guarda un dato sensible, y lo respondido no se pierde al detenerla', function () {
    ($this->in)(function () {
        ContactField::query()->create(['workspace_id' => $this->ws->id, 'key' => 'sitio_web', 'label' => 'Sitio web', 'type' => 'text', 'source' => 'panel']);
        ContactField::query()->create(['workspace_id' => $this->ws->id, 'key' => 'salud', 'label' => 'Salud', 'type' => 'text', 'source' => 'panel', 'is_sensitive' => true]);
        $this->contact->forceFill(['custom_attributes' => ['sitio_web' => 'escrito-a-mano.com']])->save();
    });
    $set = chatTaskQuestions($this->ws, ['questions' => [
        ['id' => 'q1', 'text' => '¿Cuál es tu sitio web?', 'type' => 'text', 'options' => [], 'optional' => false, 'field' => 'sitio_web'],
        ['id' => 'q2', 'text' => '¿Algo que debamos saber?', 'type' => 'text', 'options' => [], 'optional' => false, 'field' => 'salud'],
        ['id' => 'q3', 'text' => '¿Tu correo?', 'type' => 'email', 'options' => [], 'optional' => false, 'field' => null],
    ]]);
    ctaStart($this, 'questions', ['question_set' => $set->publicId(), 'after' => 'team']);
    ctaSays($this, 'otra-tienda.com');
    ctaSays($this, 'mi tarjeta es 4111 1111 1111 1111');
    expect($this->contact->fresh()->custom_attributes)->toBe(['sitio_web' => 'escrito-a-mano.com']);
    $task = ctaTask($this);
    expect($task->step)->toBe('q3')->and($task->data['answers']['q2'])->toBe('mi tarjeta es •••• 1111');
    // Lo respondido va cifrado en la base.
    expect((string) DB::table('chat_tasks')->where('id', $task->id)->value('data'))->not->toContain('otra-tienda');
    $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/inbox/conversations/{$this->chat->publicId()}/tasks/{$task->publicId()}/stop")->assertOk();
    expect(ctaTask($this)->end_reason)->toBe('team_stopped')->and(ctaNotes($this)[0])->toContain('Alcanzó a responder:')->toContain('otra-tienda.com');
    expect(ctaNotices($this))->toBe([]);
});

it('una foto vale como respuesta de una pregunta de texto; una nota de voz que no se oyó se pide escrita', function () {
    config(['igr-ai.media.wait_seconds' => 0]);
    $set = chatTaskQuestions($this->ws);
    ctaStart($this, 'questions', ['question_set' => $set->publicId(), 'after' => 'team']);
    ctaSays($this, null, type: 'audio');
    expect(ctaTask($this))->step->toBe('q1')->misses->toBe(1)->and(ctaSent($this)[1])->toStartWith('¿Me lo escribes, por favor?');
    ctaSays($this, null, type: 'image');
    expect(ctaTask($this))->step->toBe('q2')->misses->toBe(0)->and(ctaTask($this)->data['answers'])->toBe(['q1' => 'Mandó una foto']);
});

it('si el asesor escribe mientras se lee la respuesta, la acción se calla', function () {
    ctaStart($this, input: ['service' => $this->web->publicId(), 'after' => 'team']);
    $this->ai->during(fn () => ($this->in)(fn () => app(SendInboxMessage::class)->handle($this->chat->fresh(), ['type' => 'text', 'text' => 'Yo te ayudo'], $this->owner->id)));
    $this->ai->replyJson(['intent' => 'time', 'date' => null, 'part' => 'evening', 'time' => null, 'value' => null]);
    ctaSays($this, 'Me queda mejor saliendo del trabajo');
    expect(ctaTask($this)->end_reason)->toBe('team_wrote')->and(ctaSent($this))->toHaveCount(2)->and(ctaSent($this)[1])->toBe('Yo te ayudo');
});

it('tocar una opción de una pregunta anterior corrige esa respuesta, sin otra respuesta', function () {
    $set = chatTaskQuestions($this->ws, ['questions' => [
        ['id' => 'q1', 'text' => '¿Es urgente?', 'type' => 'yes_no', 'options' => [], 'optional' => false, 'field' => null],
        ['id' => 'q2', 'text' => '¿Qué necesitas?', 'type' => 'text', 'options' => [], 'optional' => false, 'field' => null],
    ]]);
    ctaStart($this, 'questions', ['question_set' => $set->publicId(), 'after' => 'team']);
    [$yes, $no] = cbrOptions($this);
    ctaSays($this, 'Sí', button: $yes['id']);
    ctaSays($this, 'No', button: $no['id']);
    expect(ctaTask($this)->data['answers'])->toBe(['q1' => 'No'])->and(ctaTask($this)->step)->toBe('q2')->and(ctaSent($this))->toHaveCount(2);
});

it('«sigue la IA»: al terminar bien, el chat vuelve al agente; si se detiene, queda con el equipo', function () {
    $set = chatTaskQuestions($this->ws, ['questions' => [['id' => 'q1', 'text' => '¿Qué necesitas?', 'type' => 'text', 'options' => [], 'optional' => false, 'field' => null]]]);
    ctaStart($this, 'questions', ['question_set' => $set->publicId(), 'after' => 'ai']);
    ctaSays($this, 'arreglar el pago');
    expect($this->chat->fresh())->ai_mode->toBe('auto')->ai_hold->toBeNull()->and(ctaSent($this)[1])->toBe('¡Gracias! Ya tengo tus datos.');

    ctaStart($this, 'questions', ['question_set' => $set->publicId(), 'after' => 'ai']);
    ctaSays($this, 'quiero hablar con una persona');
    expect($this->chat->fresh())->ai_mode->toBe('off')->ai_hold->toBe('team');
});

it('un horario que quedó de una acción detenida todavía agenda, y su número escrito no', function () {
    ctaStart($this, input: ['service' => $this->web->publicId(), 'after' => 'team']);
    $first = cbrOptions($this)[4];
    $this->travel(1)->minutes();
    ($this->in)(fn () => app(EndChatTask::class)->inChat($this->chat->fresh(), 'team_stopped', $this->owner->id));
    ctaSays($this, $first['title'], button: $first['id']);
    ($this->in)(fn () => expect(Appointment::query()->where('contact_id', $this->contact->id)->count())->toBe(1));

    // En un canal sin botones, con otro mensaje del equipo en medio el «1» ya no es una opción.
    $chat = ctaChat($this, 'whatsapp', 'imagina_whats');
    ctaStart($this, input: ['service' => $this->hours->publicId(), 'after' => 'team'], chat: $chat);
    ($this->in)(fn () => app(SendInboxMessage::class)->handle($chat->fresh(), ['type' => 'text', 'text' => 'Mejor te llamo'], $this->owner->id));
    ctaSays($this, '1', $chat);
    ($this->in)(fn () => expect(BookingHold::query()->count())->toBe(0));
});

it('no se puede iniciar: cada motivo con su texto', function () {
    $why = function (string $kind = 'booking', array $input = []): ?ChatTaskBlocked {
        try {
            ctaStart($this, $kind, $input + ['after' => 'team']);
        } catch (ChatTaskBlocked $e) {
            return $e;
        }

        return null;
    };
    $set = chatTaskQuestions($this->ws);
    ($this->in)(fn () => $this->chat->forceFill(['last_inbound_at' => now()->subHours(25), 'window_expires_at' => now()->subHour()])->save());
    expect($why())->reason->toBe('window_closed')->getMessage()->toContain('Envía una plantilla')
        ->and($why('questions', ['question_set' => $set->publicId()]))->reason->toBe('window_closed');
    ($this->in)(fn () => $this->chat->forceFill(['last_inbound_at' => now(), 'window_expires_at' => now()->addDay()])->save());
    ($this->in)(fn () => $this->wa->forceFill(['status' => 'paused'])->save());
    expect($why())->reason->toBe('channel_down')->getMessage()->toBe('Este número no está enviando mensajes ahora.');
    ($this->in)(fn () => $this->wa->forceFill(['status' => 'active'])->save());
    ($this->in)(fn () => BookingService::query()->update(['active' => false]));
    expect($why())->reason->toBe('no_services');
    ($this->in)(fn () => BookingService::query()->update(['active' => true]));
    // Messenger fuera de las 24 horas: puede escribir una persona, no una acción.
    $social = ctaChat($this, 'messenger', 'meta_messenger');
    ($this->in)(fn () => $social->forceFill(['last_inbound_at' => now()->subHours(30), 'window_expires_at' => now()->subHours(6)])->save());
    expect(($this->in)(fn () => app(StartChatTask::class)->blocked($this->ws, $social->fresh(), 'booking')))->reason->toBe('human_agent');
    // Un número sin ventana (Imagina Whats) tampoco le escribe a quien no escribe hace días.
    $iw = ctaChat($this, 'whatsapp', 'imagina_whats');
    ($this->in)(fn () => $iw->forceFill(['last_inbound_at' => now()->subDays(3), 'window_expires_at' => null])->save());
    expect(($this->in)(fn () => app(StartChatTask::class)->blocked($this->ws, $iw->fresh(), 'questions')))->reason->toBe('window_closed');
    ($this->in)(fn () => expect(ChatTask::query()->count())->toBe(0));
    expect(ctaSent($this))->toBe([])->and($this->chat->fresh()->ai_hold)->toBeNull();
});

it('si el primer mensaje no sale, el chat queda como estaba', function () {
    Http::swap(new Factory);
    Http::fake(['graph.test/*' => fn (HttpRequest $r) => Http::response(['error' => ['message' => 'x', 'code' => 131047]], 400)]);
    ($this->in)(fn () => AgentSettings::query()->update(['enabled' => false]));
    ($this->in)(fn () => $this->chat->forceFill(['ai_mode' => 'off', 'ai_hold' => 'person'])->save());
    ($this->in)(fn () => ChannelAccount::query()->whereKey($this->wa->id)->update(['status' => 'disconnected']));
    expect(fn () => ctaStart($this, input: ['service' => $this->web->publicId(), 'after' => 'team']))->toThrow(ChatTaskBlocked::class);
    expect($this->chat->fresh())->ai_hold->toBe('person')->ai_mode->toBe('off')->assignee_id->toBeNull()->and(ctaTask($this))->toBeNull()->and(ctaEvents($this))->toBe([]);
});

it('dos personas la inician a la vez: la segunda sabe quién fue', function () {
    $this->owner->forceFill(['name' => 'Laura'])->save();
    $other = $this->addMember($this->ws, WorkspaceRole::Admin);
    ctaStart($this, input: ['service' => $this->web->publicId(), 'after' => 'team']);
    expect(fn () => ctaStart($this, input: ['after' => 'team'], user: $other))
        ->toThrow(ChatTaskBlocked::class, 'Ya hay una acción en curso en este chat. La inició Laura.');
    // Justo al mismo tiempo: la primera revisión no la vio y la base no deja dos.
    ($this->in)(function () use ($other) {
        $claim = new ReflectionMethod(StartChatTask::class, 'claim');
        expect(fn () => $claim->invoke(app(StartChatTask::class), $this->ws, $this->chat->fresh(), $this->contact, 'booking', 'team', $other))
            ->toThrow(ChatTaskBlocked::class, 'La inició Laura.');
        expect(ChatTask::query()->count())->toBe(1);
    });
    expect(ctaSent($this))->toHaveCount(1);
});

it('si la primera pregunta no sale, la acción termina, la IA vuelve a como estaba y quien la inició se entera (0.84.0)', function () {
    ($this->in)(fn () => $this->chat->forceFill(['awaiting_since' => now()->subMinutes(10)])->save());
    // Meta la recibe y después avisa que no la entregó: la acción ya corría.
    $task = ctaStart($this, input: ['service' => $this->web->publicId(), 'after' => 'team']);
    expect($this->chat->fresh())->ai_hold->toBe('task')->awaiting_since->toBeNull();
    ($this->in)(function () {
        $message = Message::query()->where('direction', 'out')->where('conversation_id', $this->chat->id)->firstOrFail();
        $message->forceFill(['status' => 'failed', 'error_code' => '131026', 'failed_reason' => '(#131026) Message undeliverable'])->save();
        ChatPulse::delivery($message);
        ChatPulse::delivery($message);
    });

    expect(ctaTask($this))->id->toBe($task->id)->status->toBe('failed')->end_reason->toBe('send_failed')
        ->and($this->chat->fresh()->ai_hold)->not->toBe('task')
        ->and($this->chat->fresh()->awaiting_since?->toIso8601String())->toBe(now()->subMinutes(10)->toIso8601String())
        ->and(array_column(ctaNotices($this), 'title'))->toBe(['No salió el mensaje para Ana'])
        ->and(implode(' ', ctaNotes($this)))->toContain('No salió el mensaje para Ana');

    // Y a las dos horas no dice que la persona no respondió.
    $this->travel(125)->minutes();
    $this->artisan('igr:inbox:tasks')->assertSuccessful();
    expect(ctaTask($this)->end_reason)->toBe('send_failed')->and(ctaNotices($this))->toHaveCount(1);
});

it('si Meta la rechaza al instante, quien inicia la acción lo ve ahí mismo y el chat queda como estaba (0.84.0)', function () {
    Http::swap(new Factory);
    Http::fake(['graph.test/*' => fn (HttpRequest $r) => Http::response(['error' => ['message' => '(#131026) Message undeliverable', 'code' => 131026]], 400)]);

    expect(fn () => ctaStart($this, input: ['service' => $this->web->publicId(), 'after' => 'team']))->toThrow(ChatTaskBlocked::class, 'WhatsApp no pudo entregarlo');

    expect(ctaTask($this))->status->toBe('failed')->end_reason->toBe('send_failed')->active_conversation_id->toBeNull()
        ->and($this->chat->fresh()->ai_hold)->not->toBe('task')
        ->and(array_column(ctaEvents($this), 'status'))->toBe(['failed']);
});
