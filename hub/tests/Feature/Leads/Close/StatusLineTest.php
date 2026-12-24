<?php

require_once __DIR__.'/../LeadsHelpers.php';

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactField;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\Services\Leads\Brief\UpdateLeadBrief;
use App\Domain\Services\Leads\Close\LostReasons;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadPipeline;
use App\Domain\Services\Leads\Models\LeadSettings;
use App\Domain\Services\Leads\Models\LeadTask;
use App\Domain\Services\Leads\Support\Pipelines;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/*
 * En qué va cada quien, en una línea (0.92.0, docs/diseno/venta-en-el-chat.md §6): lo que la IA ya leía para la ficha dice también en qué quedó, sin otra
 * llamada. Se guarda el dato y la frase se escribe al mostrarla: «mañana», dicho ayer, hoy dice «hoy».
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-23 10:00:00', 'America/Bogota')); // un miércoles
    leadsSetUp($this);
    $this->ai = FakeAiGateway::install();
    FakeMessageDispatcher::install();
    Http::fake();
    $this->base = "/api/w/{$this->ws->publicId()}";
    $this->pipeline = leadsRun($this, fn () => Pipelines::default($this->ws->id));
    $this->wa = leadsRun($this, fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'WA',
        'status' => 'active', 'external_id' => '1001', 'is_default' => true]));
    $this->card = function (Lead $lead) {
        foreach ($this->actingAs($this->owner)->getJson("{$this->base}/leads/board")->assertOk()->json('columns') as $column) {
            foreach ($column['leads'] as $card) {
                if ($card['id'] === $lead->publicId()) {
                    return $card;
                }
            }
        }

        return null;
    };
    $this->text = fn (Lead $lead) => str_replace("\u{00A0}", ' ', (string) ($this->card)($lead)['status']['text']);
});

/**
 * Un chat con sus mensajes: [quién, texto, hace cuántos minutos].
 *
 * @param  list<array{0: 'in'|'out', 1: string, 2: int}>  $messages  del más viejo al más nuevo
 */
function statusChat($test, Lead $lead, array $messages): Conversation
{
    return leadsRun($test, function () use ($test, $lead, $messages) {
        $chat = Conversation::query()->firstOrCreate(['workspace_id' => $test->ws->id, 'contact_id' => $lead->contact_id, 'channel_account_id' => $test->wa->id], ['status' => 'open']);
        $waiting = null;
        foreach ($messages as [$who, $text, $ago]) {
            $at = CarbonImmutable::now()->subMinutes($ago);
            Message::query()->forceCreate(['workspace_id' => $test->ws->id, 'contact_id' => $lead->contact_id, 'channel_account_id' => $test->wa->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
                'provider_message_id' => 'wamid.'.Str::random(12), 'direction' => $who, 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'received', 'payload' => ['text' => $text],
                'conversation_id' => $chat->id, 'created_at' => $at]);
            $waiting = $who === 'in' ? ($waiting ?? $at) : null;
            $chat->forceFill([$who === 'in' ? 'last_inbound_at' : 'last_outbound_at' => $at, 'last_message_at' => $at, 'awaiting_since' => $waiting])->save();
        }

        return $chat;
    });
}

/** Lo que contesta la IA: la ficha y, desde la 0.92.0, en qué quedó, por qué no compró y los datos propios. */
function statusReply(array $next = [], array $lost = [], array $others = [], array $fields = []): array
{
    $campos = [];
    foreach (['necesidad', 'cantidad', 'ciudad', 'zona', 'para_cuando', 'presupuesto'] as $k) {
        $campos[$k] = ['valor' => $fields[$k][0] ?? '', 'frase' => $fields[$k][1] ?? ''];
    }

    return ['intencion_compra' => true, 'campos' => $campos, 'temperatura' => ['valor' => '', 'razon' => '', 'frase' => ''],
        'sigue' => $next + ['tipo' => '', 'que' => '', 'cuando' => '', 'frase' => ''], 'no_compra' => $lost + ['motivo' => '', 'frase' => ''],
        'otros' => array_map(fn (array $o) => ['valor' => $o[0], 'frase' => $o[1]], $others)];
}

function statusRead($test, Conversation $chat): Lead
{
    leadsRun($test, fn () => app(UpdateLeadBrief::class)->fromConversation($test->ws, $chat->fresh()));

    return leadsRun($test, fn () => Lead::query()->where('contact_id', $chat->contact_id)->firstOrFail());
}

it('la misma lectura que llena la ficha dice en qué quedó, con la frase y sin otra llamada a la IA', function () {
    $lead = leadsRow($this);
    $chat = statusChat($this, $lead, [['in', 'Me gustó el diseño', 9], ['out', 'Qué bueno. Mañana te mando los colores', 6], ['in', 'Dale, quedo pendiente de los colores', 5]]);
    $this->ai->replyJson(statusReply(['tipo' => 'negocio_manda', 'que' => 'los colores', 'cuando' => 'Mañana', 'frase' => 'Mañana te mando los colores']));
    $lead = statusRead($this, $chat);

    expect(collect($this->ai->requests)->pluck('request.feature')->all())->toBe(['lead_brief']);
    $status = ($this->card)($lead)['status'];
    expect($status)->toBe(['kind' => 'we_send', 'text' => 'Espera los colores para mañana', 'quote' => 'Mañana te mando los colores', 'tone' => null]);
    // Se guarda cifrado, y no cuenta como un movimiento del lead.
    expect((string) DB::table('leads')->where('id', $lead->id)->value('status_line'))->not->toContain('colores')
        ->and($lead->last_activity_at->toIso8601String())->toBe(leadsRun($this, fn () => $lead->fresh())->last_activity_at->toIso8601String())
        ->and(leadsActivities($this, $lead)->where('kind', 'brief'))->toHaveCount(0);

    // Al otro día dice «hoy», y si se pasó lo dice.
    $this->travel(1)->days();
    expect(($this->card)($lead)['status'])->toMatchArray(['text' => 'Espera los colores para hoy', 'tone' => 'today']);
    $this->travel(2)->days();
    expect(($this->card)($lead)['status'])->toMatchArray(['text' => 'Esperaba los colores para el jueves', 'tone' => 'cold']);
});

it('un mensaje nuevo del cliente deja vieja la lectura; lo que el negocio iba a mandar, también uno del negocio', function () {
    $lead = leadsRow($this);
    $chat = statusChat($this, $lead, [['in', '¿Me mandas el catálogo?', 5]]);
    $this->ai->replyJson(statusReply(['tipo' => 'negocio_manda', 'que' => 'el catálogo', 'frase' => 'Me mandas el catálogo']));
    $lead = statusRead($this, $chat);
    expect(($this->text)($lead))->toBe('Espera el catálogo que le ibas a mandar');

    statusChat($this, $lead, [['out', 'Aquí está', 1]]);
    expect(($this->card)($lead)['status'])->toBeNull();

    $other = leadsRow($this);
    $chat = statusChat($this, $other, [['in', 'Lo voy a consultar con mi socio', 5], ['out', 'Claro que sí', 4]]);
    $this->ai->replyJson(statusReply(['tipo' => 'consulta', 'que' => 'con mi socio', 'frase' => 'Lo voy a consultar con mi socio']));
    $other = statusRead($this, $chat);
    expect(($this->text)($other))->toBe('Lo va a consultar con su socio');
    statusChat($this, $other, [['in', '¿Y hacen descuento?', 0]]);
    expect(($this->card)($other)['status'])->toBeNull();
});

it('nada sin su frase en el chat: ni lo que nadie dijo ni una promesa del cliente en boca del negocio', function (array $next) {
    $lead = leadsRow($this);
    $chat = statusChat($this, $lead, [['in', 'Hola, quiero información', 5], ['out', 'Hola. ¿Te parece si pasas mañana?', 4]]);
    $this->ai->replyJson(statusReply($next));
    $lead = statusRead($this, $chat);
    expect($lead->status_line)->toBeNull();
})->with([
    'sin frase' => [['tipo' => 'negocio_manda', 'que' => 'los precios', 'frase' => '']],
    'frase inventada' => [['tipo' => 'paga', 'que' => '', 'frase' => 'te pago mañana']],
    'lo dijo el negocio' => [['tipo' => 'pasa', 'que' => '', 'cuando' => 'mañana', 'frase' => 'Te parece si pasas mañana']],
    'no se sabe qué' => [['tipo' => 'negocio_manda', 'que' => 'algo que no se dijo', 'frase' => 'quiero información']],
]);

it('dice lo que pidió el cliente con su día', function (array $next, string $said, string $expected) {
    $lead = leadsRow($this);
    $chat = statusChat($this, $lead, [['in', $said, 5]]);
    $this->ai->replyJson(statusReply($next + ['frase' => $said]));
    expect(($this->text)(statusRead($this, $chat)))->toBe($expected);
})->with([
    [['tipo' => 'hablar', 'cuando' => 'el lunes'], 'Háblame el lunes', 'Pidió hablar el lunes'],
    [['tipo' => 'hablar', 'cuando' => 'el lunes a las 3'], 'Llámame el lunes a las 3', 'Pidió hablar el lunes a las 3 p. m.'],
    [['tipo' => 'pasa', 'cuando' => 'mañana'], 'Paso mañana por allá', 'Va a pasar mañana'],
    [['tipo' => 'paga', 'cuando' => 'el 30'], 'Te pago el 30', 'Dijo que paga el 30 de diciembre'],
    [['tipo' => 'cliente_manda', 'que' => 'las medidas', 'cuando' => ''], 'Te mando las medidas', 'Quedó de mandar las medidas'],
    [['tipo' => 'piensa'], 'Déjame pensarlo', 'Lo está pensando'],
    [['tipo' => 'compara'], 'Estoy mirando otras opciones', 'Está comparando opciones'],
    [['tipo' => 'hablar', 'cuando' => 'la próxima semana'], 'Hablemos la próxima semana', 'Pidió hablar la próxima semana'],
    // Un día que no dijo no se inventa.
    [['tipo' => 'hablar', 'cuando' => 'el viernes'], 'Hablemos después', 'Pidió que hablen después'],
]);

it('sin la IA la línea la escribe el código, con lo más reciente', function () {
    $this->ai->enabled = false;
    $quiet = leadsRow($this);
    expect(($this->card)($quiet)['status'])->toBeNull();

    $silent = leadsRow($this);
    statusChat($this, $silent, [['in', 'Hola', 6000], ['out', 'Hola, ¿en qué te ayudo?', 5000]]);
    expect(($this->card)($silent)['status'])->toBe(['kind' => 'silence', 'text' => 'Le escribiste hace 4 días y no ha contestado', 'quote' => null, 'tone' => 'cold']);

    $waiting = leadsRow($this);
    statusChat($this, $waiting, [['out', 'Hola', 500], ['in', '¿Tienen turno?', 125]]);
    expect(($this->text)($waiting))->toBe('Te escribió hace 2 horas y falta contestarle');

    $quote = fn (Lead $lead, array $attrs) => leadsRun($this, function () use ($lead, $attrs) {
        $q = new SalesQuote(['workspace_id' => $this->ws->id, 'contact_id' => $lead->contact_id, 'lead_id' => $lead->id, 'currency' => 'COP', 'created_via' => 'lead']);
        $q->forceFill($attrs + ['number' => random_int(100, 9999), 'status' => 'sent', 'sent_at' => now()->subDays(4), 'total' => '350000'])->save();
    });
    $viewed = leadsRow($this);
    $quote($viewed, ['first_viewed_at' => now()->subDays(2), 'last_viewed_at' => now()->subDays(2), 'views' => 1]);
    expect(($this->text)($viewed))->toBe('Abrió la cotización hace 2 días');
    $unseen = leadsRow($this);
    $quote($unseen, []);
    expect(($this->text)($unseen))->toBe('No ha abierto la cotización que le mandaste hace 4 días');

    $cited = leadsRow($this);
    leadsRun($this, function () use ($cited) {
        $service = BookingService::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Valoración', 'slug' => 'valoracion', 'duration_min' => 60, 'buffer_min' => 0, 'price' => '80000',
            'location' => 'onsite', 'min_notice_hours' => 2, 'max_days_ahead' => 60, 'active' => true]);
        Appointment::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $cited->contact_id, 'service_id' => $service->id, 'status' => 'confirmed', 'starts_at' => now()->addDay()->setTime(20, 0),
            'ends_at' => now()->addDay()->setTime(21, 0), 'channel' => 'page', 'manage_token' => Str::random(40)]);
    });
    expect(($this->text)($cited))->toBe('Cita mañana a las 3 p. m.');

    // Uno ganado o perdido ya no va en nada.
    $won = leadsRow($this, ['stage' => 'won', 'won_at' => now()]);
    statusChat($this, $won, [['out', 'Hola', 5000]]);
    expect(($this->card)($won)['status'] ?? null)->toBeNull();
});

it('una promesa con su día pesa más que el silencio, y una cita más que todo', function () {
    $lead = leadsRow($this);
    $chat = statusChat($this, $lead, [['in', 'Te escribo el sábado', 3000], ['out', 'Perfecto', 2900]]);
    $this->ai->replyJson(statusReply(['tipo' => 'hablar', 'cuando' => 'el sábado', 'frase' => 'Te escribo el sábado']));
    $lead = statusRead($this, $chat);
    expect(($this->text)($lead))->toBe('Pidió hablar el sábado');
});

it('entre lo que se leyó, el silencio y lo que falta contestar, dice lo que sirve', function () {
    $read = function (Lead $lead, array $messages): Lead {
        $chat = statusChat($this, $lead, $messages);
        $this->ai->replyJson(statusReply(['tipo' => 'piensa', 'frase' => 'Déjame pensarlo']));

        return statusRead($this, $chat);
    };
    // «Dale, quedo atento» no borra que lo está pensando.
    $lead = $read(leadsRow($this), [['in', 'Déjame pensarlo', 4400]]);
    statusChat($this, $lead, [['out', 'Dale, quedo atento', 4390]]);
    expect(($this->card)($lead)['status'])->toMatchArray(['text' => 'Lo está pensando, desde hace 3 días', 'tone' => 'cold']);
    // Volver a escribirle otro día, sí.
    statusChat($this, $lead, [['out', '¿Qué decidiste?', 1500]]);
    expect(($this->text)($lead))->toBe('Le escribiste ayer y no ha contestado');
    // Preguntó algo después y nadie le contesta: eso va primero.
    $lead = $read(leadsRow($this), [['in', 'Déjame pensarlo', 600], ['out', 'Dale', 590], ['in', '¿Y hacen envíos?', 180]]);
    expect(($this->text)($lead))->toBe('Te escribió hace 3 horas y falta contestarle');
});

it('el próximo paso que se pide en una etapa ya viene escrito con lo que se leyó', function () {
    $this->actingAs($this->owner)->putJson("{$this->base}/leads/pipelines/{$this->pipeline->publicId()}/asks", ['stages' => ['proposal' => [['field' => 'next_step', 'must' => true]]]])->assertOk();
    $lead = leadsRow($this);
    $chat = statusChat($this, $lead, [['in', 'Te mando las medidas el lunes', 5]]);
    $this->ai->replyJson(statusReply(['tipo' => 'cliente_manda', 'que' => 'las medidas', 'cuando' => 'el lunes', 'frase' => 'Te mando las medidas el lunes']));
    $lead = statusRead($this, $chat);
    $field = $this->actingAs($this->owner)->postJson("{$this->base}/leads/{$lead->publicId()}/stage", ['stage' => 'proposal'])->assertStatus(422)->json('asks.fields.0');
    expect($field)->toMatchArray(['key' => 'next_step', 'type' => 'step', 'value' => 'Revisar si mandó las medidas', 'quote' => 'Te mando las medidas el lunes', 'from' => 'customer'])
        ->and(CarbonImmutable::parse($field['at'])->setTimezone('America/Bogota')->format('Y-m-d H:i'))->toBe('2026-12-28 09:00');
});

it('el motivo por el que no compró se propone con su frase; el silencio, también, y nunca se guarda solo', function () {
    leadsRun($this, fn () => LostReasons::for($this->ws->id)->switched(true)->save($this->ws->id));
    $lead = leadsRow($this);
    $chat = statusChat($this, $lead, [['out', 'Queda en 350.000', 9], ['in', 'Gracias, pero está muy caro para mí', 5]]);
    $this->ai->replyJson(statusReply([], ['motivo' => 'price', 'frase' => 'está muy caro para mí']));
    $lead = statusRead($this, $chat);
    expect(($this->card)($lead)['lost_hint'])->toBe(['key' => 'price', 'label' => 'Es caro', 'quote' => 'está muy caro para mí', 'from' => 'customer'])
        ->and($lead->lost_reason_key)->toBeNull()->and($lead->isOpen())->toBeTrue();

    // Una frase del negocio no es un motivo del cliente.
    $other = leadsRow($this);
    $chat = statusChat($this, $other, [['out', '¿Te pareció caro?', 9], ['in', 'No, para nada', 5]]);
    $this->ai->replyJson(statusReply([], ['motivo' => 'price', 'frase' => 'Te pareció caro']));
    expect(($this->card)(statusRead($this, $chat))['lost_hint'])->toBeNull();

    $silent = leadsRow($this);
    statusChat($this, $silent, [['in', 'Hola', 9000], ['out', '¿Seguimos?', 8000]]);
    expect(($this->card)($silent)['lost_hint'])->toBe(['key' => 'no_answer', 'label' => 'No volvió a contestar', 'quote' => null, 'from' => 'silence']);
});

it('la IA solo busca los campos propios que pide una etapa y que nadie ha llenado; los delicados, nunca', function () {
    $field = fn (array $attrs) => leadsRun($this, fn () => ContactField::query()->create($attrs + ['workspace_id' => $this->ws->id, 'type' => 'text', 'source' => 'manual', 'position' => 1]));
    $field(['key' => 'metros', 'label' => 'Metros', 'type' => 'number']);
    $field(['key' => 'alergias', 'label' => 'Alergias', 'is_sensitive' => true]);
    $field(['key' => 'otro', 'label' => 'Otro dato']);
    $this->actingAs($this->owner)->putJson("{$this->base}/leads/pipelines/{$this->pipeline->publicId()}/asks",
        ['stages' => ['proposal' => [['field' => 'custom.metros', 'must' => true], ['field' => 'custom.alergias', 'must' => false]]]])->assertOk();
    $lead = leadsRow($this);
    $chat = statusChat($this, $lead, [['in', 'Son 45 metros', 5]]);
    $this->ai->replyJson(statusReply(others: ['metros' => ['45', 'Son 45 metros']]));
    $lead = statusRead($this, $chat);

    $request = $this->ai->requests[0]['request'];
    expect($request->system)->toContain('metros = Metros (número)')->not->toContain('Alergias')->not->toContain('Otro dato')
        ->and(array_keys($request->outputSchema['properties']['otros']['properties']))->toBe(['metros']);
    $fields = collect($this->actingAs($this->owner)->postJson("{$this->base}/leads/{$lead->publicId()}/stage", ['stage' => 'proposal'])->assertStatus(422)->json('asks.fields'));
    expect($fields->firstWhere('key', 'custom.metros'))->toMatchArray(['value' => 45, 'quote' => 'Son 45 metros', 'from' => 'customer']);
    // Confirmado, queda en la persona y deja de proponerse.
    $this->postJson("{$this->base}/leads/{$lead->publicId()}/stage", ['stage' => 'proposal', 'fill' => ['custom' => ['metros' => 45]]])->assertOk();
    expect(leadsRun($this, fn () => Contact::query()->find($lead->contact_id))->getAttribute('custom_attributes')['metros'])->toBe(45)
        ->and(leadsRun($this, fn () => $lead->fresh())->proposals)->toBeNull();
});

it('un presupuesto dicho como un rango se guarda completo y no se vuelve el valor de la venta', function () {
    $this->actingAs($this->owner)->putJson("{$this->base}/leads/pipelines/{$this->pipeline->publicId()}/asks", ['stages' => ['proposal' => [['field' => 'value', 'must' => true]]]])->assertOk();
    $lead = leadsRow($this);
    $chat = statusChat($this, $lead, [['in', 'Tengo entre 2 y 3 palos para eso', 5]]);
    $this->ai->replyJson(statusReply(fields: ['presupuesto' => ['3 palos', 'entre 2 y 3 palos']]));
    $lead = statusRead($this, $chat);
    expect($lead->brief['budget']['value'])->toBe('entre 2 y 3 palos');
    $field = $this->actingAs($this->owner)->postJson("{$this->base}/leads/{$lead->publicId()}/stage", ['stage' => 'proposal'])->assertStatus(422)->json('asks.fields.0');
    expect($field)->toMatchArray(['key' => 'value', 'value' => null, 'quote' => 'entre 2 y 3 palos']);
});

it('leer un chat no le crea un embudo a un negocio que todavía no lo usa', function () {
    $lead = leadsRow($this);
    $chat = statusChat($this, $lead, [['in', 'Hola, buenas tardes', 5]]);
    leadsRun($this, function () use ($lead) {
        $lead->delete();
        LeadPipeline::query()->delete();
    });
    $this->ai->replyJson(['intencion_compra' => false] + statusReply());
    leadsRun($this, fn () => app(UpdateLeadBrief::class)->fromConversation($this->ws, $chat->fresh()));

    expect($this->ai->requests)->toHaveCount(1)->and(leadsRun($this, fn () => LeadPipeline::query()->count()))->toBe(0);
});

it('si la IA falla se queda lo que había, y apagada no se llama', function () {
    $lead = leadsRow($this);
    $chat = statusChat($this, $lead, [['in', 'Háblame el lunes', 5]]);
    $this->ai->replyJson(statusReply(['tipo' => 'hablar', 'cuando' => 'el lunes', 'frase' => 'Háblame el lunes']));
    statusRead($this, $chat);
    $this->ai->failWith('budget');
    $lead = statusRead($this, $chat);
    expect(($this->text)($lead))->toBe('Pidió hablar el lunes');

    leadsRun($this, fn () => LeadSettings::query()->updateOrCreate(['workspace_id' => $this->ws->id], ['ai_brief' => false]));
    $before = count($this->ai->requests);
    statusRead($this, $chat);
    expect(count($this->ai->requests))->toBe($before);
});

it('un lead abierto y quieto sin nada pendiente se ve en el tablero, solo donde se trabaja con tareas', function () {
    $quiet = leadsRow($this, ['last_activity_at' => now()->subDays(2), 'created_at' => now()->subDays(4)]);
    expect(($this->card)($quiet)['idle'])->toBeFalse(); // aquí nadie usa tareas ni próximos pasos

    $busy = leadsRow($this, ['last_activity_at' => now()->subDays(2), 'created_at' => now()->subDays(4)]);
    leadsRun($this, fn () => LeadTask::query()->create(['workspace_id' => $this->ws->id, 'lead_id' => $busy->id, 'contact_id' => $busy->contact_id, 'kind' => 'call', 'title' => 'Llamar',
        'due_at' => now()->addDay(), 'status' => 'open', 'source' => 'user']));
    $new = leadsRow($this);
    $step = leadsRow($this, ['last_activity_at' => now()->subDays(2), 'next_step' => 'Mandar las fotos', 'created_at' => now()->subDays(4)]);
    $asked = leadsRow($this, ['last_activity_at' => now()->subDays(2), 'created_at' => now()->subDays(4)]);
    statusChat($this, $asked, [['in', '¿Siguen ahí?', 2000]]);
    expect(($this->card)($quiet)['idle'])->toBeTrue()->and(($this->card)($busy)['idle'])->toBeFalse()->and(($this->card)($new)['idle'])->toBeFalse()
        ->and(($this->card)($step)['idle'])->toBeFalse()->and(($this->card)($asked)['idle'])->toBeFalse();

    // Y se pueden ver solo esos.
    $ids = collect($this->actingAs($this->owner)->getJson("{$this->base}/leads?idle=1")->assertOk()->json('data'))->pluck('id')->all();
    expect($ids)->toBe([$quiet->publicId()]);
});

it('la tarjeta dice la tarea o la llamada que sigue, la que toca primero', function () {
    $lead = leadsRow($this);
    expect(($this->card)($lead)['task'])->toBeNull();
    $due = CarbonImmutable::now()->addDay()->startOfSecond();
    leadsRun($this, function () use ($lead, $due) {
        foreach ([['Mandar las fotos', $due->addDays(3), 'open'], ['Volver a llamar', $due, 'open'], ['Llamar', now()->subDay(), 'done']] as [$title, $at, $status]) {
            LeadTask::query()->create(['workspace_id' => $this->ws->id, 'lead_id' => $lead->id, 'contact_id' => $lead->contact_id, 'kind' => 'call', 'title' => $title, 'due_at' => $at, 'status' => $status, 'source' => 'user']);
        }
    });
    expect(($this->card)($lead)['task'])->toBe(['title' => 'Volver a llamar', 'due_at' => $due->toIso8601String()]);
});

it('con muchas tarjetas hace las mismas consultas que con pocas', function () {
    $count = function (): int {
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->actingAs($this->owner)->getJson("{$this->base}/leads/board")->assertOk();

        return count(DB::getQueryLog());
    };
    foreach (range(1, 2) as $i) {
        statusChat($this, leadsRow($this), [['in', 'Hola', 5000], ['out', 'Hola', 4000]]);
    }
    $few = $count();
    foreach (range(1, 15) as $i) {
        statusChat($this, leadsRow($this), [['in', 'Hola', 5000], ['out', 'Hola', 4000]]);
    }
    expect($count())->toBeLessThanOrEqual($few + 1);
});
