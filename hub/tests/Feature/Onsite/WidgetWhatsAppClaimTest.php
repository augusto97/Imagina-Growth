<?php

use App\Domain\Capture\Listeners\WidgetClaimInbound;
use App\Domain\Capture\Models\WidgetWaClaim;
use App\Domain\Capture\Support\WhatsAppOptIn;
use App\Domain\Commerce\Contracts\CouponIssuer;
use App\Domain\Commerce\Data\CouponSpec;
use App\Domain\Commerce\Exceptions\CouponIssueException;
use App\Domain\Commerce\Jobs\FinishCoupon;
use App\Domain\Commerce\Models\CouponIssued;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Contracts\ConversationAgent;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Events\InboundMessageReceived;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Onboarding\Models\WorkspaceOnboarding;
use App\Domain\Onsite\Models\WidgetCapture;
use App\Domain\Privacy\Actions\DeleteContactData;
use App\Domain\Privacy\Actions\ExportContactData;
use App\Domain\Services\Leads\Jobs\ExtractLeadBrief;
use App\Domain\Services\Leads\Jobs\QualifyLeadWithAi;
use App\Domain\Services\Leads\Jobs\RescoreLeadHistory;
use App\Domain\Services\Leads\Models\Lead;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * «Recíbelo por WhatsApp» (0.30.0, revisión de módulos W3; modulos.md M12, api-connector.md §8.3): el popup o la
 * ruleta abren WhatsApp con el código del widget; cuando la persona escribe, el hub le entrega el cupón en el chat
 * (mensaje de servicio dentro de la ventana), con la pregunta de novedades si no tiene consentimiento. El consentimiento
 * solo con el «Sí, quiero» (cumplimiento.md §3.1); sin él recibe el cupón igual. Cuenta en los resultados del widget.
 * Las ayudas llevan el prefijo `claim` (las funciones de Pest son globales).
 */
uses(MessagingFixtures::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 09:00', 'America/Bogota'));
    $this->setUpMessaging(); // WhatsApp oficial (phone_number_id 1111, +57 300 0000000) y Ana con consentimiento
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00', 'America/Bogota'));
    Queue::fake([ExtractLeadBrief::class, QualifyLeadWithAi::class, RescoreLeadHistory::class]);
    [$this->site] = $this->connectedSite($this->ws);
    $this->key = $this->site->public_key;
    $this->base = "/api/w/{$this->ws->publicId()}/onsite";
    $this->sent = FakeMessageDispatcher::install();
    $this->issued = new ArrayObject;
    $this->couponFails = false;
    $this->couponSlow = false;
    $test = $this;
    app()->instance(CouponIssuer::class, new class($test) implements CouponIssuer
    {
        public function __construct(private $test) {}

        public function issue(CouponSpec $spec): CouponIssued
        {
            if ($this->test->couponFails) {
                throw new CouponIssueException('El sitio no respondió');
            }
            $this->test->issued[] = $spec;
            $coupon = CouponIssued::query()->create([
                'workspace_id' => $this->test->ws->id, 'site_id' => $spec->siteId, 'code' => $spec->prefix.'-WA'.count($this->test->issued),
                'contact_id' => $spec->contactId, 'source_type' => $spec->sourceType, 'source_id' => $spec->sourceId,
                'kind' => $spec->kind, 'amount' => $spec->amount, 'rules' => [], 'status' => $this->test->couponSlow ? 'failed' : 'active', 'expires_at' => now()->addDays($spec->expiresInDays),
            ]);
            if ($this->test->couponSlow) {
                throw new CouponIssueException('La tienda no alcanzó a responder', coupon: $coupon);
            }

            return $coupon;
        }
    });
});

function claimIn(object $test, callable $fn): mixed
{
    return app(CurrentWorkspace::class)->run($test->ws, $fn);
}

/** Crea y activa un widget por la API (como la SPA). */
function claimWidget(object $test, string $kind, array $patch = []): string
{
    $id = $test->actingAs($test->owner)->postJson("{$test->base}/widgets", ['name' => "Widget {$kind}", 'kind' => $kind])->assertCreated()->json('id');
    if ($patch !== []) {
        $test->actingAs($test->owner)->patchJson("{$test->base}/widgets/{$id}", $patch)->assertOk();
    }
    $test->actingAs($test->owner)->postJson("{$test->base}/widgets/{$id}/activate")->assertOk();

    return $id;
}

/** El toque al botón: lo que manda el navegador antes de abrir WhatsApp. */
function claimTap(object $test, string $widgetId, array $body, ?string $key = null): TestResponse
{
    return $test->call('POST', '/p/'.($key ?? $test->key)."/widgets/{$widgetId}/whatsapp", [], [], [],
        ['CONTENT_TYPE' => 'text/plain;charset=UTF-8', 'HTTP_ORIGIN' => 'https://tienda.co', 'REMOTE_ADDR' => '181.50.1.2'],
        json_encode($body + ['anonymous_id' => 'anon-claim-1', 'variant' => 'a', 'page_url' => 'https://tienda.co/producto/pintura?utm_source=ig&utm_campaign=navidad']));
}

/** Un mensaje que llega por el webhook de la Cloud API; con `$standby`, en espera: el chat lo tiene otro asistente (0.87.0). */
function claimWebhook(object $test, array $message, string $from, bool $standby = false): void
{
    $sent = ['contacts' => [['wa_id' => $from, 'profile' => ['name' => 'Luisa']]],
        'messages' => [['from' => $from, 'id' => 'wamid.IN'.Str::random(10), 'timestamp' => (string) now()->getTimestamp()] + $message]];
    $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [['field' => $standby ? 'standby' : 'messages', 'value' => [
        'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '1111']] + ($standby ? ['standby' => $sent] : $sent),
    ]]]]]);
    $test->call('POST', '/webhooks/meta', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', (string) $body, 'meta-app-secret'),
    ], (string) $body)->assertOk();
}

function claimSays(object $test, string $text, string $from = '573009998877'): void
{
    claimWebhook($test, ['type' => 'text', 'text' => ['body' => $text]], $from);
}

function claimTaps(object $test, string $id, string $title, string $from = '573009998877'): void
{
    claimWebhook($test, ['type' => 'interactive', 'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => $id, 'title' => $title]]], $from);
}

function claimContact(object $test, string $phone = '+573009998877'): Contact
{
    return claimIn($test, fn () => Contact::query()->where('phone_bidx', BlindIndex::phone($test->ws->id, $phone))->sole());
}

it('widgets.json manda «No, gracias» y «Recíbelo por WhatsApp» con el número que recibe los mensajes; sin WhatsApp, sin el botón', function () {
    $popup = claimWidget($this, 'popup');
    $bar = claimWidget($this, 'bar');
    $res = $this->call('GET', "/p/{$this->key}/widgets.json?page_type=home&path=/", [], [], [], ['HTTP_ORIGIN' => 'https://tienda.co'])->assertOk();
    $w = collect($res->json('widgets'))->keyBy('id');
    expect($w[$popup]['content']['decline'])->toBe('No, gracias')
        ->and($w[$popup]['content']['claim'])->toBe(['number' => '573000000000', 'label' => 'Recíbelo por WhatsApp', 'text' => 'Hola, quiero mi cupón'])
        ->and($w[$popup]['content'])->not->toHaveKey('whatsapp_claim')
        ->and($w[$bar]['content'])->not->toHaveKeys(['decline', 'claim']);

    // El editor guarda los textos; sin la llave del botón (un widget de antes) queda apagado.
    $this->actingAs($this->owner)->patchJson("{$this->base}/widgets/{$popup}", ['variants' => [['key' => 'a', 'weight' => 100, 'content' => [
        'title' => 'Regalo', 'body' => 'Déjanos tu WhatsApp', 'fields' => [['key' => 'phone', 'type' => 'phone', 'label' => 'WhatsApp', 'required' => true]],
        'cta' => 'Quiero mi cupón', 'success' => 'Tu cupón es {{codigo}}', 'decline' => 'Ahora no',
        'whatsapp_claim' => ['enabled' => true, 'label' => 'Pídelo por WhatsApp', 'text' => 'Hola, quiero el regalo'],
    ]]]])->assertOk();
    $other = claimWidget($this, 'teaser', ['variants' => [['key' => 'a', 'weight' => 100, 'content' => [
        'title' => 'Regalo', 'body' => 'Tu correo', 'fields' => [['key' => 'email', 'type' => 'email', 'label' => 'Correo', 'required' => true]],
        'cta' => 'Lo quiero', 'success' => 'Tu cupón: {{codigo}}', 'teaser' => '10%',
    ]]]]);
    $res = $this->call('GET', "/p/{$this->key}/widgets.json?page_type=home&path=/&v=2", [], [], [], ['HTTP_ORIGIN' => 'https://tienda.co'])->assertOk();
    $w = collect($res->json('widgets'))->keyBy('id');
    expect($w[$popup]['content'])->toMatchArray(['decline' => 'Ahora no', 'claim' => ['number' => '573000000000', 'label' => 'Pídelo por WhatsApp', 'text' => 'Hola, quiero el regalo']])
        ->and($w[$other]['content']['decline'])->toBe('No, gracias')
        ->and($w[$other]['content'])->not->toHaveKey('claim');

    claimIn($this, fn () => DB::table('channel_accounts')->where('workspace_id', $this->ws->id)->where('channel', 'whatsapp')->update(['status' => 'disconnected']));
    $this->actingAs($this->owner)->patchJson("{$this->base}/widgets/{$popup}", ['name' => 'Sin WhatsApp'])->assertOk(); // renueva la caché
    $res = $this->call('GET', "/p/{$this->key}/widgets.json?page_type=home&path=/&v=3", [], [], [], ['HTTP_ORIGIN' => 'https://tienda.co'])->assertOk();
    expect(collect($res->json('widgets'))->keyBy('id')[$popup]['content'])->not->toHaveKey('claim')->toHaveKey('decline');
});

it('registra el toque con el código del mensaje y rechaza códigos inválidos, repetidos de otro widget o de widgets sin el botón', function () {
    $popup = claimWidget($this, 'popup');
    $res = claimTap($this, $popup, ['code' => 'WACDEF34'])->assertStatus(202)->assertJson(['ok' => true]);
    expect($res->headers->get('Access-Control-Allow-Origin'))->toBe('https://tienda.co')->and($res->headers->get('Cache-Control'))->toContain('no-store');
    $claim = claimIn($this, fn () => WidgetWaClaim::query()->sole());
    expect($claim->code)->toBe('WACDEF34')->and($claim->status)->toBe('pending')->and($claim->variant)->toBe('a')
        ->and($claim->anonymous_id)->toBe('anon-claim-1')->and($claim->page_url)->toStartWith('https://tienda.co/producto/pintura');

    claimTap($this, $popup, ['code' => 'wacdef34'])->assertStatus(202); // el mismo, otra vez
    $wheel = claimWidget($this, 'spin_wheel');
    claimTap($this, $wheel, ['code' => 'WACDEF34'])->assertStatus(409)->assertJsonPath('error', 'code_taken');
    claimTap($this, $popup, ['code' => 'XACDEF34'])->assertStatus(422)->assertJsonPath('error', 'invalid_code');
    claimTap($this, $popup, ['code' => 'WBCDEF34'])->assertStatus(422); // la B no está en el alfabeto de los códigos
    claimTap($this, 'wg_999999', ['code' => 'WACDEF39'])->assertNotFound();
    $noCoupon = claimWidget($this, 'popup', ['coupon_config' => ['enabled' => false]]);
    claimTap($this, $noCoupon, ['code' => 'WACDEF39'])->assertNotFound();
    $this->call('POST', "/p/{$this->key}/widgets/{$popup}/whatsapp", [], [], [], ['CONTENT_TYPE' => 'text/plain', 'REMOTE_ADDR' => '181.50.1.2'], 'no es json')->assertStatus(422);
    claimTap($this, $popup, ['code' => 'WACDEF34'], 'pk_no_existe')->assertNotFound();
    expect(claimIn($this, fn () => WidgetWaClaim::query()->count()))->toBe(1);

    // Límite por navegador: 10 por minuto.
    foreach (range(1, 10) as $_) {
        claimTap($this, $popup, ['code' => 'WACDEF34', 'anonymous_id' => 'anon-rafaga']);
    }
    claimTap($this, $popup, ['code' => 'WACDEF34', 'anonymous_id' => 'anon-rafaga'])->assertStatus(429);
});

it('el mensaje con el código entrega el cupón en el chat con la pregunta de novedades; el «Sí, quiero» registra el consentimiento', function () {
    $popup = claimWidget($this, 'popup');
    claimTap($this, $popup, ['code' => 'WACDEF34', 'referral_code' => 'ANA7K2'])->assertStatus(202);
    claimSays($this, 'Hola, quiero mi cupón (ref: WACDEF34)');

    $contact = claimContact($this);
    $claim = claimIn($this, fn () => WidgetWaClaim::query()->sole());
    $capture = claimIn($this, fn () => WidgetCapture::query()->sole());
    expect($this->issued)->toHaveCount(1)
        ->and($claim->status)->toBe('delivered')->and($claim->contact_id)->toBe($contact->id)->and($claim->coupon_id)->not->toBeNull()
        ->and($claim->consent_asked_at)->not->toBeNull()->and($claim->claimed_at)->not->toBeNull()
        ->and($capture->via)->toBe('whatsapp')->and($capture->contact_id)->toBe($contact->id)->and($capture->coupon_id)->toBe($claim->coupon_id)
        ->and($capture->was_known)->toBeFalse()
        ->and($contact->first_source)->toMatchArray(['channel' => 'whatsapp', 'via' => 'widget', 'widget' => $popup, 'page' => '/producto/pintura'])
        // El navegador que tocó el botón queda unido a la persona.
        ->and(claimIn($this, fn () => DB::table('contact_identities')->where('type', 'anonymous_id')->where('value', 'anon-claim-1')->value('contact_id')))->toBe($contact->id)
        // El mensaje prellenado no es consentimiento.
        ->and(DB::table('contact_consents')->where('contact_id', $contact->id)->count())->toBe(0)
        // En una tienda no hay lead.
        ->and(claimIn($this, fn () => Lead::query()->count()))->toBe(0);

    // Un solo mensaje de servicio: el cupón (código, qué da, vencimiento y dónde usarlo) y la pregunta con sus botones.
    $reply = collect($this->sent->dispatched)->last();
    $body = $reply->context['interactive']['body']['text'];
    expect($reply->kind)->toBe(MessageKind::Service)->and($reply->sourceType)->toBe('inbox')->and($reply->contactId)->toBe($contact->id)
        ->and($body)->toContain('BIENVENIDA-WA1')->toContain('10%')->toContain('Vence el 17 de diciembre')->toContain('Úsalo en https://tienda.co')
        ->toContain('¿Quieres recibir ofertas y novedades de')->toContain('Al tocar «Sí, quiero» aceptas')
        ->and($reply->context['interactive']['action']['buttons'][0]['reply']['id'])->toBe('igr_optin:y:c'.$claim->id)
        ->and($reply->context['interactive']['action']['buttons'][1]['reply']['id'])->toBe('igr_optin:n:c'.$claim->id)
        ->and($reply->context['text'])->toContain('BIENVENIDA-WA1');

    // Cuenta en los resultados del widget como una captura por WhatsApp.
    $stats = $this->actingAs($this->owner)->getJson("{$this->base}/widgets/{$popup}/stats?days=7")->assertOk();
    expect($stats->json('totals'))->toMatchArray(['submissions' => 1, 'whatsapp' => 1, 'new_contacts' => 1]);

    // El «Sí, quiero»: consentimiento de marketing por WhatsApp con su prueba.
    claimTaps($this, 'igr_optin:y:c'.$claim->id, 'Sí, quiero');
    $consent = DB::table('contact_consents')->where('contact_id', $contact->id)->where('channel', 'whatsapp')->first();
    expect($consent->status)->toBe('granted')->and($consent->source)->toBe('whatsapp_button')->and($consent->legal_text_version)->toBe('v1');
    $evidence = json_decode((string) DB::table('consent_events')->where('contact_id', $contact->id)->value('evidence'), true);
    expect($evidence)->toMatchArray(['button_payload' => 'igr_optin:y:c'.$claim->id, 'prompt' => 'widget_whatsapp', 'widget_id' => $popup])
        ->and($evidence['message_id'])->toStartWith('msg_')->and($evidence['legal_text'])->toContain('por WhatsApp')
        ->and(collect($this->sent->dispatched)->last()->context['text'])->toContain('responde «baja»')
        ->and(claimIn($this, fn () => WidgetWaClaim::query()->sole()->consent_granted_at))->not->toBeNull();
});

it('«No, gracias» no da consentimiento, el toque de otra persona no vale y escribir otra vez reenvía el mismo cupón', function () {
    $popup = claimWidget($this, 'popup');
    claimTap($this, $popup, ['code' => 'WACDEF34']);
    claimSays($this, 'Hola, quiero mi cupón (ref: WACDEF34)');
    $claim = claimIn($this, fn () => WidgetWaClaim::query()->sole());

    claimTaps($this, 'igr_optin:y:c'.$claim->id, 'Sí, quiero', '573005550000'); // otra persona
    claimTaps($this, 'igr_optin:n:c'.$claim->id, 'No, gracias');
    expect(DB::table('contact_consents')->where('channel', 'whatsapp')->where('source', 'whatsapp_button')->count())->toBe(0)
        ->and(collect($this->sent->dispatched)->last()->context['text'])->toContain('Solo te escribiremos para responder');

    // Escribe otra vez con el mismo código: el mismo cupón, sin crear otro ni otra captura.
    claimSays($this, 'Hola, quiero mi cupón (ref: WACDEF34)');
    expect($this->issued)->toHaveCount(1)
        ->and(claimIn($this, fn () => WidgetCapture::query()->count()))->toBe(1)
        ->and(collect($this->sent->dispatched)->last()->context['text'])->toContain('Ya tenías el cupón de esta promoción: *BIENVENIDA-WA1*')
        ->and(claimIn($this, fn () => WidgetWaClaim::query()->sole()->status))->toBe('delivered');
});

it('con otro asistente en el chat el cupón no se gasta: se entrega cuando la persona vuelve a escribir aquí', function () {
    $popup = claimWidget($this, 'popup');
    claimTap($this, $popup, ['code' => 'WACDEF34']);
    claimWebhook($this, ['type' => 'text', 'text' => ['body' => 'Hola, quiero mi cupón (ref: WACDEF34)']], '573009998877', standby: true);
    expect($this->issued)->toHaveCount(0)->and($this->sent->dispatched)->toBe([])
        ->and(claimIn($this, fn () => WidgetWaClaim::query()->sole()->status))->toBe('pending');

    claimSays($this, 'Hola, quiero mi cupón (ref: WACDEF34)');
    expect($this->issued)->toHaveCount(1)->and(claimIn($this, fn () => WidgetWaClaim::query()->sole()->status))->toBe('delivered')
        ->and(collect($this->sent->dispatched)->last()->context['text'])->toContain('BIENVENIDA-WA1');
});

it('a quien ya aceptó novedades le entrega el cupón sin preguntar; la ruleta gira en el chat', function () {
    $wheel = claimWidget($this, 'spin_wheel');
    claimTap($this, $wheel, ['code' => 'WACDEF77']);
    claimSays($this, 'Hola, quiero girar la ruleta (ref: WACDEF77)', '573001234567'); // Ana, que ya aceptó

    $capture = claimIn($this, fn () => WidgetCapture::query()->sole());
    $reply = collect($this->sent->to($this->contact->id))->last();
    expect($capture->via)->toBe('whatsapp')->and($capture->prize)->not->toBeNull()->and($capture->was_known)->toBeTrue()
        ->and($reply->context)->not->toHaveKey('interactive')
        ->and($reply->context['text'])->toContain('Ganaste')
        ->and(claimIn($this, fn () => WidgetWaClaim::query()->sole()->consent_asked_at))->toBeNull();
});

it('con un WhatsApp sin botones la pregunta va numerada y el «1» escrito también es aceptar', function () {
    $zender = new ChannelAccount(['channel' => 'whatsapp', 'provider' => 'zender', 'status' => 'active']);
    $question = claimIn($this, fn () => app(WhatsAppOptIn::class)->question($this->ws, $zender, 'c1', 'Tu cupón: *X*'));
    expect($question['text'])->toStartWith('Tu cupón: *X*')->toContain('Al responder «1» o «Sí, quiero» aceptas')
        ->and($question['interactive']['action']['buttons'][0]['reply']['id'])->toBe('igr_optin:y:c1');

    // La respuesta escrita: el despachador guardó las opciones numeradas en el mensaje que salió.
    $popup = claimWidget($this, 'popup');
    claimTap($this, $popup, ['code' => 'WACDEF34']);
    claimSays($this, 'Hola, quiero mi cupón (ref: WACDEF34)');
    $claim = claimIn($this, fn () => WidgetWaClaim::query()->sole());
    $contact = claimContact($this);
    claimIn($this, fn () => Message::query()->create([
        'workspace_id' => $this->ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $this->wa->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
        'direction' => 'out', 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'sent', 'sent_at' => now(),
        'payload' => ['text' => 'Tu cupón… 1. Sí, quiero 2. No, gracias', 'options' => [
            ['n' => 1, 'id' => 'igr_optin:y:c'.$claim->id, 'title' => 'Sí, quiero'], ['n' => 2, 'id' => 'igr_optin:n:c'.$claim->id, 'title' => 'No, gracias'],
        ]],
    ]));
    claimSays($this, '1');
    $consent = DB::table('contact_consents')->where('contact_id', $contact->id)->where('channel', 'whatsapp')->first();
    expect($consent->status)->toBe('granted')->and($consent->source)->toBe('whatsapp_reply');
});

it('una promoción que terminó lo dice; si el cupón falla no cuenta la captura y al último intento pide escribir otra vez', function () {
    $popup = claimWidget($this, 'popup');
    claimTap($this, $popup, ['code' => 'WACDEF34']);
    $this->couponFails = true;
    claimSays($this, 'Hola, quiero mi cupón (ref: WACDEF34)');
    // Primer intento: se reintenta más tarde, sin responder ni contar la captura.
    expect($this->sent->dispatched)->toBe([])
        ->and(claimIn($this, fn () => WidgetCapture::query()->count()))->toBe(0)
        ->and(claimIn($this, fn () => WidgetWaClaim::query()->sole()->status))->toBe('pending');

    // El último intento.
    $message = claimIn($this, fn () => Message::query()->where('direction', 'in')->latest('id')->firstOrFail());
    $job = Mockery::mock(Job::class);
    $job->shouldReceive('attempts')->andReturn(3);
    $listener = app(WidgetClaimInbound::class);
    $listener->setJob($job);
    $listener->handle(new InboundMessageReceived($this->ws->id, $message->id, $message->conversation_id, (string) $message->contact_id, false));
    expect(collect($this->sent->dispatched)->last()->context['text'])->toContain('No pudimos generar tu cupón')
        ->and(claimIn($this, fn () => WidgetWaClaim::query()->sole()->status))->toBe('failed');

    // Escribe otra vez y el sitio ya responde: recibe su cupón.
    $this->couponFails = false;
    claimSays($this, 'Hola, quiero mi cupón (ref: WACDEF34)');
    expect($this->issued)->toHaveCount(1)->and(claimIn($this, fn () => WidgetCapture::query()->sole()->via))->toBe('whatsapp');

    // Pausado: «esta promoción ya terminó».
    $wheel = claimWidget($this, 'spin_wheel');
    claimTap($this, $wheel, ['code' => 'WACDEF77']);
    $this->actingAs($this->owner)->postJson("{$this->base}/widgets/{$wheel}/pause")->assertOk();
    claimSays($this, 'Hola, quiero girar la ruleta (ref: WACDEF77)', '573007776655');
    expect(collect($this->sent->dispatched)->last()->context['text'])->toContain('Esta promoción ya terminó')
        ->and(claimIn($this, fn () => WidgetWaClaim::query()->where('code', 'WACDEF77')->sole()->status))->toBe('expired');
});

it('si la tienda tarda, el chat lo dice y el cupón llega por ahí apenas esté listo', function () {
    Queue::fake([FinishCoupon::class]);
    $this->couponSlow = true;
    $popup = claimWidget($this, 'popup');
    claimTap($this, $popup, ['code' => 'WACDEF34']);
    claimSays($this, 'Hola, quiero mi cupón (ref: WACDEF34)');
    expect(collect($this->sent->dispatched)->last()->context['text'])->toContain('Estamos creando tu cupón. Te lo mandamos por aquí apenas esté listo.');
    $coupon = claimIn($this, fn () => CouponIssued::query()->sole());
    expect($coupon->status)->toBe('pending')->and(claimIn($this, fn () => WidgetWaClaim::query()->sole()->status))->toBe('delivered');

    // Quien mira los datos capturados sabe que ese cupón todavía no sirve.
    $this->actingAs($this->owner)->getJson("{$this->base}/widgets/{$popup}/captures")->assertOk()->assertJsonPath('data.0.coupon', null)->assertJsonPath('data.0.coupon_state', 'pending');
    expect($this->get("{$this->base}/widgets/{$popup}/captures/export")->assertOk()->streamedContent())->toContain('(en camino)')->not->toContain($coupon->code);

    // Preguntar otra vez no crea otro.
    claimTap($this, $popup, ['code' => 'WACDEF36']);
    claimSays($this, 'Hola, quiero mi cupón (ref: WACDEF36)');
    expect($this->issued)->toHaveCount(1)->and(collect($this->sent->dispatched)->last()->context['text'])->toContain('Seguimos creando tu cupón');

    $job = Queue::pushed(FinishCoupon::class)->sole();
    claimIn($this, function () use ($coupon, $job) {
        $coupon->forceFill(['status' => 'active'])->save();
        app()->call([$job->then, 'handle']);
    });
    expect(collect($this->sent->dispatched)->last()->context['text'])->toContain('Tu cupón ya está listo.')->toContain($coupon->code);
    $this->actingAs($this->owner)->getJson("{$this->base}/widgets/{$popup}/captures")->assertOk()->assertJsonPath('data.0.coupon', $coupon->code)->assertJsonPath('data.0.coupon_state', null);
});

it('en un negocio de servicios el chat crea el lead con la fuente del widget', function () {
    WorkspaceOnboarding::query()->create(['workspace_id' => $this->ws->id, 'business_type' => 'services']);
    $popup = claimWidget($this, 'popup');
    claimTap($this, $popup, ['code' => 'WACDEF34']);
    claimSays($this, 'Hola, quiero mi cupón (ref: WACDEF34)');
    $claim = claimIn($this, fn () => WidgetWaClaim::query()->sole());
    $lead = claimIn($this, fn () => Lead::query()->sole());
    expect($lead->origin)->toBe('whatsapp')->and($lead->contact_id)->toBe(claimContact($this)->id)
        ->and($lead->source)->toMatchArray(['channel' => 'whatsapp', 'utm_source' => 'ig', 'utm_campaign' => 'navidad', 'widget' => $popup, 'via' => 'widget', 'page' => '/producto/pintura'])
        ->and($claim->status)->toBe('delivered');
});

it('el agente de IA no responde el mensaje del cupón', function () {
    claimIn($this, fn () => AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6,
        'policies' => [], 'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false]]));
    $popup = claimWidget($this, 'popup');
    claimTap($this, $popup, ['code' => 'WACDEF34']);
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    $ai = FakeAiGateway::install()->reply('¡Hola! ¿En qué te ayudo?');
    claimSays($this, 'Hola, quiero mi cupón (ref: WACDEF34)');
    $conversation = claimIn($this, fn () => Conversation::query()->where('contact_id', claimContact($this)->id)->sole());
    $inbound = claimIn($this, fn () => Message::query()->where('conversation_id', $conversation->id)->where('direction', 'in')->sole());
    claimIn($this, fn () => app(ConversationAgent::class)->onInbound($conversation->fresh(), $inbound));
    expect($ai->requests)->toBe([]);

    // Otro mensaje sin el código sí lo atiende.
    claimSays($this, '¿Tienen envío a Pereira?', '573007776655');
    expect(collect($ai->requests)->pluck('request.feature')->all())->toContain('sales_agent');
});

it('la exportación de datos incluye los toques y el borrado los quita, también los que aún no escribió', function () {
    $popup = claimWidget($this, 'popup');
    claimTap($this, $popup, ['code' => 'WACDEF34']);
    claimSays($this, 'Hola, quiero mi cupón (ref: WACDEF34)');
    claimTap($this, $popup, ['code' => 'WACDEF77']); // el mismo navegador, otro toque sin mensaje
    $contact = claimContact($this);

    $export = claimIn($this, fn () => app(ExportContactData::class)->handle($this->ws, $contact));
    expect($export['widget_whatsapp_claims'])->toHaveCount(1)->and($export['widget_whatsapp_claims'][0]['status'])->toBe('delivered');

    $counts = claimIn($this, fn () => app(DeleteContactData::class)->handle($this->ws, $contact));
    expect($counts['widget_wa_claims'])->toBe(2)->and(DB::table('widget_wa_claims')->count())->toBe(0);
});
