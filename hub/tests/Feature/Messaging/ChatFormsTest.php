<?php

use App\Domain\Billing\Contracts\Entitlements;
use App\Domain\Bookings\Chat\ChatBookingIds;
use App\Domain\Bookings\Jobs\SyncAppointmentCalendar;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Messaging\Channels\DriverRegistry;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Forms\Listeners\ApplyChatFormReply;
use App\Domain\Messaging\Forms\Models\ChatFormSend;
use App\Domain\Messaging\Forms\Models\WaForm;
use App\Domain\Messaging\Forms\Support\FlowJson;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Messaging\Support\WhatsAppInteractive;
use App\Domain\Payments\Models\PaymentAccount;
use App\Domain\Quotes\Models\Quote;
use App\Domain\Services\Leads\Jobs\ExtractLeadBrief;
use App\Domain\Services\Leads\Jobs\QualifyLeadWithAi;
use App\Domain\Services\Leads\Jobs\RescoreLeadHistory;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Templates\Contracts\TemplateRenderer;
use App\Domain\Templates\Models\Template;
use App\Domain\Templates\Rendering\LiquidTemplateRenderer;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

require_once __DIR__.'/../Bookings/BookingFixtures.php';
require_once __DIR__.'/../Quotes/QuoteFixtures.php';

/*
 * Formularios de WhatsApp en el chat (0.52.0, modulos.md M11): desde la bandeja se manda un formulario de agendar, de
 * cotizar o de calificar; se publica en Meta una sola vez por huella, sale como mensaje de servicio con el `flow_token`
 * del envío y la respuesta (`nfm_reply`) agenda con la agenda de siempre, cotiza al instante o guarda las respuestas en
 * el lead. De punta a punta: la API de la bandeja, el despachador real, la Cloud API simulada y el webhook firmado.
 */
uses(MessagingFixtures::class);

beforeEach(function () {
    $this->setUpMessaging();
    // Sábado 21 de noviembre de 2026, 9:30 p. m. en Bogotá: los horarios libres empiezan el lunes 23.
    $this->travelTo(CarbonImmutable::parse('2026-11-21 21:30:00', 'America/Bogota'));
    [$this->site] = $this->connectedSite($this->ws);
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    Queue::fake([SyncAppointmentCalendar::class, ExtractLeadBrief::class, QualifyLeadWithAi::class, RescoreLeadHistory::class]);
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    $this->graph = [];
    $this->flows = [];
    $this->other = [];
    $this->flowReply = null;
    Http::fake(['graph.test/*' => function (HttpRequest $request) {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        $body = json_decode($request->body(), true) ?: [];
        if (str_ends_with($path, '/2222/flows')) {
            $this->flows[] = ['body' => $body, 'auth' => $request->header('Authorization')[0] ?? null];

            return $this->flowReply ?? Http::response(['id' => (string) (998 + count($this->flows)), 'success' => true]);
        }
        if (str_ends_with($path, '/messages')) {
            $this->graph[] = $body;

            return Http::response(['messages' => [['id' => 'wamid.OUT'.Str::random(8)]]]);
        }
        $this->other[] = $request->method().' '.$path;

        return Http::response(['success' => true]);
    }]);
    $this->service = bookingService($this->ws);
    bookingHours($this->ws); // lunes a viernes de 9:00 a 12:00
    $this->chat = cfmChat($this, $this->wa);
    $this->api = "/api/w/{$this->ws->publicId()}/inbox/conversations/{$this->chat->publicId()}/forms";
});

/** Un chat con la ventana de 24 h abierta (la persona escribió hace 4 horas). */
function cfmChat($test, ChannelAccount $account, ?CarbonImmutable $lastInbound = null): Conversation
{
    $at = $lastInbound ?? now()->subHours(4)->toImmutable();

    return app(CurrentWorkspace::class)->run($test->ws, fn () => Conversation::query()->create([
        'workspace_id' => $test->ws->id, 'contact_id' => $test->contact->id, 'channel_account_id' => $account->id,
        'status' => 'open', 'ai_mode' => 'off', 'last_inbound_at' => $at, 'window_expires_at' => $at->addDay(),
    ]));
}

/** La respuesta de un formulario (`nfm_reply`) por el webhook firmado de Meta. */
function cfmReply($test, string $token, array $answers, string $from = '573001234567')
{
    $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [['field' => 'messages', 'value' => [
        'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '1111'],
        'contacts' => [['wa_id' => $from, 'profile' => ['name' => 'Ana']]],
        'messages' => [['from' => $from, 'id' => 'wamid.IN'.Str::random(10), 'timestamp' => (string) now()->getTimestamp(), 'type' => 'interactive',
            'interactive' => ['type' => 'nfm_reply', 'nfm_reply' => ['name' => 'flow', 'body' => 'Sent',
                'response_json' => json_encode(['flow_token' => $token] + $answers)]]]],
    ]]]]]]);

    return $test->call('POST', '/webhooks/meta', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', (string) $body, 'meta-app-secret'),
    ], $body)->assertOk();
}

/** Lo último que salió por la Cloud API. */
function cfmLastOut($test): array
{
    return end($test->graph) ?: [];
}

function cfmSend($test, string $kind, string $sourceId, ?string $clientId = null)
{
    return $test->actingAs($test->owner)->postJson($test->api, array_filter(['kind' => $kind, 'source_id' => $sourceId, 'client_id' => $clientId]));
}

/** Un juego de preguntas para calificar, por la misma API de Leads. */
function cfmQualificationSet($test): string
{
    return $test->actingAs($test->owner)->postJson("/api/w/{$test->ws->publicId()}/leads/qualification", [
        'name' => 'Pintura de fachadas',
        'services' => ['pintura'],
        'questions' => [
            ['key' => 'tipo', 'text' => '¿Es para tu casa o para una empresa?', 'type' => 'choice', 'required' => true, 'options' => [
                ['key' => 'casa', 'label' => 'Casa', 'points' => 10], ['key' => 'empresa', 'label' => 'Empresa', 'points' => 30],
            ]],
            ['key' => 'metros', 'text' => '¿Cuántos m²?', 'type' => 'number', 'required' => true, 'min' => 20, 'points' => 20],
            ['key' => 'pronto', 'text' => '¿Lo necesitas este mes?', 'type' => 'yes_no', 'required' => false, 'options' => [['key' => 'yes', 'points' => 15]]],
        ],
        'routing' => ['default' => ['action' => 'agent']],
    ])->assertCreated()->json('id');
}

it('manda el formulario de agendar, lo publica una sola vez en Meta y la respuesta agenda la cita con la agenda de siempre', function () {
    $options = $this->actingAs($this->owner)->getJson($this->api)->assertOk()->json('data');
    expect($options['blocked'])->toBeNull()
        ->and($options['kinds'][0])->toBe(['kind' => 'booking', 'reason' => null, 'sources' => [['id' => $this->service->publicId(), 'name' => 'Valoración inicial']]])
        ->and($options['kinds'][1])->toBe(['kind' => 'quote', 'reason' => 'empty', 'sources' => []])
        ->and($options['kinds'][2])->toBe(['kind' => 'qualify', 'reason' => 'empty', 'sources' => []]);

    $sent = cfmSend($this, 'booking', $this->service->publicId())->assertOk()->json('data');
    expect($sent['status'])->toBe('queued')->and($sent['send_id'])->toStartWith('cfs_')->and($sent['message_id'])->toStartWith('msg_');

    // Publicado en la cuenta de WhatsApp Business con el token en la cabecera y la categoría de citas.
    expect($this->flows)->toHaveCount(1)
        ->and($this->flows[0]['auth'])->toBe('Bearer EAAB-token-de-prueba')
        ->and($this->flows[0]['body']['publish'])->toBeTrue()
        ->and($this->flows[0]['body']['categories'])->toBe(['APPOINTMENT_BOOKING'])
        ->and($this->flows[0]['body']['name'])->toStartWith('igr_booking_num_');
    $json = json_decode($this->flows[0]['body']['flow_json'], true);
    expect($json['version'])->toBe('7.3')->and($json['screens'][0]['id'])->toBe(FlowJson::SCREEN)->and($json['screens'][0]['terminal'])->toBeTrue();
    $form = ($this->in)(fn () => WaForm::query()->sole());
    expect($form->status)->toBe(WaForm::PUBLISHED)->and($form->meta_flow_id)->toBe('999')->and($form->kind)->toBe('booking');

    // Sale como formulario de servicio con el envío como flow_token y los horarios del lunes como datos.
    $out = cfmLastOut($this);
    $params = $out['interactive']['action']['parameters'];
    expect($out['type'])->toBe('interactive')->and($out['interactive']['type'])->toBe('flow')
        ->and($out['interactive']['body']['text'])->toBe('Elige el día y la hora para Valoración inicial.')
        ->and($params['flow_id'])->toBe('999')->and($params['flow_token'])->toBe($sent['send_id'])
        ->and($params['flow_cta'])->toBe('Agendar')->and($params['flow_action'])->toBe('navigate')
        ->and($params['flow_action_payload']['screen'])->toBe('FORM')
        ->and($params['flow_action_payload']['data']['service'])->toBe('Valoración inicial');
    $slots = $params['flow_action_payload']['data']['slots'];
    expect(count($slots))->toBeGreaterThan(3)
        ->and(collect($slots)->every(fn ($s) => ctype_digit($s['id']) && mb_strlen($s['title']) <= FlowJson::OPTION_TITLE))->toBeTrue();
    $message = ($this->in)(fn () => Message::query()->where('direction', 'out')->sole());
    expect($message->kind->value)->toBe('service')->and($message->conversation_id)->toBe($this->chat->id)
        ->and($message->payload['interactive']['type'])->toBe('flow')
        ->and($message->payload['text'])->toContain('Elige el día y la hora')->toContain('📋 Agendar');
    $event = ($this->in)(fn () => ConversationEvent::query()->where('kind', 'chat_form')->sole());
    expect($event->data)->toMatchArray(['kind' => 'booking', 'status' => 'sent', 'name' => 'Valoración inicial', 'send' => $sent['send_id']]);

    // Un segundo envío reutiliza el formulario publicado.
    $second = cfmSend($this, 'booking', $this->service->publicId())->assertOk()->json('data');
    expect($this->flows)->toHaveCount(1)->and($second['send_id'])->not->toBe($sent['send_id'])
        ->and(($this->in)(fn () => ChatFormSend::query()->count()))->toBe(2);

    // La persona elige el lunes a las 10:00: el resumen queda en el chat y la cita en la agenda.
    $monday10 = collect($slots)->first(fn ($s) => CarbonImmutable::createFromTimestamp((int) $s['id'])->setTimezone('America/Bogota')->format('Y-m-d H:i') === '2026-11-23 10:00');
    expect($monday10)->not->toBeNull();
    cfmReply($this, $sent['send_id'], ['slot' => $monday10['id'], 'note' => 'Llego en bicicleta']);

    $inbound = ($this->in)(fn () => Message::query()->where('direction', 'in')->sole());
    expect($inbound->payload['text'])->toContain('📋 Quiero agendar Valoración inicial')->toContain('Comentarios: Llego en bicicleta')
        ->and($inbound->payload['button_payload'])->toStartWith(ChatBookingIds::PREFIX)
        ->and($inbound->payload['form'])->toMatchArray(['send' => $sent['send_id'], 'kind' => 'booking']);
    $appointment = ($this->in)(fn () => Appointment::query()->sole());
    expect(CarbonImmutable::instance($appointment->starts_at)->setTimezone('America/Bogota')->format('Y-m-d H:i'))->toBe('2026-11-23 10:00')
        ->and($appointment->status)->toBe('booked')->and($appointment->contact_id)->toBe($this->contact->id);
    expect(cfmLastOut($this)['text']['body'])->toContain('¡Listo! Tu cita quedó agendada.');
    $record = ($this->in)(fn () => ChatFormSend::query()->where('kind', 'booking')->orderBy('created_at')->first());
    expect($record->status)->toBe(ChatFormSend::ANSWERED)->and($record->result)->toBe(['outcome' => 'booking'])->and($record->answered_at)->not->toBeNull();
    $answered = ($this->in)(fn () => ConversationEvent::query()->where('kind', 'chat_form')->where('actor', 'contact')->sole());
    expect($answered->data)->toMatchArray(['kind' => 'booking', 'status' => 'answered', 'outcome' => 'booking']);
});

it('un horario que no se le mostró no agenda nada', function () {
    $sent = cfmSend($this, 'booking', $this->service->publicId())->assertOk()->json('data');
    cfmReply($this, $sent['send_id'], ['slot' => (string) now()->addDays(40)->getTimestamp()]);

    $inbound = ($this->in)(fn () => Message::query()->where('direction', 'in')->sole());
    expect($inbound->payload)->not->toHaveKey('button_payload')
        ->and(($this->in)(fn () => Appointment::query()->count()))->toBe(0);
});

it('cotiza al instante con las respuestas del formulario, sin repetir la cotización', function () {
    $leads = quoteFakeLeads();
    $calc = quoteCalculator($this->ws);
    $options = $this->actingAs($this->owner)->getJson($this->api)->assertOk()->json('data.kinds.1');
    expect($options)->toBe(['kind' => 'quote', 'reason' => null, 'sources' => [['id' => $calc->publicId(), 'name' => 'Pintura de interiores']]]);

    $sent = cfmSend($this, 'quote', $calc->publicId())->assertOk()->json('data');
    expect($this->flows[0]['body']['categories'])->toBe(['LEAD_GENERATION']);
    $children = json_decode($this->flows[0]['body']['flow_json'], true)['screens'][0]['layout']['children'];
    $byName = collect($children)->filter(fn ($c) => isset($c['name']))->keyBy('name');
    expect($byName['f0']['type'])->toBe('TextInput')->and($byName['f0']['input-type'])->toBe('number')->and($byName['f0']['label'])->toBe('Área a pintar (m²)')
        ->and($byName['f1']['type'])->toBe('RadioButtonsGroup')->and(array_column($byName['f1']['data-source'], 'id'))->toBe(['vinilo', 'esmalte'])
        ->and($byName['f2']['type'])->toBe('CheckboxGroup')
        ->and(collect($children)->last()['type'])->toBe('Footer');
    expect(collect($children)->every(fn ($c) => ! isset($c['label']) || mb_strlen($c['label']) <= FlowJson::CHOICE_LABEL))->toBeTrue();
    expect(cfmLastOut($this)['interactive']['action']['parameters']['flow_cta'])->toBe('Cotizar')
        ->and(cfmLastOut($this)['interactive']['action']['parameters'])->not->toHaveKey('flow_action_payload.data');

    cfmReply($this, $sent['send_id'], ['f0' => '40', 'f1' => 'esmalte', 'f2' => ['techo']]);

    $quote = ($this->in)(fn () => Quote::query()->sole());
    expect($quote->contact_id)->toBe($this->contact->id)->and($quote->calculator_id)->toBe($calc->id)
        ->and($quote->answers)->toMatchArray(['area' => 40, 'tipo' => 'esmalte'])
        ->and($leads->captured)->toHaveCount(1)
        ->and($leads->captured[0]->source)->toMatchArray(['channel' => 'whatsapp', 'via' => 'whatsapp_form']);
    $reply = cfmLastOut($this)['text']['body'];
    expect($reply)->toContain('Tu cotización de Pintura de interiores: entre $')->toContain('Es un estimado')->toContain('Incluye materiales.')
        ->and($reply)->not->toContain('Margen'); // las notas internas nunca salen
    $inbound = ($this->in)(fn () => Message::query()->where('direction', 'in')->sole());
    expect($inbound->payload['text'])->toContain('📋 Pintura de interiores')->toContain('• Tipo de pintura: Esmalte')->toContain('• Extras: Techo');
    $auto = ($this->in)(fn () => Message::query()->where('direction', 'out')->where('idempotency_key', ApplyChatFormReply::KEY_PREFIX.$inbound->id)->sole());
    expect($auto->conversation_id)->toBe($this->chat->id);
    $record = ($this->in)(fn () => ChatFormSend::query()->sole());
    expect($record->status)->toBe(ChatFormSend::ANSWERED)->and($record->result)->toMatchArray(['outcome' => 'quoted', 'quote' => $quote->publicId()]);

    // Llenarlo otra vez igual en 24 h no crea otra cotización.
    cfmReply($this, $sent['send_id'], ['f0' => '40', 'f1' => 'esmalte', 'f2' => ['techo']]);
    expect(($this->in)(fn () => Quote::query()->count()))->toBe(1)->and($leads->captured)->toHaveCount(1);
});

it('una respuesta que no sirve para calcular pide ayuda al equipo en lugar de inventar un precio', function () {
    quoteFakeLeads();
    $calc = quoteCalculator($this->ws);
    $sent = cfmSend($this, 'quote', $calc->publicId())->assertOk()->json('data');
    cfmReply($this, $sent['send_id'], ['f0' => 'muchos', 'f1' => 'vinilo']);

    expect(($this->in)(fn () => Quote::query()->count()))->toBe(0)
        ->and(cfmLastOut($this)['text']['body'])->toContain('Faltó un dato para calcular tu precio')
        ->and(($this->in)(fn () => ChatFormSend::query()->sole())->result)->toBe(['outcome' => 'invalid']);
});

it('las respuestas para calificar quedan en el lead, marcadas como del formulario', function () {
    $setId = cfmQualificationSet($this);
    $sent = cfmSend($this, 'qualify', $setId)->assertOk()->json('data');

    $children = json_decode($this->flows[0]['body']['flow_json'], true)['screens'][0]['layout']['children'];
    // La pregunta larga va completa en un texto y el campo lleva una etiqueta corta.
    expect($children[0])->toBe(['type' => 'TextBody', 'text' => '¿Es para tu casa o para una empresa?'])
        ->and($children[1]['label'])->toBe('Elige una opción')
        ->and(collect($children)->firstWhere('name', 'f2')['data-source'])->toBe([['id' => 'yes', 'title' => 'Sí'], ['id' => 'no', 'title' => 'No']]);

    cfmReply($this, $sent['send_id'], ['f0' => 'empresa', 'f1' => '120', 'f2' => 'yes']);

    $lead = ($this->in)(fn () => Lead::query()->where('contact_id', $this->contact->id)->sole());
    $answers = $lead->qualification['answers'];
    expect($answers['tipo']['by'])->toBe('form')->and($answers['metros']['by'])->toBe('form')->and($answers['pronto']['by'])->toBe('form')
        ->and($lead->origin)->toBe('whatsapp');
    expect(cfmLastOut($this)['text']['body'])->toBe('¡Gracias! Ya tenemos tus respuestas. Te escribimos en breve.')
        ->and(($this->in)(fn () => ChatFormSend::query()->sole())->result)->toMatchArray(['outcome' => 'qualified', 'lead' => $lead->publicId()]);
    $inbound = ($this->in)(fn () => Message::query()->where('direction', 'in')->sole());
    expect($inbound->payload['text'])->toContain('Empresa')->toContain('120');
});

it('con la ventana cerrada, por un número no oficial o sin el plan no se manda', function () {
    // Ventana cerrada: la persona escribió hace dos días.
    ($this->in)(fn () => $this->chat->forceFill(['last_inbound_at' => now()->subDays(2), 'window_expires_at' => now()->subDay()])->save());
    expect($this->actingAs($this->owner)->getJson($this->api)->json('data.blocked'))->toBe('window');
    cfmSend($this, 'booking', $this->service->publicId())->assertStatus(422)->assertJsonPath('reason', 'window');

    // Un número de Imagina Whats no tiene formularios.
    $iw = ($this->in)(fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'imagina_whats',
        'display_name' => 'Imagina Whats', 'status' => 'active', 'external_id' => '77', 'config' => ['api_key' => 'k']]));
    $other = ($this->in)(fn () => Conversation::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel_account_id' => $iw->id,
        'status' => 'open', 'ai_mode' => 'off', 'last_inbound_at' => now(), 'window_expires_at' => now()->addDay()]));
    $url = "/api/w/{$this->ws->publicId()}/inbox/conversations/{$other->publicId()}/forms";
    expect($this->actingAs($this->owner)->getJson($url)->json('data.blocked'))->toBe('channel');
    $this->actingAs($this->owner)->postJson($url, ['kind' => 'booking', 'source_id' => $this->service->publicId()])->assertStatus(422)->assertJsonPath('reason', 'channel');

    // Un plan sin la agenda.
    ($this->in)(fn () => $this->chat->forceFill(['last_inbound_at' => now(), 'window_expires_at' => now()->addDay()])->save());
    app()->instance(Entitlements::class, new class implements Entitlements
    {
        public function allows(Workspace $workspace, string $module): bool
        {
            return $module !== 'bookings';
        }

        public function limit(Workspace $workspace, string $key): ?int
        {
            return null;
        }

        public function planFor(Workspace $workspace): ?string
        {
            return 'servicios';
        }
    });
    expect($this->actingAs($this->owner)->getJson($this->api)->json('data.kinds.0'))->toBe(['kind' => 'booking', 'reason' => 'plan', 'sources' => []]);
    cfmSend($this, 'booking', $this->service->publicId())->assertStatus(422)->assertJsonPath('reason', 'plan');

    expect($this->flows)->toBe([])->and($this->graph)->toBe([])
        ->and(($this->in)(fn () => ChatFormSend::query()->count()))->toBe(0);
});

it('si Meta no acepta el formulario lo dice, borra el borrador y no manda nada', function () {
    $this->flowReply = Http::response(['id' => '555', 'success' => false, 'validation_errors' => [['error' => 'INVALID_PROPERTY', 'message' => 'El componente no es válido.']]]);

    cfmSend($this, 'booking', $this->service->publicId())->assertStatus(422)
        ->assertJsonPath('reason', 'meta')
        ->assertJsonPath('message', 'Meta no aceptó el formulario: El componente no es válido.');

    expect($this->other)->toContain('DELETE /'.config('igr-messaging.meta.graph_version').'/555')
        ->and($this->graph)->toBe([])
        ->and(($this->in)(fn () => ChatFormSend::query()->count()))->toBe(0);
    $failed = ($this->in)(fn () => WaForm::query()->sole());
    expect($failed->status)->toBe(WaForm::FAILED)->and($failed->last_error)->toContain('El componente no es válido.');

    // Con Meta de vuelta, se publica.
    $this->flowReply = null;
    cfmSend($this, 'booking', $this->service->publicId())->assertOk();
    expect(($this->in)(fn () => WaForm::query()->where('status', WaForm::PUBLISHED)->count()))->toBe(1);
});

it('si el servicio cambia se publica un formulario nuevo y el viejo se retira', function () {
    cfmSend($this, 'booking', $this->service->publicId())->assertOk();
    // Agendar es uno por número: el servicio va como dato, así otro servicio usa el mismo formulario.
    $other = bookingService($this->ws, ['name' => 'Control', 'slug' => 'control']);
    cfmSend($this, 'booking', $other->publicId())->assertOk();
    expect($this->flows)->toHaveCount(1);

    // Un cotizador que cambia sus preguntas sí cambia el formulario.
    quoteFakeLeads();
    $calc = quoteCalculator($this->ws);
    cfmSend($this, 'quote', $calc->publicId())->assertOk();
    ($this->in)(fn () => $calc->forceFill(['name' => 'Pintura de casas'])->save());
    cfmSend($this, 'quote', $calc->publicId())->assertOk();
    expect($this->flows)->toHaveCount(3);
    $retired = ($this->in)(fn () => WaForm::query()->where('kind', 'quote')->where('status', WaForm::RETIRED)->sole());
    $live = ($this->in)(fn () => WaForm::query()->where('kind', 'quote')->where('status', WaForm::PUBLISHED)->sole());
    expect($live->meta_flow_id)->not->toBe($retired->meta_flow_id)
        ->and($this->other)->toContain('POST /'.config('igr-messaging.meta.graph_version').'/'.$retired->meta_flow_id.'/deprecate');
});

it('un formulario de otra persona o de otro chat no se aplica', function () {
    quoteFakeLeads();
    $calc = quoteCalculator($this->ws);
    $sent = cfmSend($this, 'quote', $calc->publicId())->assertOk()->json('data');
    // Otro número responde con el mismo token: se guarda el mensaje, pero no cotiza.
    cfmReply($this, $sent['send_id'], ['f0' => '40', 'f1' => 'vinilo'], '573009998877');

    expect(($this->in)(fn () => Quote::query()->count()))->toBe(0)
        ->and(($this->in)(fn () => ChatFormSend::query()->sole())->status)->toBe(ChatFormSend::SENT);
    $inbound = ($this->in)(fn () => Message::query()->where('direction', 'in')->sole());
    expect($inbound->payload['text'])->toBe('📋 Formulario enviado')->and($inbound->payload)->not->toHaveKey('form');
});

it('el carrusel manda hasta 10 productos con foto en un solo mensaje, con los enlaces rastreados', function () {
    Http::fake(['tienda.co/wp-json/*' => Http::response(['ok' => true, 'data' => ['products' => array_map(fn (int $i) => [
        'id' => (string) $i, 'name' => 'Producto '.$i, 'price' => '50000', 'regular_price' => '50000', 'sale_price' => '', 'stock_status' => 'instock',
        'url' => 'https://tienda.co/p/'.$i, 'image' => 'https://tienda.co/img/'.$i.'.jpg', 'variations' => [],
    ], range(1, 4))]])]);
    $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/inbox/conversations/{$this->chat->publicId()}/messages",
        ['type' => 'products', 'product_ids' => ['1', '2', '3', '4'], 'client_id' => (string) Str::uuid()])
        ->assertCreated()->assertJsonPath('sent', 1);

    expect($this->graph)->toHaveCount(1);
    $out = $this->graph[0];
    expect($out['type'])->toBe('interactive')->and($out['interactive']['type'])->toBe('carousel')
        ->and($out['interactive']['action']['cards'])->toHaveCount(4);
    $card = $out['interactive']['action']['cards'][0];
    expect($card['header']['image']['link'])->toBe('https://tienda.co/img/1.jpg')
        ->and($card['body']['text'])->toContain('Producto 1')->toContain('$50.000')
        ->and($card['action']['parameters']['url'])->toStartWith('https://go.test/c/')
        ->and($card['action']['parameters']['display_text'])->toBe('Ver producto');
    $message = ($this->in)(fn () => Message::query()->where('direction', 'out')->sole());
    expect($message->payload['text'])->toContain('Producto 4');

    // Más de 10 no se puede.
    $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/inbox/conversations/{$this->chat->publicId()}/messages",
        ['type' => 'products', 'product_ids' => array_map('strval', range(1, 11)), 'client_id' => (string) Str::uuid()])->assertStatus(422);
});

it('solo el número oficial tiene formularios y carrusel; por otro proveedor sale el texto', function () {
    $drivers = app(DriverRegistry::class);
    $iw = ($this->in)(fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'imagina_whats',
        'display_name' => 'Imagina Whats', 'status' => 'active', 'external_id' => '77', 'config' => ['api_key' => 'k']]));
    expect($drivers->capabilitiesOf($this->wa)->forms)->toBeTrue()->and($drivers->capabilitiesOf($this->wa)->carousel)->toBeTrue()
        ->and($drivers->capabilitiesOf($iw)->forms)->toBeFalse()->and($drivers->capabilitiesOf($iw)->carousel)->toBeFalse();

    $flow = WhatsAppInteractive::flow('Llena estos datos.', 'Cotizar', '999', 'cfs_X', 'FORM');
    expect(WhatsAppInteractive::valid($flow))->toBeTrue()
        ->and(WhatsAppInteractive::asText($flow))->toBe("Llena estos datos.\n📋 Cotizar");
    $carousel = WhatsAppInteractive::carousel('Mira estas opciones:', [
        ['image' => 'https://tienda.co/a.jpg', 'body' => 'Camisa', 'button' => 'Ver producto', 'url' => 'https://tienda.co/a'],
        ['image' => 'http://tienda.co/b.jpg', 'body' => 'Sin foto segura', 'button' => 'Ver producto', 'url' => 'https://tienda.co/b'],
        ['image' => 'https://tienda.co/c.jpg', 'body' => 'Pantalón', 'button' => 'Ver producto', 'url' => 'https://tienda.co/c'],
    ]);
    expect($carousel['action']['cards'])->toHaveCount(2)->and($carousel['action']['cards'][1]['card_index'])->toBe(1);
    expect(fn () => WhatsAppInteractive::carousel('Hola', [['image' => 'https://tienda.co/a.jpg', 'body' => 'Uno', 'button' => 'Ver', 'url' => 'https://tienda.co/a']]))
        ->toThrow(InvalidArgumentException::class);
});

it('para agendar solo ofrece lo que esa persona puede, con el precio si se paga antes (0.79.0)', function () {
    app(CurrentWorkspace::class)->run($this->ws, fn () => PaymentAccount::query()->create(['workspace_id' => $this->ws->id, 'provider' => 'mercadopago', 'mode' => 'production',
        'currency' => 'COP', 'country' => 'CO', 'is_default' => true, 'status' => 'active', 'config' => ['access_token' => 'token-de-prueba']]));
    $this->ws->forceFill(['currency' => 'COP'])->save();
    $page = bookingService($this->ws, ['name' => 'Solo en la página', 'slug' => 'pagina', 'on_chat' => false]);
    $plan = bookingService($this->ws, ['name' => 'Soporte de tu plan', 'slug' => 'plan', 'access' => 'restricted', 'access_rule' => ['tags' => ['plan de soporte']]]);
    $paid = bookingService($this->ws, ['name' => 'Soporte por horas', 'slug' => 'horas', 'payment_mode' => 'before', 'min_notice_hours' => 0, 'hold_minutes' => 1440]);
    $names = fn () => array_column($this->actingAs($this->owner)->getJson($this->api)->assertOk()->json('data.kinds.0.sources'), 'name');

    expect($names())->toBe(['Soporte por horas · $80.000, se paga antes', 'Valoración inicial']);
    cfmSend($this, 'booking', $plan->publicId())->assertStatus(422)->assertJsonPath('reason', 'source');
    cfmSend($this, 'booking', $page->publicId())->assertStatus(422)->assertJsonPath('reason', 'source');

    cfmSend($this, 'booking', $paid->publicId())->assertOk();
    $data = cfmLastOut($this)['interactive']['action']['parameters']['flow_action_payload']['data'];
    expect($data['service'])->toBe('Soporte por horas · $80.000, se paga antes')
        // Ninguna hora empieza antes de que se acabe el tiempo para pagar.
        ->and((int) $data['slots'][0]['id'])->toBeGreaterThan(now()->addMinutes(1440)->getTimestamp());

    app(CurrentWorkspace::class)->run($this->ws, fn () => $this->contact->forceFill(['tags' => ['Plan de Soporte']])->save());
    expect($names())->toContain('Soporte de tu plan');

    // Con un anticipo (0.82.0), las dos cifras.
    app(CurrentWorkspace::class)->run($this->ws, fn () => $paid->forceFill(['deposit_type' => 'percent', 'deposit_value' => '30'])->save());
    expect($names())->toContain('Soporte por horas · $80.000, reservas con $24.000');
});

it('una plantilla abre un formulario: cada persona lleva su token y su respuesta cotiza aunque no tuviera chat (0.81.0)', function () {
    quoteFakeLeads();
    $calc = quoteCalculator($this->ws);
    $base = "/api/w/{$this->ws->publicId()}";
    $catalog = $this->actingAs($this->owner)->getJson("{$base}/whatsapp-forms")->assertOk()->json('data');
    expect($catalog['available'])->toBeTrue()
        ->and($catalog['kinds'][0]['sources'])->toBe([['id' => $this->service->publicId(), 'name' => 'Valoración inicial']])
        ->and($catalog['kinds'][1]['sources'])->toBe([['id' => $calc->publicId(), 'name' => 'Pintura de interiores']]);

    $body = ['account' => $this->wa->publicId(), 'name' => 'cotiza_aqui', 'language' => 'es', 'category' => 'UTILITY', 'body' => ['text' => 'Hola, sigue tu cotización.'],
        'buttons' => [['type' => 'FLOW', 'text' => 'Cotizar', 'form' => ['kind' => 'quote', 'source' => $calc->publicId()]]]];
    // Agendar no va en una plantilla (los horarios quedarían viejos) y sin elegir el formulario no se envía nada a Meta.
    $this->actingAs($this->owner)->postJson("{$base}/wa-templates", array_replace_recursive($body, ['buttons' => [['form' => ['kind' => 'booking', 'source' => $this->service->publicId()]]]]))->assertJsonValidationErrors('buttons.0.form.kind');
    $this->actingAs($this->owner)->postJson("{$base}/wa-templates", ['buttons' => [['type' => 'FLOW', 'text' => 'Cotizar']]] + $body)->assertJsonValidationErrors('buttons');
    expect($this->flows)->toBe([])->and($this->other)->toBe([]);

    $this->actingAs($this->owner)->postJson("{$base}/wa-templates", $body)->assertCreated()
        ->assertJsonPath('data.form', ['kind' => 'quote', 'source' => $calc->publicId()])
        ->assertJsonPath('data.components.1.buttons.0', ['type' => 'FLOW', 'text' => 'Cotizar', 'flow_id' => '999', 'flow_action' => 'navigate', 'navigate_screen' => FlowJson::SCREEN]);
    expect($this->flows)->toHaveCount(1);

    // Sale con el envío de esta persona como flow_token.
    app()->bind(TemplateRenderer::class, LiquidTemplateRenderer::class);
    ($this->in)(fn () => $this->chat->delete());
    $result = ($this->in)(function () {
        $wa = WaTemplate::query()->sole();
        $wa->forceFill(['status' => 'APPROVED'])->save();
        $template = Template::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'name' => 'Cotiza', 'category' => 'utility', 'status' => 'ready', 'wa_template_id' => $wa->id, 'variables' => []]);

        return app(MessageDispatcher::class)->dispatch(new OutboundMessage($this->ws->id, $this->contact->id, Channel::WhatsApp, MessageKind::Utility, 'campaign', templateId: $template->id));
    });
    expect([$result->status, $result->reason])->toBe(['queued', null]);
    $send = ($this->in)(fn () => ChatFormSend::query()->sole());
    $out = cfmLastOut($this);
    expect($out['type'])->toBe('template')
        ->and($out['template']['components'])->toBe([['type' => 'button', 'sub_type' => 'flow', 'index' => 0, 'parameters' => [['type' => 'action', 'action' => ['flow_token' => $send->publicId()]]]]])
        ->and($send->conversation_id)->toBeNull()->and($send->message_id)->toBe($result->messageId)->and($send->actor)->toBe('auto');

    // Si el cotizador cambia, el formulario de la plantilla no se retira en Meta: uno retirado ya no se puede enviar.
    ($this->in)(fn () => $calc->forceFill(['name' => 'Pintura de fachadas'])->save());
    $chat = cfmChat($this, $this->wa);
    $this->actingAs($this->owner)->postJson("{$base}/inbox/conversations/{$chat->publicId()}/forms", ['kind' => 'quote', 'source_id' => $calc->publicId()])->assertOk();
    expect($this->flows)->toHaveCount(2)->and(collect($this->other)->contains(fn ($r) => str_contains($r, '/deprecate')))->toBeFalse();
    ($this->in)(fn () => $chat->delete());

    cfmReply($this, $send->publicId(), ['f0' => '40', 'f1' => 'esmalte']);
    expect(($this->in)(fn () => Quote::query()->sole())->contact_id)->toBe($this->contact->id)
        ->and(cfmLastOut($this)['text']['body'])->toContain('Tu cotización de');
    $inbound = ($this->in)(fn () => Message::query()->where('direction', 'in')->sole());
    expect($inbound->conversation_id)->not->toBeNull()
        ->and(($this->in)(fn () => ConversationEvent::query()->where('kind', 'chat_form')->where('actor', 'contact')->sole())->conversation_id)->toBe($inbound->conversation_id)
        ->and($send->refresh()->status)->toBe(ChatFormSend::ANSWERED);
});

it('otro negocio no puede usar ni ver los formularios de este en una plantilla (0.81.0)', function () {
    $calc = quoteCalculator($this->ws);
    $other = $this->userWith2fa();
    $ws2 = $this->workspaceFor($other);
    $account = app(CurrentWorkspace::class)->run($ws2, fn () => ChannelAccount::query()->create(['workspace_id' => $ws2->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'Otro',
        'status' => 'active', 'is_default' => true, 'external_id' => '3333', 'config' => ['waba_id' => '4444', 'phone_number_id' => '3333', 'access_token' => 'EAAB-otro']]));
    expect($this->actingAs($other)->getJson("/api/w/{$ws2->publicId()}/whatsapp-forms")->assertOk()->json('data.kinds.1.sources'))->toBe([]);
    $this->actingAs($other)->postJson("/api/w/{$ws2->publicId()}/wa-templates", ['account' => $account->publicId(), 'name' => 'cotiza', 'language' => 'es', 'category' => 'UTILITY', 'body' => ['text' => 'Hola'],
        'buttons' => [['type' => 'FLOW', 'text' => 'Cotizar', 'form' => ['kind' => 'quote', 'source' => $calc->publicId()]]]])->assertJsonValidationErrors('buttons');
    expect($this->flows)->toBe([]);
});
