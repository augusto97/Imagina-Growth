<?php

use App\Domain\Consent\Models\ContactConsent;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Email\MailgunSignature;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Models\Suppression;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Messaging\Support\ApiEmailFixtures;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * Correo por API (0.58.0) entre espacios de trabajo: la cuenta de Brevo, Mailgun, Postmark, Resend o SendGrid de A, su
 * URL de avisos, sus credenciales y sus mensajes son solo de A. El mismo ID del proveedor en B no se toca, las
 * credenciales de B no abren la URL de A y las rutas del panel no dejan ver ni cambiar la cuenta de otro.
 */

uses(MessagingFixtures::class, ApiEmailFixtures::class);

beforeEach(function () {
    $this->setUpMessaging(); // espacio A con Ana
    $this->sendGridKeys();
    $this->travelTo(CarbonImmutable::parse('2026-11-17 10:00:00', 'America/Bogota'));
    $this->ownerB = $this->userWith2fa();
    $this->wsB = $this->workspaceFor($this->ownerB, 'Tienda B');
    $this->wsB->forceFill(['country' => 'CO', 'timezone' => 'America/Bogota'])->save();
    $this->anaB = app(CurrentWorkspace::class)->run($this->wsB, fn () => Contact::query()->create([
        'workspace_id' => $this->wsB->id, 'first_name' => 'Ana', 'country' => 'CO',
        'email' => 'ana@ejemplo.com', 'email_bidx' => BlindIndex::email($this->wsB->id, 'ana@ejemplo.com'),
    ]));
});

it('el aviso de la cuenta de A no toca el mensaje de B con el mismo ID del proveedor ni suprime en B', function () {
    $a = $this->apiAccount('postmark');
    $b = $this->apiAccount('postmark', ['webhook_user' => 'igr-b', 'webhook_password' => 'clave-aviso-de-b'], ws: $this->wsB);
    $mine = $this->apiSent($a, 'pm-compartido');
    $theirs = $this->apiSent($b, 'pm-compartido', contactId: $this->anaB->id);
    $iso = now()->toIso8601String();

    $this->apiHook($a, ['RecordType' => 'Bounce', 'Type' => 'HardBounce', 'MessageID' => 'pm-compartido', 'Email' => 'ana@ejemplo.com', 'BouncedAt' => $iso])->assertOk();
    expect(Message::withoutWorkspaceScope()->findOrFail($mine->id)->status)->toBe('bounced')
        ->and(Message::withoutWorkspaceScope()->findOrFail($theirs->id)->status)->toBe('sent')
        ->and(Suppression::withoutWorkspaceScope()->where('workspace_id', $this->ws->id)->count())->toBe(1)
        ->and(Suppression::withoutWorkspaceScope()->where('workspace_id', $this->wsB->id)->count())->toBe(0);

    // Las credenciales del aviso de B no abren la URL de la cuenta de A.
    $this->call('POST', '/webhooks/email/postmark/'.$a->publicId(), [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Basic '.base64_encode('igr-b:clave-aviso-de-b')],
        (string) json_encode(['RecordType' => 'Delivery', 'MessageID' => 'pm-compartido', 'DeliveredAt' => $iso]))->assertStatus(401);
});

it('la firma de una cuenta de B no vale en la URL de A, y el mismo token de Mailgun se recuerda por cuenta', function () {
    $a = $this->apiAccount('mailgun');
    $b = $this->apiAccount('mailgun', ['signing_key' => 'firma-de-b-123456'], ws: $this->wsB);
    $this->apiSent($a, 'mg-1');
    $this->apiSent($b, 'mg-1', contactId: $this->anaB->id);
    $event = ['event-data' => ['event' => 'delivered', 'timestamp' => now()->getTimestamp(), 'message' => ['headers' => ['message-id' => 'mg-1']]]];
    $signedByB = $event + ['signature' => MailgunSignature::sign('firma-de-b-123456', str_repeat('t', 50))];
    $this->call('POST', '/webhooks/email/mailgun/'.$a->publicId(), [], [], [], ['CONTENT_TYPE' => 'application/json'], (string) json_encode($signedByB))->assertStatus(401);
    $this->call('POST', '/webhooks/email/mailgun/'.$b->publicId(), [], [], [], ['CONTENT_TYPE' => 'application/json'], (string) json_encode($signedByB))->assertOk();
    // El mismo token en la cuenta de A (firmado con la llave de A) no choca con el de B: la caché va por espacio y cuenta.
    $this->apiHook($a, $event, ['token' => str_repeat('t', 50)])->assertOk();
    expect(Message::withoutWorkspaceScope()->where('provider_message_id', 'mg-1')->pluck('status')->unique()->values()->all())->toBe(['delivered']);
});

it('la baja de Postmark que avisa la cuenta de A solo revoca a la persona de A, aunque traiga el mensaje de B', function () {
    $a = $this->apiAccount('postmark');
    $b = $this->apiAccount('postmark', ['webhook_user' => 'igr-b', 'webhook_password' => 'clave-aviso-de-b'], ws: $this->wsB);
    $this->grant($this->anaB, 'email');
    $this->apiSent($b, 'pm-de-b', contactId: $this->anaB->id);
    $consent = fn ($ws, $contact) => app(CurrentWorkspace::class)->run($ws, fn () => ContactConsent::query()->where('contact_id', $contact->id)->where('channel', 'email')->value('status'));

    $this->apiHook($a, ['RecordType' => 'SubscriptionChange', 'MessageID' => 'pm-de-b', 'Recipient' => 'ana@ejemplo.com', 'Origin' => 'Recipient',
        'SuppressSending' => true, 'SuppressionReason' => 'ManualSuppression', 'ChangedAt' => now()->toIso8601String()])->assertOk();
    expect($consent($this->ws, $this->contact))->toBe('revoked')
        ->and($consent($this->wsB, $this->anaB))->toBe('granted')
        ->and($this->chRows($this->wsB, 'SELECT event FROM events WHERE workspace_id = {workspace_id:UInt32} AND event = {e:String}', ['e' => 'message.unsubscribed']))->toBe([]);
});

it('desde B no se ve, comprueba, verifica ni cambia la cuenta de correo por API de A', function () {
    Http::fake();
    $a = $this->apiAccount('resend', ['sending_only' => true, 'webhook_secret' => null]);
    $api = "/api/w/{$this->wsB->publicId()}";
    $this->actingAs($this->ownerB)->getJson("{$api}/channels/{$a->publicId()}/dns")->assertNotFound();
    $this->actingAs($this->ownerB)->postJson("{$api}/channels/{$a->publicId()}/sync")->assertNotFound();
    $this->actingAs($this->ownerB)->postJson("{$api}/channels/{$a->publicId()}/webhook-secret", ['secret' => $this::RESEND_SECRET])->assertNotFound();
    $this->actingAs($this->ownerB)->postJson("{$api}/channels/{$a->publicId()}/test", ['to' => 'b@tienda-b.co'])->assertNotFound();
    $list = $this->actingAs($this->ownerB)->getJson("{$api}/channels")->assertOk();
    expect(collect($list->json('data'))->pluck('id')->all())->not->toContain($a->publicId());
    expect(ChannelAccount::withoutWorkspaceScope()->findOrFail($a->id)->credential('webhook_secret'))->toBeNull();
    Http::assertNothingSent();

    // Y quien es de A no entra al espacio de B para tocarla (el espacio ajeno no existe para él).
    $this->actingAs($this->owner)->postJson("{$api}/channels/{$a->publicId()}/sync")->assertNotFound();
});

it('conectar en B deja la cuenta en B, con su propia URL de avisos', function () {
    $this->apiMailDns();
    Http::fake([
        'api.brevo.com/v3/account' => Http::response(['email' => 'b@tienda-b.co']),
        'api.brevo.com/v3/webhooks' => Http::response(['id' => 7], 201),
        'api.brevo.com/v3/senders/domains/*' => Http::response(['verified' => true, 'authenticated' => true]),
    ]);
    $res = $this->actingAs($this->ownerB)->postJson("/api/w/{$this->wsB->publicId()}/channels/email/api", [
        'provider' => 'brevo', 'api_key' => 'xkeysib-clave-de-b-123', 'from_email' => 'hola@tienda-b.co', 'from_name' => 'Tienda B',
    ])->assertCreated();
    $account = ChannelAccount::withoutWorkspaceScope()->where('provider', 'brevo')->sole();
    expect($account->workspace_id)->toBe($this->wsB->id)
        ->and($res->json('webhook.url'))->toBe('https://go.test/webhooks/email/brevo/'.$account->publicId())
        ->and(app(CurrentWorkspace::class)->run($this->ws, fn () => ChannelAccount::query()->where('provider', 'brevo')->count()))->toBe(0);
});
