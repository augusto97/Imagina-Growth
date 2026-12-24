<?php

use App\Domain\Consent\Models\ContactConsent;
use App\Domain\Inbox\Contracts\ConversationAgent;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Models\ConversationNote;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Features\Classifiers\AiInboundClassifier;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\OptOutWords;
use App\Domain\Messaging\Support\WebhookUrlToken;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * Qué da de baja (0.75.0, cumplimiento.md §5.1): solo una frase clara. Una dudosa la contesta la IA o una persona; si venía de
 * una promoción, la IA pregunta con naturalidad y al equipo le queda una nota.
 */

uses(MessagingFixtures::class);

beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-11-17 10:00:00', 'America/Bogota'));
    Http::fake(['graph.test/*' => Http::response(['messages' => [['id' => 'wamid.OUT']]])]);
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->status = fn (string $channel = 'whatsapp') => ($this->in)(fn () => ContactConsent::query()->where('contact_id', $this->contact->id)->where('channel', $channel)->value('status'));
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
});

function oowSays($test, string $text, string $id = 'wamid.IN1')
{
    $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [['field' => 'messages', 'value' => [
        'metadata' => ['phone_number_id' => '1111'], 'messages' => [['from' => '573001234567', 'id' => $id, 'timestamp' => (string) now()->getTimestamp(), 'type' => 'text', 'text' => ['body' => $text]]],
    ]]]]]]);

    return $test->call('POST', '/webhooks/meta', [], [], [], ['CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'meta-app-secret')], $body)->assertOk();
}

/** Lo último que se le mandó por ese canal. */
function oowSent($test, ChannelAccount $account, string $kind): void
{
    ($test->in)(fn () => (new Message)->forceFill(['workspace_id' => $test->ws->id, 'contact_id' => $test->contact->id, 'channel_account_id' => $account->id,
        'channel' => $account->channel->value, 'provider' => $account->provider, 'provider_message_id' => 'out-'.uniqid(), 'direction' => 'out', 'kind' => $kind, 'source_type' => 'campaign',
        'source_id' => 'cmp_1', 'status' => 'sent', 'queued_at' => now()->subHour(), 'sent_at' => now()->subHour(), 'payload' => ['text' => 'Hoy 20 % en pinturas']])->save());
}

it('una frase clara da de baja, también dentro de un mensaje corto', function (string $text) {
    expect(OptOutWords::clear($text))->not->toBeNull()->and(OptOutWords::doubtful($text))->toBeFalse();
})->with(['baja', 'BAJA!!', 'Baja, por favor', 'darme de baja', 'quiero darme de baja', 'Hola, quiero darme de baja', 'Buenas tardes, quiero darme de baja de sus promociones por favor',
    'stop', 'STOP.', 'unsubscribe', 'No quiero más mensajes', 'no me escriban', 'Ya no me escriban más', 'no me envíen más', 'No me envíen más mensajes, gracias', 'cancelar suscripción',
    'No quiero recibir más correos', 'Buenas tardes, no me envíen correos por favor', 'no más correos', 'quiero darme de baja de su boletín']);

it('una dudosa no da de baja', function (string $text) {
    expect(OptOutWords::clear($text))->toBeNull()->and(OptOutWords::doubtful($text))->toBeTrue();
})->with(['no más', 'No más, gracias', 'para', 'parar', 'cancelar', 'eliminarme', 'borrarme', 'quiero darme de baja del plan del gimnasio', 'no me escriban hoy, estoy en reunión']);

it('una palabra de baja dentro de otra frase no es ni baja ni duda', function (string $text) {
    expect(OptOutWords::clear($text))->toBeNull()->and(OptOutWords::doubtful($text))->toBeFalse();
})->with(['talla baja', 'baja velocidad', '¿Tienen talla baja?', 'para mañana', 'quiero cancelar mi cita', 'eso no más', 'hola', '', '¿me baja el precio?']);

it('«Hola, quiero darme de baja» por WhatsApp revoca y confirma; «talla baja» y «no más, gracias» no', function () {
    oowSays($this, 'talla baja', 'wamid.A');
    oowSays($this, 'No más, gracias', 'wamid.B');
    expect(($this->status)())->toBe('granted')->and(($this->in)(fn () => Message::query()->where('direction', 'out')->count()))->toBe(0);
    oowSays($this, 'Hola, quiero darme de baja', 'wamid.C');
    expect(($this->status)())->toBe('revoked')
        ->and(($this->in)(fn () => Message::query()->where('direction', 'out')->sole()->payload['text']))->toContain('ya no te enviaremos promociones');
});

it('una dudosa después de una promoción deja una nota al equipo, una sola vez; después de otra cosa, no', function () {
    oowSent($this, $this->wa, 'utility');
    oowSays($this, 'cancelar', 'wamid.A');
    $notes = fn () => ($this->in)(fn () => ConversationNote::query()->pluck('body')->all());
    expect($notes())->toBe([]);

    $this->travel(2)->hours();
    oowSent($this, $this->wa, 'marketing');
    oowSays($this, 'no más', 'wamid.B');
    oowSays($this, 'para', 'wamid.C');
    expect($notes())->toHaveCount(1)->and($notes()[0])->toContain('promoción')->toContain('BAJA')
        ->and(($this->status)())->toBe('granted')
        ->and(($this->in)(fn () => Message::query()->where('provider_message_id', 'wamid.B')->sole()->payload['optout_doubt'] ?? null))->toBeTrue()
        ->and(($this->in)(fn () => Message::query()->where('provider_message_id', 'wamid.A')->sole()->payload['optout_doubt'] ?? null))->toBeNull();
});

it('la IA sí contesta una dudosa y sabe que venía de una promoción: pregunta y menciona BAJA', function () {
    oowSent($this, $this->wa, 'marketing');
    oowSays($this, 'no más');
    FakeMessageDispatcher::install();
    $ai = FakeAiGateway::install()->reply('¿Quieres dejar de recibir promociones? Si es así, escríbenos BAJA.');
    ($this->in)(function () {
        AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6, 'handoff_rules' => AgentSettings::defaultHandoff()]);
        $chat = Conversation::query()->sole();
        $chat->forceFill(['ai_mode' => 'auto'])->save();
        app(ConversationAgent::class)->onInbound($chat, Message::query()->where('direction', 'in')->sole());
        expect(AgentTurn::query()->sole()->status)->toBe('replied');
    });
    expect(json_encode($ai->requests[0]['request']->messages, JSON_UNESCAPED_UNICODE))->toContain('basta con escribir BAJA');
});

it('aunque el modelo la lea como baja, una dudosa suelta no lo es', function () {
    $ai = FakeAiGateway::install()->replyJson(['intent' => 'optout', 'sentiment' => 'negative', 'confidence' => 0.95]);
    $c = (new AiInboundClassifier($ai, new HeuristicInboundClassifier))->classify($this->ws->id, 'No más, gracias');
    expect($c->optOut())->toBeFalse()->and($c->intent)->toBe('other');
});

it('por SMS: la clara da de baja; la dudosa después de una promoción recibe un solo mensaje que dice cómo', function () {
    $sms = ($this->in)(fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'sms', 'provider' => 'infobip', 'display_name' => 'SMS', 'status' => 'active', 'is_default' => true,
        'external_id' => 'TIENDA', 'identity' => 'TIENDA', 'config' => ['base_url' => 'https://abc123.api.infobip.com', 'api_key' => 'clave-de-infobip-0123456789abcdef', 'from' => 'TIENDA']]));
    Http::fake(['*.api.infobip.com/*' => Http::response(['messages' => [['messageId' => 'x', 'status' => ['groupName' => 'PENDING']]]])]);
    $says = fn (string $id, string $text) => $this->postJson('/webhooks/infobip/'.$sms->publicId().'/'.WebhookUrlToken::for($sms),
        ['results' => [['messageId' => $id, 'from' => '573001234567', 'to' => 'TIENDA', 'text' => $text, 'receivedAt' => now()->toIso8601String()]]])->assertOk();
    $out = fn () => ($this->in)(fn () => Message::query()->where('direction', 'out')->where('source_type', 'system')->get()->map(fn (Message $m) => $m->payload['text'] ?? null)->all());

    oowSent($this, $sms, 'marketing');
    $says('s1', 'no más');
    $says('s2', 'para');
    expect(($this->status)('sms'))->toBe('granted')->and($out())->toHaveCount(1)->and($out()[0])->toContain('BAJA');
    $says('s3', 'BAJA');
    expect(($this->status)('sms'))->toBe('revoked')->and(($this->status)())->toBe('granted');
});
