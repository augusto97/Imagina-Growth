<?php

use App\Domain\Billing\Platform\InstallationDoctor;
use App\Domain\Commerce\Models\Order;
use App\Domain\Commerce\Projectors\OrderProjector;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Media\InboxMedia;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Models\ConversationNote;
use App\Domain\Inbox\Models\MessageAttachment;
use App\Domain\Inbox\Queries\SellStatus;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Inbox\Understanding\MediaUnderstanding;
use App\Domain\Inbox\Understanding\Testing\FakeVoiceTranscriber;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Channels\ImaginaWhats\ImaginaWhatsSignature;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\SharedContent;
use App\Domain\Notices\Models\Notice;
use App\Domain\Privacy\Actions\DeleteContactData;
use App\Domain\Privacy\Actions\ExportContactData;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

uses(MessagingFixtures::class);

/*
 * Escucha, ve y cobra en la bandeja (0.16.0, modulos.md M11): de punta a punta desde el webhook, la nota de voz queda
 * transcrita, la foto descrita y el comprobante con su nota y su aviso; el equipo vuelve a intentarlo, manda el enlace de
 * pago de un pedido pendiente y ve si se abrió o se pagó; la exportación y el borrado cubren lo nuevo.
 */
beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-11-18 10:00:00', 'America/Bogota'));
    Storage::fake(InboxMedia::DISK);
    config(['igr-messaging.meta.graph_version' => 'v99.0', 'igr-messaging.imagina_whats.url' => 'https://whats.test', 'igr.webhooks.allow_private_urls' => true,
        'igr-ai.media.transcription.provider' => 'local', 'igr-ai.enabled' => true, 'igr-ai.api_key' => 'sk-prueba']);
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->api = "/api/w/{$this->ws->publicId()}/inbox";
    $this->voice = FakeVoiceTranscriber::install()->says('Hola, quería saber si tienen el galón de pintura azul');
    $this->ai = FakeAiGateway::install();
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    Http::fake([
        'graph.test/v99.0/AUDIO-*' => Http::response(['url' => 'https://lookaside.test/file/audio', 'mime_type' => 'audio/ogg']),
        'graph.test/v99.0/IMG-*' => Http::response(['url' => 'https://lookaside.test/file/img', 'mime_type' => 'image/jpeg']),
        'lookaside.test/file/audio' => Http::response('OGG-NOTA-DE-VOZ', 200, ['Content-Type' => 'audio/ogg']),
        'lookaside.test/file/img' => Http::response('JPEG-COMPROBANTE', 200, ['Content-Type' => 'image/jpeg']),
        'graph.test/*' => Http::response(['messages' => [['id' => 'wamid.OUT'.Str::random(6)]]]),
        'whats.test/*' => Http::response(['data' => ['id' => 601, 'status' => 'queued']], 202),
    ]);
});

function lsMeta($test, array $message)
{
    $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [['field' => 'messages', 'value' => [
        'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '1111'],
        'contacts' => [['wa_id' => '573001234567', 'profile' => ['name' => 'Ana']]],
        'messages' => [$message + ['from' => '573001234567', 'timestamp' => (string) now()->getTimestamp()]],
    ]]]]]]);

    return $test->call('POST', '/webhooks/meta', [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'meta-app-secret'),
    ], $body);
}

function lsLast($test): Message
{
    return ($test->in)(fn () => Message::query()->where('direction', 'in')->orderByDesc('id')->firstOrFail());
}

function lsChat($test): Conversation
{
    return ($test->in)(fn () => Conversation::query()->where('contact_id', $test->contact->id)->latest('created_at')->firstOrFail());
}

it('transcribe la nota de voz, la lee como texto y respeta el cupo diario', function () {
    config(['igr-ai.media.daily_limit' => 1]);
    lsMeta($this, ['id' => 'wamid.V1', 'type' => 'audio', 'audio' => ['id' => 'AUDIO-1', 'mime_type' => 'audio/ogg; codecs=opus', 'voice' => true]])->assertOk();
    $message = lsLast($this);
    expect(MediaUnderstanding::state($message, MediaUnderstanding::TRANSCRIPT))->toMatchArray(['status' => 'done', 'text' => 'Hola, quería saber si tienen el galón de pintura azul', 'provider' => 'fake'])
        ->and($this->voice->calls)->toHaveCount(1)->and($this->voice->calls[0]['language'])->toBe('es')
        ->and(SharedContent::describe((array) $message->payload))->toBe('[Nota de voz] Hola, quería saber si tienen el galón de pintura azul');

    $c = lsChat($this);
    $last = collect($this->actingAs($this->owner)->getJson("{$this->api}/conversations/{$c->publicId()}")->assertOk()->json('messages'))->last();
    expect($last['transcript'])->toMatchArray(['status' => 'done', 'text' => 'Hola, quería saber si tienen el galón de pintura azul']);

    // La segunda del día pasa el cupo: queda sin transcribir con el motivo, y «Transcribir» la reintenta.
    lsMeta($this, ['id' => 'wamid.V2', 'type' => 'audio', 'audio' => ['id' => 'AUDIO-2', 'mime_type' => 'audio/ogg']])->assertOk();
    $second = lsLast($this);
    expect(MediaUnderstanding::state($second, MediaUnderstanding::TRANSCRIPT))->toMatchArray(['status' => 'failed', 'reason' => 'limit']);
    $attachment = ($this->in)(fn () => MessageAttachment::query()->where('message_id', $second->id)->sole());
    config(['igr-ai.media.daily_limit' => 5]);
    $this->voice->says('¿Y en color verde?');
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->actingAs($agent)->postJson("{$this->api}/attachments/{$attachment->publicId()}/understand")->assertNotFound();
    $this->actingAs($this->owner)->postJson("{$this->api}/attachments/{$attachment->publicId()}/understand")->assertStatus(202)->assertJsonPath('key', 'transcript');
    expect(MediaUnderstanding::state($second->fresh(), MediaUnderstanding::TRANSCRIPT))->toMatchArray(['status' => 'done', 'text' => '¿Y en color verde?']);
});

it('sin proveedor de transcripción la nota de voz no queda pendiente; si falla, dice el motivo', function () {
    config(['igr-ai.media.transcription.provider' => 'off']);
    lsMeta($this, ['id' => 'wamid.V3', 'type' => 'audio', 'audio' => ['id' => 'AUDIO-3', 'mime_type' => 'audio/ogg']])->assertOk();
    expect(MediaUnderstanding::state(lsLast($this), MediaUnderstanding::TRANSCRIPT))->toBeNull()->and($this->voice->calls)->toBe([]);

    config(['igr-ai.media.transcription.provider' => 'local']);
    $this->voice->failsWith('too_long');
    lsMeta($this, ['id' => 'wamid.V4', 'type' => 'audio', 'audio' => ['id' => 'AUDIO-4', 'mime_type' => 'audio/ogg']])->assertOk();
    expect(MediaUnderstanding::state(lsLast($this), MediaUnderstanding::TRANSCRIPT))->toMatchArray(['status' => 'failed', 'reason' => 'too_long']);
});

it('Imagina Whats: usa la transcripción que ya trae el proveedor sin volver a transcribir', function () {
    $account = ($this->in)(fn () => ChannelAccount::query()->create([
        'workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'imagina_whats', 'display_name' => 'Ventas', 'status' => 'active',
        'external_id' => '7', 'identity' => '+573105550000', 'config' => ['api_key' => 'iw-clave', 'wa_account_id' => '7', 'webhook_id' => '31', 'webhook_secret' => 'sec-iw'],
    ]));
    Http::fake(['media.whats.test/*' => Http::response('OGG-DE-IW', 200, ['Content-Type' => 'audio/ogg'])]);
    $body = json_encode(['event' => 'wa.message.received', 'id' => (string) Str::uuid(), 'sent_at' => now()->toIso8601String(), 'payload' => [
        'id' => 9201, 'type' => 'audio', 'body' => null, 'attachments' => [['url' => 'https://media.whats.test/v/2.ogg', 'mime' => 'audio/ogg', 'transcript' => 'Necesito dos galones para mañana']],
        'channel' => 'wa', 'direction' => 'in', 'from' => '+573001234567', 'to' => '+573105550000', 'status' => 'received', 'created_at' => now()->toIso8601String(),
    ]]);
    $this->call('POST', '/webhooks/imagina-whats/'.$account->publicId(), [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_X_WEBHOOK_SIGNATURE' => ImaginaWhatsSignature::sign($body, 'sec-iw'),
    ], $body)->assertOk();
    $message = lsLast($this);
    expect(MediaUnderstanding::state($message, MediaUnderstanding::TRANSCRIPT))->toMatchArray(['status' => 'done', 'text' => 'Necesito dos galones para mañana', 'provider' => 'imagina_whats'])
        ->and(trim((string) (((array) $message->payload)['text'] ?? '')))->toBe('')
        ->and($this->voice->calls)->toBe([]);
});

it('ve el comprobante: lo describe, deja la nota y avisa al equipo una vez, sin confirmarlo', function () {
    $this->ai->replyJson(['kind' => 'payment_receipt', 'description' => 'Comprobante de una transferencia por Nequi.',
        'receipt' => ['amount' => '$85.000', 'currency' => 'COP', 'reference' => 'M12345', 'date' => '18/11/2026', 'bank' => 'Nequi']]);
    lsMeta($this, ['id' => 'wamid.I1', 'type' => 'image', 'image' => ['id' => 'IMG-1', 'mime_type' => 'image/jpeg']])->assertOk();
    $message = lsLast($this);
    $vision = MediaUnderstanding::state($message, MediaUnderstanding::VISION);
    expect($vision)->toMatchArray(['status' => 'done', 'kind' => 'payment_receipt'])
        ->and($vision['receipt'])->toMatchArray(['amount' => '85000', 'currency' => 'COP', 'bank' => 'Nequi', 'reference' => 'M12345'])
        // La foto va a la IA como bloque de imagen, con la función económica.
        ->and($this->ai->requests[0]['request']->feature)->toBe('media_vision')
        ->and(json_encode($this->ai->requests[0]['request']->messages))->toContain('"type":"image"')
        ->and(SharedContent::describe((array) $message->payload))->toContain('comprobante de pago (sin verificar)');

    $c = lsChat($this);
    $notes = ($this->in)(fn () => ConversationNote::query()->where('conversation_id', $c->id)->get());
    expect($notes)->toHaveCount(1)->and($notes[0]->body)->toContain('Nequi')->and($notes[0]->body)->toContain('verifícalo en tu banco')
        ->and(($this->in)(fn () => ConversationEvent::query()->where('conversation_id', $c->id)->where('kind', 'payment_receipt')->count()))->toBe(1)
        ->and(($this->in)(fn () => Notice::query()->where('kind', 'inbox.payment_receipt')->where('user_id', $this->owner->id)->count()))->toBe(1);

    $last = collect($this->actingAs($this->owner)->getJson("{$this->api}/conversations/{$c->publicId()}")->assertOk()->json('messages'))->last();
    expect($last['vision'])->toMatchArray(['status' => 'done', 'kind' => 'payment_receipt'])->and($last['vision']['receipt']['amount'])->toBe('85000');

    // Con la visión apagada en la plataforma, una foto no se manda a la IA.
    config(['igr-ai.media.vision' => false]);
    lsMeta($this, ['id' => 'wamid.I2', 'type' => 'image', 'image' => ['id' => 'IMG-2', 'mime_type' => 'image/jpeg']])->assertOk();
    expect(MediaUnderstanding::state(lsLast($this), MediaUnderstanding::VISION))->toBeNull()->and($this->ai->requests)->toHaveCount(1);
});

it('manda el enlace de pago del pedido pendiente y la burbuja dice si se abrió o se pagó', function () {
    [$site] = $this->connectedSite($this->ws);
    lsMeta($this, ['id' => 'wamid.T1', 'type' => 'text', 'text' => ['body' => '¿Cómo pago mi pedido?']])->assertOk();
    $c = lsChat($this);
    $order = ($this->in)(fn () => Order::query()->create(['workspace_id' => $this->ws->id, 'site_id' => $site->id, 'external_id' => '1055', 'number' => '1055', 'contact_id' => $this->contact->id,
        'status' => 'pending', 'is_paid' => false, 'currency' => 'COP', 'subtotal' => '120000.00', 'total' => '120000.00', 'total_ws' => '120000.00', 'refunded' => '0.00']));
    // El enlace llega con `order.payment_pending`: solo HTTPS; se olvida al pagarse.
    ($this->in)(function () use ($order): void {
        OrderProjector::rememberPayUrl($order, 'order.payment_pending', ['pay_url' => 'javascript:alert(1)']);
        expect($order->fresh()->pay_url)->toBeNull();
        OrderProjector::rememberPayUrl($order, 'order.payment_pending', ['pay_url' => 'https://tienda.co/checkout/order-pay/1055/?key=wc_order_abc']);
    });
    $panel = $this->actingAs($this->owner)->getJson("{$this->api}/conversations/{$c->publicId()}/panel")->assertOk();
    expect(collect($panel->json('orders'))->firstWhere('id', $order->publicId())['can_pay'])->toBeTrue();

    $sent = $this->actingAs($this->owner)->postJson("{$this->api}/conversations/{$c->publicId()}/messages", [
        'type' => 'pending_payment', 'order_id' => $order->publicId(), 'client_id' => (string) Str::uuid(), 'keep_ai' => true,
    ])->assertSuccessful();
    $out = ($this->in)(fn () => Message::query()->where('direction', 'out')->orderByDesc('id')->firstOrFail());
    expect((string) ((array) $out->payload)['text'])->toContain('#1055')
        ->and(((array) $out->payload)['sell'])->toBe(['kind' => 'pending_payment', 'order' => $order->id])
        // «Responder yo»: la IA sigue encendida en el chat.
        ->and($c->fresh()->ai_hold)->toBeNull();

    expect(($this->in)(fn () => SellStatus::forMessages(collect([$out]))[$out->id]['status']))->toBe('sent');
    ($this->in)(fn () => DB::table('tracked_links')->where('message_id', $out->id)->update(['clicks' => 1, 'first_clicked_at' => now()]));
    expect(($this->in)(fn () => SellStatus::forMessages(collect([$out->fresh()]))[$out->id]['status']))->toBe('opened');
    ($this->in)(fn () => $order->forceFill(['is_paid' => true, 'status' => 'processing'])->save());
    expect(($this->in)(fn () => SellStatus::forMessages(collect([$out->fresh()]))[$out->id]['status']))->toBe('paid');

    // Un pedido pagado ya no ofrece el enlace.
    ($this->in)(fn () => OrderProjector::rememberPayUrl($order->fresh(), 'order.paid', []));
    $this->actingAs($this->owner)->postJson("{$this->api}/conversations/{$c->publicId()}/messages", [
        'type' => 'pending_payment', 'order_id' => $order->publicId(), 'client_id' => (string) Str::uuid(),
    ])->assertUnprocessable();
});

it('la exportación lleva lo que se entendió y el borrado se lleva notas, historia y avisos de sus chats', function () {
    $this->ai->replyJson(['kind' => 'payment_receipt', 'description' => 'Comprobante de Bancolombia.', 'receipt' => ['amount' => '50000', 'currency' => 'COP', 'reference' => null, 'date' => null, 'bank' => 'Bancolombia']]);
    lsMeta($this, ['id' => 'wamid.V9', 'type' => 'audio', 'audio' => ['id' => 'AUDIO-9', 'mime_type' => 'audio/ogg']])->assertOk();
    lsMeta($this, ['id' => 'wamid.I9', 'type' => 'image', 'image' => ['id' => 'IMG-9', 'mime_type' => 'image/jpeg']])->assertOk();
    $c = lsChat($this);

    $export = ($this->in)(fn () => app(ExportContactData::class)->handle($this->ws, $this->contact->fresh()));
    expect($export['media_understood'])->toHaveCount(2)
        ->and($export['media_understood'][0]['transcript'])->toBe('Hola, quería saber si tienen el galón de pintura azul')
        ->and($export['media_understood'][1]['seen'])->toMatchArray(['kind' => 'payment_receipt']);

    ($this->in)(fn () => app(DeleteContactData::class)->handle($this->ws, $this->contact->fresh()));
    expect(($this->in)(fn () => ConversationNote::query()->where('conversation_id', $c->id)->count()))->toBe(0)
        ->and(($this->in)(fn () => ConversationEvent::query()->where('conversation_id', $c->id)->count()))->toBe(0)
        ->and(($this->in)(fn () => Notice::query()->where('kind', 'inbox.payment_receipt')->count()))->toBe(0)
        ->and(($this->in)(fn () => Message::query()->where('contact_id', $this->contact->id)->count()))->toBe(0);
});

it('la revisión de la instalación dice cómo están las notas de voz y la vista de fotos', function () {
    $check = fn (string $key) => collect(app(InstallationDoctor::class)->run())->firstWhere('key', $key);
    config(['igr-ai.media.transcription.provider' => 'off', 'igr-ai.media.vision' => false]);
    expect($check('media.transcription')->status)->toBe('info')->and($check('media.transcription')->link)->toBe('pestana=ajustes&seccion=ai')
        ->and($check('media.vision')->status)->toBe('info');

    config(['igr-ai.media.transcription.provider' => 'api', 'igr-ai.media.transcription.api_url' => null]);
    expect($check('media.transcription')->status)->toBe('warning');
    config(['igr-ai.media.transcription.api_url' => 'https://voz.example.com/v1', 'igr-ai.media.transcription.api_key' => 'k']);
    expect($check('media.transcription')->status)->toBe('ok');

    config(['igr-ai.media.transcription.provider' => 'local', 'igr-predictions.ml.url' => 'http://ml.test', 'igr-predictions.ml.token' => 'tok',
        'igr-ai.media.transcription.local_model' => 'small']);
    $status = Http::response(['default' => 'base', 'models' => ['small' => ['state' => 'failed', 'error' => 'OSError: sin disco']]]);
    Http::fake(['ml.test/v1/transcribe/status' => function () use (&$status) {
        return $status;
    }]);
    expect($check('media.transcription')->status)->toBe('warning')->and($check('media.transcription')->items[0])->toContain('sin disco');
    $status = Http::response(['models' => ['small' => ['state' => 'ready']]]);
    expect($check('media.transcription')->status)->toBe('ok')->and($check('media.transcription')->title)->toContain('small');
    $status = Http::response([], 500);
    expect($check('media.transcription')->status)->toBe('warning');

    config(['igr-ai.media.vision' => true, 'igr-ai.enabled' => true, 'igr-ai.api_key' => 'sk-test']);
    expect($check('media.vision')->status)->toBe('ok');
});
