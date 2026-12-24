<?php

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Commerce\Models\Order;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Intelligence\Ai\Agent\Console\AgentScoreCommand;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTestCase;
use App\Domain\Intelligence\Ai\Agent\Models\ConversationScore;
use App\Domain\Intelligence\Ai\Agent\Models\ConversationTopic;
use App\Domain\Intelligence\Ai\Agent\Support\ConversationTopics;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Privacy\Actions\DeleteContactData;
use App\Domain\Reports\Mail\WeeklyReportMail;
use App\Domain\Reports\SendWeeklyReport;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

require_once __DIR__.'/../Bookings/BookingFixtures.php';

/*
 * 0.18.0 «Calidad medible» (inteligencia.md §6.15): la IA califica cada chat que se cerró o quedó en calma (nota de 1 a 5,
 * motivo, si se resolvió y quién, sentimiento, tema y el mensaje donde se torció) sin datos personales; el resultado de
 * negocio sale de los datos. «Desempeño», los temas, «Qué cambió esta semana», el filtro «Nota baja» de la bandeja,
 * «Experiencia» en «Por revisar», el correo del lunes y la privacidad.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-02 15:00:00', 'UTC'));
    Cache::flush();
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    $this->ai = FakeAiGateway::install();
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->api = "/api/w/{$this->ws->publicId()}";
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    ($this->in)(fn () => AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6,
        'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false]]));
    $this->account = ($this->in)(fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
        'display_name' => 'WA', 'status' => 'active', 'external_id' => '2001', 'config' => ['phone_number_id' => '2001', 'access_token' => 'EAAG-prueba']]));
});

function cqAt(string $time, string $day = '2026-12-02'): CarbonImmutable
{
    return CarbonImmutable::parse("{$day} {$time}:00", 'UTC');
}

/** @param  array<string, mixed>  $contact */
function cqChat($test, array $contact = [], string $status = 'open'): Conversation
{
    return ($test->in)(function () use ($test, $contact, $status) {
        $person = Contact::query()->create($contact + ['workspace_id' => $test->ws->id, 'first_name' => 'Laura', 'last_name' => 'Gómez', 'phone' => '+57300'.random_int(1000000, 9999999)]);

        return Conversation::query()->create(['workspace_id' => $test->ws->id, 'contact_id' => $person->id, 'channel_account_id' => $test->account->id,
            'status' => $status, 'ai_mode' => 'auto', 'window_expires_at' => now()->addHours(20), 'last_inbound_at' => now(), 'last_message_at' => now()]);
    });
}

function cqSay($test, Conversation $c, string $direction, string $text, bool $ai = false): Message
{
    return ($test->in)(function () use ($test, $c, $direction, $text, $ai) {
        $m = Message::query()->create([
            'workspace_id' => $test->ws->id, 'contact_id' => $c->contact_id, 'channel_account_id' => $c->channel_account_id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
            'provider_message_id' => 'wamid.'.uniqid(), 'direction' => $direction, 'kind' => 'service', 'source_type' => 'inbox',
            'status' => $direction === 'in' ? 'received' : 'sent', 'payload' => ['type' => 'text', 'text' => $text], 'conversation_id' => $c->id,
        ]);
        if ($ai) {
            ConversationEvent::record($test->ws->id, $c->id, 'message', 'ai', ['message' => $m->publicId()]);
        }
        $c->forceFill(['last_message_at' => now()])->save();

        return $m;
    });
}

/** @param  array<string, mixed>  $over */
function cqReply(array $over = []): array
{
    return $over + ['nota' => 4, 'motivo' => 'Respondió lo que preguntó el cliente', 'resolucion' => 'ia', 'sentimiento' => 'positivo', 'tema' => 'Costo del envío', 'mensaje' => 0];
}

/** Una calificación hecha a mano (para «Desempeño», los temas y el correo), cada una en su propio chat y de nadie del equipo. */
function cqScore($test, array $attrs = [], ?Conversation $c = null): ConversationScore
{
    $c ??= cqChat($test);
    $topic = $attrs['topic'] ?? null;
    unset($attrs['topic']);

    return ($test->in)(fn () => ConversationScore::query()->create($attrs + [
        'workspace_id' => $test->ws->id, 'conversation_id' => $c->id, 'contact_id' => $c->contact_id, 'latest' => true, 'score' => 4, 'resolution' => 'ai',
        'sentiment' => 'neutral', 'topic_id' => $topic !== null ? ConversationTopics::resolve($test->ws->id, $topic)?->id : null, 'ai_involved' => true,
        'messages' => 4, 'source' => 'ai', 'scored_at' => now(), 'people_at' => now(), 'review_status' => ($attrs['score'] ?? 4) <= ConversationScore::LOW ? 'pending' : null,
    ]));
}

function cqScores($test): array
{
    return ($test->in)(fn () => ConversationScore::query()->orderBy('scored_at')->orderBy('id')->get()->all());
}

it('califica un chat en calma sin datos personales: nota, motivo, tema, mensaje marcado y quién lo resolvió', function () {
    $this->travelTo(cqAt('10:00'));
    $c = cqChat($this);
    cqSay($this, $c, 'in', 'Hola, soy Laura, ¿cuánto vale el envío a Cali? Escríbeme a laura@correo.co');
    $out = cqSay($this, $c, 'out', 'Hola, el envío cuesta 12.000', ai: true);
    cqSay($this, $c, 'in', 'Muy caro, mejor no');
    $this->travelTo(cqAt('15:00'));

    $this->ai->replyJson(cqReply(['nota' => 2, 'motivo' => 'El envío de 12.000 le pareció caro y no se le ofreció otra opción', 'sentimiento' => 'negativo', 'mensaje' => 2]));
    $this->artisan('igr:agent:score')->assertSuccessful();

    $request = $this->ai->requests[0]['request'];
    $prompt = $request->messages[0]['content'];
    expect($request->feature)->toBe('conversation_quality')
        ->and($prompt)->not->toContain('Laura')->not->toContain('laura@correo.co')
        ->toContain('[1] Cliente:')->toContain('[2] Asistente IA: Hola, el envío cuesta 12.000')->toContain('[3] Cliente: Muy caro');
    $scores = cqScores($this);
    expect($scores)->toHaveCount(1);
    $s = $scores[0];
    expect($s->score)->toBe(2)->and($s->reason)->toBe('El envío de 12.000 le pareció caro y no se le ofreció otra opción')
        ->and($s->resolution)->toBe('ai')->and($s->sentiment)->toBe('negative')->and($s->flagged_message_id)->toBe($out->id)
        ->and($s->review_status)->toBe('pending')->and($s->ai_involved)->toBeTrue()->and($s->messages)->toBe(3)->and($s->latest)->toBeTrue()
        ->and($s->outcome)->toBeNull();
    $topic = ($this->in)(fn () => ConversationTopic::query()->sole());
    expect($topic->name)->toBe('Costo del envío')->and($s->topic_id)->toBe($topic->id);
    // El motivo va cifrado en la base.
    expect((string) DB::table('ai_conversation_scores')->value('reason'))->not->toContain('12.000');

    // Sin mensajes nuevos no se vuelve a calificar.
    $this->artisan('igr:agent:score')->assertSuccessful();
    expect($this->ai->requests)->toHaveCount(1);

    // Vuelve a escribir: se califica solo el tramo nuevo, con los temas que ya usa el negocio.
    $this->travelTo(cqAt('16:00'));
    cqSay($this, $c, 'in', 'Bueno, ¿y a Medellín?');
    cqSay($this, $c, 'out', 'A Medellín el envío es gratis');
    $this->travelTo(cqAt('20:00'));
    // La IA dice que lo resolvió el asistente, pero respondió el equipo: manda lo que pasó.
    $this->ai->replyJson(cqReply(['nota' => 5, 'motivo' => 'Le dieron el costo que buscaba', 'tema' => 'Costos de envío']));
    $this->artisan('igr:agent:score')->assertSuccessful();

    $prompt = $this->ai->requests[1]['request']->messages[0]['content'];
    expect($prompt)->toContain('# Temas que ya usa el negocio')->toContain('- Costo del envío')->not->toContain('Muy caro')->toContain('[1] Cliente: Bueno');
    $scores = cqScores($this);
    expect($scores)->toHaveCount(2)->and($scores[0]->latest)->toBeFalse()->and($scores[1]->latest)->toBeTrue()
        ->and($scores[1]->resolution)->toBe('team')->and($scores[1]->review_status)->toBeNull()->and($scores[1]->ai_involved)->toBeFalse()
        ->and($scores[1]->topic_id)->toBe($topic->id);
    expect(($this->in)(fn () => ConversationTopic::query()->count()))->toBe(1);
});

it('no califica familia ni equipo, ni chats que siguen activos, ni pasa el tope del mes; un chat cerrado sí', function () {
    $this->travelTo(cqAt('10:00'));
    $family = cqChat($this, ['relationship' => 'personal']);
    cqSay($this, $family, 'in', 'Hola mija, ¿vienes el domingo?');
    cqSay($this, $family, 'out', 'Sí, allá estaré');
    $this->travelTo(cqAt('14:30'));
    $active = cqChat($this);
    cqSay($this, $active, 'in', '¿Tienen la camisa en talla M?');
    cqSay($this, $active, 'out', 'Sí, la tenemos');
    $closed = cqChat($this, [], 'closed');
    cqSay($this, $closed, 'in', '¿Abren el domingo?');
    cqSay($this, $closed, 'out', 'No, solo de lunes a sábado');
    $this->travelTo(cqAt('15:00'));

    $this->ai->replyJson(cqReply(['tema' => 'Horario']));
    $this->artisan('igr:agent:score')->assertSuccessful();
    expect($this->ai->requests)->toHaveCount(1)->and(cqScores($this))->toHaveCount(1)->and(cqScores($this)[0]->conversation_id)->toBe($closed->id);

    // Tope del mes: con una al mes, la segunda espera al mes siguiente.
    config(['igr-ai.quality.monthly_scores' => 1]);
    $this->travelTo(cqAt('18:00'));
    $this->artisan('igr:agent:score')->assertSuccessful();
    expect($this->ai->requests)->toHaveCount(1);
    $this->actingAs($this->owner)->getJson("{$this->api}/agent/quality")->assertOk()->assertJsonPath('usage', ['month' => 1, 'cap' => 1]);

    // Con «Calificar mis chats» apagado no se califica nada.
    config(['igr-ai.quality.monthly_scores' => 100]);
    $this->actingAs($this->owner)->putJson("{$this->api}/agent/quality/settings", ['score_chats' => false])->assertOk();
    $this->artisan('igr:agent:score')->assertSuccessful();
    expect($this->ai->requests)->toHaveCount(1);
});

it('busca los chats por calificar con el workspace_id en cada subconsulta (usa el índice de mensajes por chat)', function () {
    $this->travelTo(cqAt('10:00'));
    $closed = cqChat($this, [], 'closed');
    cqSay($this, $closed, 'in', '¿Abren el domingo?');
    cqSay($this, $closed, 'out', 'No, solo de lunes a sábado');
    $this->travelTo(cqAt('15:00'));
    $sql = [];
    DB::listen(function ($q) use (&$sql): void {
        if (str_contains($q->sql, 'ai_conversation_scores')) {
            $sql[] = $q->sql;
        }
    });

    expect(($this->in)(fn () => AgentScoreCommand::due($this->ws, 10)))->toBe([$closed->id])
        ->and($sql)->toHaveCount(1);
    foreach (['m', 's', 'n'] as $alias) {
        expect(substr_count($sql[0], "`{$alias}`.`workspace_id` = `conversations`.`workspace_id`"))->toBe($alias === 'm' ? 2 : 1);
    }
});

it('si la IA se niega o responde mal no reintenta en bucle: espera un mensaje nuevo del chat', function () {
    $this->travelTo(cqAt('10:00'));
    $c = cqChat($this);
    cqSay($this, $c, 'in', '¿Cuánto demora un pedido?');
    cqSay($this, $c, 'out', 'De 2 a 3 días hábiles');
    $this->travelTo(cqAt('15:00'));

    $this->ai->refuse();
    $this->artisan('igr:agent:score')->assertSuccessful();
    $this->artisan('igr:agent:score')->assertSuccessful();
    expect($this->ai->requests)->toHaveCount(1)->and(cqScores($this))->toBe([]);

    cqSay($this, $c, 'in', 'Gracias');
    $this->travelTo(cqAt('19:00'));
    $this->ai->replyJson(['nota' => 'buena']);
    $this->artisan('igr:agent:score')->assertSuccessful();
    expect($this->ai->requests)->toHaveCount(2)->and(cqScores($this))->toBe([]);

    // Un motivo con cifras que no están en el chat se descarta; la nota se queda.
    cqSay($this, $c, 'in', '¿Y si pago hoy?');
    cqSay($this, $c, 'out', 'Sale mañana');
    $this->travelTo(cqAt('23:00'));
    $this->ai->replyJson(cqReply(['motivo' => 'Le dijo que llega en 15 días', 'tema' => 'Tiempo de entrega']));
    $this->artisan('igr:agent:score')->assertSuccessful();
    expect(cqScores($this))->toHaveCount(1)->and(cqScores($this)[0]->reason)->toBeNull()->and(cqScores($this)[0]->score)->toBe(4);
});

it('el resultado sale de los datos: venta, cita o lead del cliente en ese tramo', function () {
    [$site] = $this->connectedSite($this->ws);
    $this->travelTo(cqAt('09:00'));
    $sale = cqChat($this);
    $booking = cqChat($this);
    $lead = cqChat($this);
    foreach ([$sale, $booking, $lead] as $c) {
        cqSay($this, $c, 'in', 'Hola, quiero comprar');
        cqSay($this, $c, 'out', 'Con gusto', ai: true);
    }
    $this->travelTo(cqAt('10:00'));
    ($this->in)(fn () => Order::query()->create(['workspace_id' => $this->ws->id, 'site_id' => $site->id, 'external_id' => '5001', 'number' => '5001', 'contact_id' => $sale->contact_id,
        'status' => 'processing', 'is_paid' => true, 'paid_at' => now(), 'currency' => 'COP', 'subtotal' => '250000.00', 'total' => '250000.00', 'total_ws' => '250000.00', 'refunded' => '0.00']));
    $service = bookingService($this->ws);
    ($this->in)(fn () => Appointment::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $booking->contact_id, 'service_id' => $service->id,
        'starts_at' => now()->addDays(2), 'ends_at' => now()->addDays(2)->addHour(), 'status' => 'confirmed', 'channel' => 'manual', 'manage_token' => Str::random(40)]));
    ($this->in)(fn () => Lead::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $lead->contact_id, 'stage' => 'new', 'origin' => 'whatsapp',
        'score' => 40, 'temperature' => 'warm', 'value_ws' => '900000', 'score_reasons' => [], 'last_activity_at' => now()]));
    $this->travelTo(cqAt('15:00'));

    $this->ai->replyJson(cqReply())->replyJson(cqReply())->replyJson(cqReply());
    $this->artisan('igr:agent:score')->assertSuccessful();

    $by = collect(cqScores($this))->keyBy('conversation_id');
    expect($by[$sale->id]->outcome)->toBe('sale')->and($by[$sale->id]->outcome_value_ws)->toBe('250000.00')
        ->and($by[$booking->id]->outcome)->toBe('booking')
        ->and($by[$lead->id]->outcome)->toBe('lead')->and($by[$lead->id]->outcome_value_ws)->toBe('900000.00');
});

it('reconoce el mismo tema escrito parecido y el dueño puede unir dos temas', function () {
    $ws = $this->ws->id;
    $a = ($this->in)(fn () => ConversationTopics::resolve($ws, 'Costo del envío'));
    expect(($this->in)(fn () => ConversationTopics::resolve($ws, 'costos de envio'))->id)->toBe($a->id)
        ->and(($this->in)(fn () => ConversationTopics::resolve($ws, 'Costo de los envíos.'))->id)->toBe($a->id);
    $b = ($this->in)(fn () => ConversationTopics::resolve($ws, 'Precio del domicilio'));
    expect($b->id)->not->toBe($a->id)->and(($this->in)(fn () => ConversationTopics::resolve($ws, '')))->toBeNull();

    cqScore($this, ['topic' => 'Precio del domicilio', 'score' => 2]);
    cqScore($this, ['topic' => 'Costo del envío', 'score' => 5]);
    $agent = $this->userWith2fa();
    $this->ws->users()->attach($agent->id, ['role' => WorkspaceRole::Agent->value]);
    $this->actingAs($agent)->postJson("{$this->api}/agent/quality/topics/{$b->publicId()}/merge", ['into' => $a->publicId()])->assertForbidden();
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/quality/topics/{$b->publicId()}/merge", ['into' => $b->publicId()])->assertStatus(422);
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/quality/topics/{$b->publicId()}/merge", ['into' => $a->publicId()])
        ->assertOk()->assertJsonPath('topic.id', $a->publicId());

    expect(collect(cqScores($this))->pluck('topic_id')->unique()->values()->all())->toBe([$a->id]);
    // El nombre unido sigue llevando al tema que quedó.
    expect(($this->in)(fn () => ConversationTopics::resolve($ws, 'Precio del domicilio'))->id)->toBe($a->id);
    $topics = $this->actingAs($this->owner)->getJson("{$this->api}/agent/quality")->assertOk()->json('topics');
    expect($topics)->toHaveCount(1)->and($topics[0])->toMatchArray(['id' => $a->publicId(), 'name' => 'Costo del envío', 'chats' => 2, 'previous' => 0, 'change' => 2, 'average' => 3.5]);
    expect(DB::table('audit_logs')->where('action', 'agent.topic_merged')->count())->toBe(1);
});

it('«Desempeño»: nota con su tendencia, lo que resolvió la IA, distribución, temas y los peores chats que cada quien puede abrir', function () {
    $agent = $this->userWith2fa();
    $this->ws->users()->attach($agent->id, ['role' => WorkspaceRole::Agent->value]);
    $mine = cqChat($this);
    ($this->in)(fn () => $mine->forceFill(['assignee_id' => $agent->id])->save());
    cqScore($this, ['score' => 5, 'topic' => 'Cambio de talla']);
    cqScore($this, ['score' => 4, 'topic' => 'Cambio de talla']);
    cqScore($this, ['score' => 2, 'resolution' => 'team', 'outcome' => 'sale', 'outcome_value_ws' => '100000.00', 'topic' => 'Costo del envío', 'reason' => 'Tardó en responder']);
    cqScore($this, ['score' => 1, 'resolution' => 'unresolved', 'sentiment' => 'negative', 'topic' => 'Costo del envío'], $mine);
    cqScore($this, ['score' => 3, 'scored_at' => now()->subDays(40)]);
    // Un chat calificado de otro negocio no cuenta.
    $other = $this->workspaceFor($this->userWith2fa());
    app(CurrentWorkspace::class)->run($other, fn () => ConversationScore::query()->create(['workspace_id' => $other->id, 'conversation_id' => (string) Str::ulid(),
        'latest' => true, 'score' => 1, 'resolution' => 'ai', 'sentiment' => 'neutral', 'scored_at' => now()]));

    $res = $this->actingAs($this->owner)->getJson("{$this->api}/agent/quality")->assertOk();
    expect($res->json('overview'))->toMatchArray(['days' => 30, 'scored' => 4, 'average' => 3, 'previous_average' => 3, 'previous_scored' => 1,
        'ai_rate' => 0.5, 'team_rate' => 0.25, 'unresolved_rate' => 0.25, 'negative_rate' => 0.25, 'low' => 2, 'sales' => 1, 'revenue' => '100000.00'])
        ->and($res->json('overview.distribution'))->toEqual(['1' => 1, '2' => 1, '3' => 0, '4' => 1, '5' => 1])
        ->and($res->json('overview.daily'))->toEqual([['date' => '2026-12-02', 'average' => 3, 'chats' => 4]])
        ->and(array_column($res->json('overview.worst'), 'score'))->toBe([1, 2])
        ->and($res->json('overview.worst.1.reason'))->toBe('Tardó en responder')
        ->and($res->json('overview.worst.0.conversation.id'))->toBe($mine->publicId())
        ->and(collect($res->json('topics'))->pluck('name')->sort()->values()->all())->toBe(['Cambio de talla', 'Costo del envío'])
        ->and(collect($res->json('topics'))->keyBy('name')['Costo del envío'])->toMatchArray(['chats' => 2, 'ai_rate' => 0, 'average' => 1.5, 'sales' => 1, 'revenue' => '100000.00'])
        ->and($res->json('can_manage'))->toBeTrue()->and($res->json('settings.score_chats'))->toBeTrue();

    // Quien solo ve sus chats ve las cifras del negocio pero solo sus peores chats.
    $seen = $this->actingAs($agent)->getJson("{$this->api}/agent/quality?days=7")->assertOk();
    expect(array_column($seen->json('overview.worst'), 'score'))->toBe([1])->and($seen->json('can_manage'))->toBeFalse()
        ->and($seen->json('overview.previous_scored'))->toBe(0);
    $this->actingAs($agent)->getJson("{$this->api}/agent/quality?days=12")->assertStatus(422);
});

it('«Qué cambió esta semana» solo con cifras de los hechos; si la IA inventa, el texto sin IA', function () {
    foreach ([5, 4, 2] as $n) {
        cqScore($this, ['score' => $n, 'topic' => 'Cambio de talla']);
    }
    cqScore($this, ['score' => 4, 'topic' => 'Cambio de talla', 'scored_at' => now()->subDays(9)]);

    $this->ai->replyJson(['cambios' => 'La nota subió a 3,7 y «Cambio de talla» llegó a 3 chats: revisa lo que responde la IA sobre tallas.']);
    $res = $this->actingAs($this->owner)->getJson("{$this->api}/agent/quality/trends")->assertOk();
    expect($res->json('source'))->toBe('ai')->and($res->json('text'))->toContain('3,7');
    expect($this->ai->requests[0]['request']->feature)->toBe('conversation_trends')
        ->and($this->ai->requests[0]['request']->messages[0]['content'])->toContain('"chats_calificados": 3')->not->toContain('Laura');
    // Una vez al día: la segunda vez no llama a la IA.
    $this->actingAs($this->owner)->getJson("{$this->api}/agent/quality/trends")->assertOk();
    expect($this->ai->requests)->toHaveCount(1);

    Cache::flush();
    $this->ai->replyJson(['cambios' => 'La nota subió 45 % frente a la semana anterior.'])->replyJson(['cambios' => 'La nota subió 45 %.']);
    $res = $this->actingAs($this->owner)->getJson("{$this->api}/agent/quality/trends")->assertOk();
    expect($res->json('source'))->toBe('fallback')->and($res->json('text'))->toContain('3,7')->not->toContain('45');

    // Con pocos chats calificados no hay tendencia que contar (y no se gasta la IA).
    $other = $this->userWith2fa();
    $otherWs = $this->workspaceFor($other);
    $this->actingAs($other)->getJson("/api/w/{$otherWs->publicId()}/agent/quality/trends")->assertOk()->assertJsonPath('source', 'empty');
    expect($this->ai->requests)->toHaveCount(3);
});

it('la bandeja muestra la nota en el chat y filtra por «Nota baja» y por tema', function () {
    $low = cqChat($this);
    $flag = cqSay($this, $low, 'out', 'No sé, pregunte en la tienda', ai: true);
    cqScore($this, ['score' => 1, 'topic' => 'Cambio de talla', 'flagged_message_id' => $flag->id, 'reason' => 'No ayudó con la talla'], $low);
    $good = cqChat($this);
    cqSay($this, $good, 'in', 'Hola');
    $old = cqScore($this, ['score' => 1, 'topic' => 'Horario', 'latest' => false], $good);
    cqScore($this, ['score' => 5, 'topic' => 'Horario'], $good);
    $none = cqChat($this);
    cqSay($this, $none, 'in', 'Buenas');

    $list = $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations")->assertOk()->json('data');
    expect(collect($list)->pluck('quality_score', 'id')->all())->toEqual([$low->publicId() => 1, $good->publicId() => 5, $none->publicId() => null]);
    $lowOnly = $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations?quality=low")->assertOk()->json('data');
    expect(array_column($lowOnly, 'id'))->toBe([$low->publicId()]);
    $horario = ($this->in)(fn () => ConversationTopic::query()->where('name', 'Horario')->sole());
    $byTopic = $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations?topic={$horario->publicId()}")->assertOk()->json('data');
    expect(array_column($byTopic, 'id'))->toBe([$good->publicId()]);
    $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations?quality=high")->assertStatus(422);

    $detail = $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations/{$low->publicId()}")->assertOk()->json('quality');
    expect($detail)->toMatchArray(['score' => 1, 'reason' => 'No ayudó con la talla', 'low' => true, 'flagged_message_id' => $flag->publicId(), 'review_status' => 'pending'])
        ->and($detail['topic']['name'])->toBe('Cambio de talla');
    expect($this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations/{$none->publicId()}")->assertOk()->json('quality'))->toBeNull();
    expect($old->latest)->toBeFalse();
});

it('«Experiencia» lista los chats con nota baja y el mensaje donde se torció, y deja marcar qué se hizo', function () {
    $c = cqChat($this);
    $flag = cqSay($this, $c, 'out', 'Llámeme al 3001234567 o escriba a ventas@tienda.co', ai: true);
    $score = cqScore($this, ['score' => 2, 'topic' => 'Garantía', 'flagged_message_id' => $flag->id], $c);
    cqScore($this, ['score' => 5]);

    $agent = $this->userWith2fa();
    $this->ws->users()->attach($agent->id, ['role' => WorkspaceRole::Agent->value]);
    $this->actingAs($agent)->getJson("{$this->api}/agent/quality/review")->assertForbidden();
    $this->actingAs($agent)->postJson("{$this->api}/agent/quality/scores/{$score->publicId()}/review", ['action' => 'dismissed'])->assertForbidden();

    $res = $this->actingAs($this->owner)->getJson("{$this->api}/agent/quality/review")->assertOk();
    expect($res->json('counts.pending'))->toBe(1)->and($res->json('items'))->toHaveCount(1)
        ->and($res->json('items.0.id'))->toBe($score->publicId())->and($res->json('items.0.conversation.id'))->toBe($c->publicId())
        ->and($res->json('items.0.flagged.id'))->toBe($flag->publicId())
        ->and($res->json('items.0.flagged.text'))->not->toContain('3001234567')->not->toContain('ventas@tienda.co');

    $this->actingAs($this->owner)->postJson("{$this->api}/agent/quality/scores/{$score->publicId()}/review", ['action' => 'otra'])->assertStatus(422);
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/quality/scores/{$score->publicId()}/review", ['action' => 'test_case'])
        ->assertOk()->assertJsonPath('review_status', 'test_case');
    $this->actingAs($this->owner)->getJson("{$this->api}/agent/quality/review")->assertOk()->assertJsonPath('counts.pending', 0);
    expect(DB::table('audit_logs')->where('action', 'agent.experience_reviewed')->count())->toBe(1);

    // Otro negocio no la encuentra.
    $other = $this->userWith2fa();
    $otherWs = $this->workspaceFor($other);
    $this->actingAs($other)->postJson("/api/w/{$otherWs->publicId()}/agent/quality/scores/{$score->publicId()}/review", ['action' => 'dismissed'])->assertNotFound();
    $this->actingAs($other)->getJson("/api/w/{$otherWs->publicId()}/agent/quality/review")->assertOk()->assertJsonPath('items', []);
});

it('el correo del lunes trae los chats de la semana y lo que cambió', function () {
    Mail::fake();
    $this->ai->enabled = false;
    $this->travelTo(cqAt('10:00', '2026-11-25'));
    foreach ([5, 4, 2] as $n) {
        cqScore($this, ['score' => $n, 'topic' => 'Cambio de talla']);
    }
    $this->travelTo(cqAt('15:00'));

    $result = app(SendWeeklyReport::class)->handle($this->ws);
    expect($result['status'])->toBe('sent');
    $mail = null;
    Mail::assertQueued(WeeklyReportMail::class, function (WeeklyReportMail $m) use (&$mail) {
        $mail = $m;

        return true;
    });
    expect($mail->facts['conversations']['facts']['esta_semana']['chats_calificados'])->toBe(3)
        ->and($mail->facts['conversations']['source'])->toBe('fallback');
    expect($mail->render())->toContain('Tus chats esta semana')->toContain('nota promedio 3,7 de 5')->toContain('Cambio de talla')
        ->toContain('Qué cambió esta semana')->toContain('bandeja/agente?seccion=calidad');
});

it('al borrar a una persona se borran las notas de sus chats y los casos de prueba que salieron de ellos', function () {
    $c = cqChat($this);
    cqScore($this, ['score' => 2, 'reason' => 'Mal'], $c);
    $keep = cqScore($this, ['score' => 4]);
    ($this->in)(fn () => AgentTestCase::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Del chat', 'messages' => ['Hola'], 'criteria' => [['kind' => 'must', 'text' => 'Saludar']],
        'status' => 'active', 'origin' => 'chat', 'source_conversation_id' => $c->id]));
    ($this->in)(fn () => AgentTestCase::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Propio', 'messages' => ['Hola'], 'criteria' => [['kind' => 'must', 'text' => 'Saludar']],
        'status' => 'active', 'origin' => 'own']));

    $counts = ($this->in)(fn () => app(DeleteContactData::class)->handle($this->ws, Contact::query()->findOrFail($c->contact_id)));
    expect($counts['ai_conversation_scores'])->toBe(1)->and($counts['ai_agent_test_cases'])->toBe(1);
    expect(collect(cqScores($this))->pluck('id')->all())->toBe([$keep->id])
        ->and(($this->in)(fn () => AgentTestCase::query()->pluck('name')->all()))->toBe(['Propio']);

    // Retención: el motivo de las notas viejas se borra; la nota queda para las cifras.
    $old = cqScore($this, ['score' => 1, 'reason' => 'Viejo', 'scored_at' => now()->subDays(200)]);
    $this->artisan('igr:retention:purge')->assertSuccessful();
    $old = ($this->in)(fn () => ConversationScore::query()->findOrFail($old->id));
    expect($old->reason)->toBeNull()->and($old->score)->toBe(1);
});
