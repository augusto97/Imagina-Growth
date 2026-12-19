<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactIdentity;
use App\Domain\Messaging\Channels\Data\OutgoingMessage;
use App\Domain\Messaging\Channels\Drivers\MetaCloudDriver;
use App\Domain\Messaging\Coexistence\BusinessAppContacts;
use App\Domain\Messaging\Jobs\RefreshWaTemplateJob;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Messaging\Sending\WebhookProcessor;
use App\Domain\Messaging\Support\MetaMarketingLimit;
use App\Domain\Templates\Support\WhatsAppApproval;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * WhatsApp Cloud API según la documentación vigente de Meta (0.69.9): nombre de usuario (BSUID), eventos de las
 * plantillas, la ruta por la categoría actual, códigos de error nuevos, calidad y límite del número, estados que llegan
 * antes que el ID del envío, ediciones y borrados del cliente, cambio de número y el precio que dice cada estado.
 */

uses(MessagingFixtures::class);

beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-11-17 10:00:00', 'America/Bogota'));
});

function wcPost($test, string $field, array $value)
{
    $body = (string) json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [['field' => $field, 'value' => $value]]]]]);

    return $test->call('POST', '/webhooks/meta', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'meta-app-secret'),
    ], $body);
}

/** Un aviso de mensajes del número 1111. */
function wcMessages($test, array $value)
{
    return wcPost($test, 'messages', ['messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '1111']] + $value);
}

function wcTemplate($test, array $attributes): WaTemplate
{
    return app(CurrentWorkspace::class)->run($test->ws, fn () => WaTemplate::query()->create($attributes + [
        'workspace_id' => $test->ws->id, 'channel_account_id' => $test->wa->id, 'language' => 'es', 'components' => [],
    ]));
}

function wcOut($test, string $providerId, array $extra = []): Message
{
    return app(CurrentWorkspace::class)->run($test->ws, function () use ($test, $providerId, $extra) {
        $m = new Message;
        $m->forceFill($extra + [
            'workspace_id' => $test->ws->id, 'contact_id' => $test->contact->id, 'channel_account_id' => $test->wa->id,
            'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'provider_message_id' => $providerId, 'direction' => 'out', 'kind' => 'service',
            'source_type' => 'inbox', 'source_id' => 'cnv_1', 'status' => 'sending', 'queued_at' => now()->subMinute(), 'payload' => ['text' => 'Hola'],
        ])->save();

        return $m;
    });
}

function wcFresh(Message $m): Message
{
    return Message::withoutWorkspaceScope()->findOrFail($m->id);
}

it('quien escribe con nombre de usuario (sin número) entra con su BSUID y se le responde por `recipient`', function () {
    wcMessages($this, [
        'contacts' => [['user_id' => 'CO.ABC123xyz', 'profile' => ['name' => 'Luisa']]],
        'messages' => [['from_user_id' => 'CO.ABC123xyz', 'id' => 'wamid.U1', 'timestamp' => (string) now()->getTimestamp(), 'type' => 'text', 'text' => ['body' => '¿Tienen envíos?']]],
    ])->assertOk();

    $identity = ContactIdentity::withoutWorkspaceScope()->where('type', BusinessAppContacts::BSUID)->where('value', 'CO.ABC123xyz')->first();
    expect($identity)->not->toBeNull();
    $contact = Contact::withoutWorkspaceScope()->findOrFail($identity->contact_id);
    expect($contact->phone)->toBeNull()
        ->and(Conversation::withoutWorkspaceScope()->where('contact_id', $contact->id)->exists())->toBeTrue()
        ->and(Message::withoutWorkspaceScope()->where('provider_message_id', 'wamid.U1')->value('direction'))->toBe('in');

    Http::fake(['graph.test/*' => Http::response(['messages' => [['id' => 'wamid.R1']]])]);
    $result = app(MetaCloudDriver::class)->send($this->wa, new OutgoingMessage('msg_1', 'CO.ABC123xyz', false, text: 'Sí, a todo el país'));
    expect($result->ok)->toBeTrue();
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/1111/messages') && ($r->data()['recipient'] ?? null) === 'CO.ABC123xyz' && ! isset($r->data()['to']));
});

it('plantillas: rehabilitada y marcada siguen enviables, bloqueada no cambia, la categoría y la calidad se guardan y al desarchivar se pregunta a Meta', function () {
    Queue::fake([RefreshWaTemplateJob::class]);
    $tpl = wcTemplate($this, ['name' => 'aviso', 'category' => 'UTILITY', 'status' => 'REJECTED', 'rejected_reason' => 'INVALID_FORMAT', 'meta_template_id' => '555']);
    $event = fn (string $e, array $extra = []) => wcPost($this, 'message_template_status_update', $extra + [
        'event' => $e, 'message_template_id' => 555, 'message_template_name' => 'aviso', 'message_template_language' => 'es', 'reason' => 'NONE',
    ])->assertOk();
    $now = fn () => WaTemplate::withoutWorkspaceScope()->findOrFail($tpl->id);

    $event('LOCKED');
    expect($now()->status)->toBe('REJECTED')->and($now()->rejected_reason)->toBe('INVALID_FORMAT');
    $event('REINSTATED');
    expect($now()->status)->toBe('APPROVED')->and($now()->rejected_reason)->toBeNull();
    $event('FLAGGED');
    expect($now()->status)->toBe('APPROVED');
    $event('ARCHIVED', ['message_template_category' => 'MARKETING']);
    expect($now()->status)->toBe('ARCHIVED')->and($now()->category)->toBe('MARKETING')
        ->and(WhatsAppApproval::fromStatus('ARCHIVED', 'aviso')['message'])->toContain('archivó');
    $event('UNARCHIVED');
    expect($now()->status)->toBe('ARCHIVED');
    Queue::assertPushed(RefreshWaTemplateJob::class, fn (RefreshWaTemplateJob $job) => $job->templateId === $tpl->id);

    // El aviso de que la categoría cambiará no toca nada; el cambio ya hecho sí.
    wcPost($this, 'template_category_update', ['message_template_id' => 555, 'message_template_name' => 'aviso', 'message_template_language' => 'es',
        'correct_category' => 'UTILITY', 'new_category' => 'MARKETING', 'category_update_timestamp' => now()->addDay()->getTimestamp()])->assertOk();
    expect($now()->category)->toBe('MARKETING');
    wcPost($this, 'template_category_update', ['message_template_id' => 555, 'message_template_name' => 'aviso', 'message_template_language' => 'es',
        'previous_category' => 'MARKETING', 'new_category' => 'UTILITY'])->assertOk();
    expect($now()->category)->toBe('UTILITY');

    wcPost($this, 'message_template_quality_update', ['message_template_id' => 555, 'message_template_name' => 'aviso', 'message_template_language' => 'es',
        'previous_quality_score' => 'GREEN', 'new_quality_score' => 'RED'])->assertOk();
    expect($now()->quality)->toBe('RED');
});

it('al desarchivar, el trabajo pregunta a Meta el estado, la categoría y la calidad de la plantilla', function () {
    $tpl = wcTemplate($this, ['name' => 'aviso', 'category' => 'MARKETING', 'status' => 'ARCHIVED', 'meta_template_id' => '555']);
    Http::fake(['graph.test/*' => Http::response(['id' => '555', 'name' => 'aviso', 'status' => 'APPROVED', 'category' => 'UTILITY', 'quality_score' => ['score' => 'GREEN']])]);
    app()->call([new RefreshWaTemplateJob($this->ws->id, $tpl->id), 'handle']);
    $fresh = WaTemplate::withoutWorkspaceScope()->findOrFail($tpl->id);
    expect($fresh->status)->toBe('APPROVED')->and($fresh->category)->toBe('UTILITY')->and($fresh->quality)->toBe('GREEN');
    Http::assertSent(fn (Request $r) => str_contains($r->url(), '/555?') && str_contains(urldecode($r->url()), 'fields=name,language,category,status,quality_score,rejected_reason')
        && $r->hasHeader('Authorization', 'Bearer EAAB-token-de-prueba'));
});

it('la ruta de envío sigue la categoría actual de la plantilla y, si Meta dice que es del otro tipo, va una vez por el otro', function () {
    Queue::fake([RefreshWaTemplateJob::class]);
    wcTemplate($this, ['name' => 'aviso_pedido', 'category' => 'UTILITY', 'status' => 'APPROVED', 'meta_template_id' => '1']);
    $promo = wcTemplate($this, ['name' => 'promo', 'category' => 'MARKETING', 'status' => 'APPROVED', 'meta_template_id' => '2']);
    Http::fake([
        'graph.test/*/1111/marketing_messages' => Http::response(['error' => ['code' => 134100, 'message' => 'Only marketing templates']], 400),
        'graph.test/*/1111/messages' => Http::response(['messages' => [['id' => 'wamid.OK']]]),
    ]);
    $driver = app(MetaCloudDriver::class);

    // Una de utilidad aunque el hub la mande como marketing: por /messages.
    expect($driver->send($this->wa, new OutgoingMessage('msg_1', '+573001234567', true, waTemplateName: 'aviso_pedido'))->ok)->toBeTrue();
    $sent = Http::recorded()->map(fn ($pair) => $pair[0]->url())->all();
    expect($sent)->toHaveCount(1)->and($sent[0])->toEndWith('/1111/messages');

    // Una de marketing va por /marketing_messages; Meta dice que ya no lo es: se pregunta su categoría y va por /messages.
    expect($driver->send($this->wa, new OutgoingMessage('msg_2', '+573001234567', true, waTemplateName: 'promo'))->ok)->toBeTrue();
    $sent = Http::recorded()->map(fn ($pair) => $pair[0]->url())->all();
    expect($sent)->toHaveCount(3)->and($sent[1])->toEndWith('/1111/marketing_messages')->and($sent[2])->toEndWith('/1111/messages');
    Queue::assertPushed(RefreshWaTemplateJob::class, fn (RefreshWaTemplateJob $job) => $job->templateId === $promo->id);
});

it('códigos de Meta: la plantilla que todavía se está sincronizando (134101) se reintenta', function () {
    Queue::fake([RefreshWaTemplateJob::class]);
    wcTemplate($this, ['name' => 'promo', 'category' => 'MARKETING', 'status' => 'APPROVED', 'meta_template_id' => '2']);
    $driver = app(MetaCloudDriver::class);
    $message = new OutgoingMessage('msg_1', '+573001234567', true, waTemplateName: 'promo');

    Http::fake(['graph.test/*' => Http::response(['error' => ['code' => 134101, 'message' => 'Template is syncing']], 400)]);
    $syncing = $driver->send($this->wa, $message);
    expect($syncing->ok)->toBeFalse()->and($syncing->errorCode)->toBe('134101')->and($syncing->retryable)->toBeTrue();
});

it('códigos de Meta: 134102 (la cuenta no puede usar la API de marketing) no se reintenta y sale por /messages', function () {
    Queue::fake([RefreshWaTemplateJob::class]);
    wcTemplate($this, ['name' => 'promo', 'category' => 'MARKETING', 'status' => 'APPROVED', 'meta_template_id' => '2']);
    Http::fake([
        'graph.test/*/1111/marketing_messages' => Http::response(['error' => ['code' => 134102, 'message' => 'Not eligible']], 500),
        'graph.test/*/1111/messages' => Http::response(['messages' => [['id' => 'wamid.OK']]]),
    ]);
    $result = app(MetaCloudDriver::class)->send($this->wa, new OutgoingMessage('msg_1', '+573001234567', true, waTemplateName: 'promo'));
    expect($result->ok)->toBeTrue()->and(Http::recorded())->toHaveCount(2);
    Queue::assertNothingPushed();
});

it('códigos de Meta: 134102 sin otra salida queda fallido sin reintentos, y 131066 cuenta como el límite de marketing por persona', function () {
    Http::fake(['graph.test/*' => Http::response(['error' => ['code' => 134102, 'message' => 'Not eligible']], 500)]);
    wcTemplate($this, ['name' => 'promo', 'category' => 'MARKETING', 'status' => 'APPROVED', 'meta_template_id' => '2']);
    $result = app(MetaCloudDriver::class)->send($this->wa, new OutgoingMessage('msg_1', '+573001234567', true, waTemplateName: 'promo'));
    expect($result->ok)->toBeFalse()->and($result->retryable)->toBeFalse();

    expect(MetaMarketingLimit::matches('131066'))->toBeTrue()->and(MetaMarketingLimit::matches('131049'))->toBeTrue()->and(MetaMarketingLimit::matches('131000'))->toBeFalse();
});

it('calidad del número: el aviso nuevo trae el límite y la consulta de cada hora trae el color', function () {
    wcPost($this, 'phone_number_quality_update', ['display_phone_number' => '57 300 0000000', 'event' => 'THROUGHPUT_UPGRADE', 'max_daily_conversations_per_business' => 'TIER_10K'])->assertOk();
    $wa = ChannelAccount::withoutWorkspaceScope()->findOrFail($this->wa->id);
    expect($wa->messaging_limit_tier)->toBe('TIER_10K')->and($wa->quality_rating)->toBe('GREEN');

    Http::fake(['graph.test/*' => Http::response(['display_phone_number' => '+57 300 0000000', 'verified_name' => 'Tienda', 'quality_rating' => 'RED', 'whatsapp_business_manager_messaging_limit' => 'TIER_2K'])]);
    $this->artisan('igr:whatsapp:numbers')->assertSuccessful();
    $wa = ChannelAccount::withoutWorkspaceScope()->findOrFail($this->wa->id);
    expect($wa->quality_rating)->toBe('RED')->and($wa->messaging_limit_tier)->toBe('TIER_2K');
    Http::assertSent(fn (Request $r) => str_contains(urldecode($r->url()), 'whatsapp_business_manager_messaging_limit'));
});

it('si Meta no reconoce el campo del límite, la consulta del número sigue sin él', function () {
    Http::fake(['graph.test/*' => Http::sequence()
        ->push(['error' => ['code' => 100, 'message' => 'Tried accessing nonexisting field']], 400)
        ->push(['display_phone_number' => '+57 300 0000000', 'verified_name' => 'Tienda', 'quality_rating' => 'YELLOW'])]);
    $info = app(MetaCloudDriver::class)->phoneInfo($this->wa);
    expect($info['quality_rating'])->toBe('YELLOW')->and($info['messaging_limit_tier'])->toBeNull()->and(Http::recorded())->toHaveCount(2);
});

it('un estado que llega antes que el ID del envío se guarda y se aplica cuando el envío lo guarda', function () {
    wcMessages($this, ['statuses' => [['id' => 'wamid.EARLY', 'status' => 'delivered', 'timestamp' => (string) now()->getTimestamp(), 'recipient_id' => '573001234567']]])->assertOk();
    $message = wcOut($this, 'wamid.EARLY', ['status' => 'sent', 'sent_at' => now()]);
    expect(wcFresh($message)->status)->toBe('sent');

    app(WebhookProcessor::class)->replayHeld('wamid.EARLY');
    expect(wcFresh($message)->status)->toBe('delivered')->and(wcFresh($message)->delivered_at)->not->toBeNull();
    // Se aplica una sola vez.
    app(WebhookProcessor::class)->replayHeld('wamid.EARLY');
    expect(wcFresh($message)->status)->toBe('delivered');
});

it('el precio del estado: un mensaje gratis de Meta cuesta 0 aunque el estimado dijera otra cosa', function () {
    $paid = wcOut($this, 'wamid.P1', ['status' => 'sent', 'sent_at' => now(), 'cost_estimated' => '0.0125']);
    $free = wcOut($this, 'wamid.P2', ['status' => 'sent', 'sent_at' => now(), 'cost_estimated' => '0.0125']);
    $status = fn (string $id, array $pricing) => ['id' => $id, 'status' => 'delivered', 'timestamp' => (string) now()->getTimestamp(), 'pricing' => $pricing];
    wcMessages($this, ['statuses' => [
        $status('wamid.P1', ['billable' => true, 'pricing_model' => 'PMP', 'category' => 'marketing', 'type' => 'regular']),
        $status('wamid.P2', ['billable' => false, 'pricing_model' => 'PMP', 'category' => 'service', 'type' => 'free_customer_service']),
    ]])->assertOk();

    expect((float) wcFresh($paid)->cost_estimated)->toBe(0.0125)
        ->and((float) wcFresh($free)->cost_estimated)->toBe(0.0)
        ->and(wcFresh($free)->payload['pricing'])->toBe('free_customer_service')
        ->and(wcFresh($free)->status)->toBe('delivered');
});

it('lo que el cliente edita o borra cambia el mensaje guardado y no es un mensaje nuevo', function () {
    wcMessages($this, [
        'contacts' => [['wa_id' => '573001234567', 'profile' => ['name' => 'Ana']]],
        'messages' => [['from' => '573001234567', 'id' => 'wamid.IN9', 'timestamp' => (string) now()->getTimestamp(), 'type' => 'text', 'text' => ['body' => 'Quiero 2']]],
    ])->assertOk();
    $original = Message::withoutWorkspaceScope()->where('provider_message_id', 'wamid.IN9')->firstOrFail();

    wcMessages($this, ['messages' => [['from' => '573001234567', 'id' => 'wamid.ED1', 'timestamp' => (string) now()->getTimestamp(), 'type' => 'edit',
        'edit' => ['original_message_id' => 'wamid.IN9', 'message' => ['type' => 'text', 'text' => ['body' => 'Quiero 3']]]]]])->assertOk();
    expect(wcFresh($original)->payload['text'])->toBe('Quiero 3')->and(wcFresh($original)->payload['edited'])->toBeTrue();

    wcMessages($this, ['messages' => [['from' => '573001234567', 'id' => 'wamid.RV1', 'timestamp' => (string) now()->getTimestamp(), 'type' => 'revoke',
        'revoke' => ['original_message_id' => 'wamid.IN9']]]])->assertOk();
    expect(wcFresh($original)->payload['revoked'])->toBeTrue()->and(wcFresh($original)->payload)->not->toHaveKey('text')
        ->and(Message::withoutWorkspaceScope()->whereIn('provider_message_id', ['wamid.ED1', 'wamid.RV1'])->count())->toBe(0);
});

it('si el cliente cambia de número, el contacto queda con el nuevo y lo que escriba desde él llega al mismo chat', function () {
    wcMessages($this, ['messages' => [['from' => '573001234567', 'id' => 'wamid.SYS1', 'timestamp' => (string) now()->getTimestamp(), 'type' => 'system',
        'system' => ['body' => 'Ana changed her phone number', 'wa_id' => '573109876543', 'type' => 'user_changed_number']]]])->assertOk();

    $contact = Contact::withoutWorkspaceScope()->findOrFail($this->contact->id);
    expect($contact->phone)->toBe('+573109876543')
        ->and($contact->phone_bidx)->toBe(BlindIndex::phone($this->ws->id, '+573109876543'))
        ->and(Message::withoutWorkspaceScope()->where('provider_message_id', 'wamid.SYS1')->exists())->toBeFalse();

    wcMessages($this, [
        'contacts' => [['wa_id' => '573109876543', 'profile' => ['name' => 'Ana']]],
        'messages' => [['from' => '573109876543', 'id' => 'wamid.NEW1', 'timestamp' => (string) now()->getTimestamp(), 'type' => 'text', 'text' => ['body' => 'Hola, soy Ana']]],
    ])->assertOk();
    expect(Message::withoutWorkspaceScope()->where('provider_message_id', 'wamid.NEW1')->value('contact_id'))->toBe($this->contact->id)
        ->and(Contact::withoutWorkspaceScope()->count())->toBe(1);
});
