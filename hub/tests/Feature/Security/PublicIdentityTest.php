<?php

use App\Domain\Consent\Models\ContactConsent;
use App\Domain\Contacts\Actions\CaptureContact;
use App\Domain\Contacts\Data\CaptureInput;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactIdentity;
use App\Domain\Identity\SiteToken;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\WebChat\ChatToken;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * 0.67.0, auditoría B1 y G2: con la clave pública del HTML nadie se apropia de un contacto. El navegador no declara correo,
 * teléfono ni cuenta; lo que alguien escribe en un formulario, el chat o el checkout no fusiona contactos, no le agrega
 * datos ni su navegador a otro y no le abre ni le revive canales; el chat sin su token nunca retoma la conversación de
 * otra persona.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->ws->forceFill(['country' => 'CO', 'settings' => ['early_capture' => true] + ($this->ws->settings ?? [])])->save();
    [$this->site, $this->secret] = $this->connectedSite($this->ws);
    $this->site->forceFill(['plugin_version' => '0.1.6'])->save();
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws->fresh(), $fn);
    // La víctima: una compradora con correo, teléfono, cuenta y su navegador (pedido firmado por el sitio).
    $this->postSigned($this->site, $this->secret, [$this->envelope($this->site, 'order.paid', ['order' => $this->orderSnapshot([
        'billing' => ['email' => 'ana@ejemplo.com', 'phone' => '300 123 4567'],
        'consents' => ['email_marketing' => false, 'whatsapp_marketing' => false],
    ])], ['identity' => ['anonymous_id' => 'aid-ana-00000001']])])->assertStatus(202);
    $this->runWorker();
    $this->ana = ($this->in)(fn () => Contact::query()->sole());
});

function pubIdBrowser($test, array $identity, array $context = []): TestResponse
{
    $event = $test->envelope($test->site, 'page.viewed', ['page_type' => 'home'], [
        'schema_version' => 2,
        'source' => ['type' => 'browser', 'sdk' => 'tracker/0.1.0'],
        'identity' => $identity,
        'context' => $context,
    ]);

    return $test->call('POST', '/v1/b', [], [], [], ['CONTENT_TYPE' => 'text/plain', 'HTTP_ORIGIN' => 'https://tienda.co', 'REMOTE_ADDR' => '181.50.9.9'],
        json_encode(['k' => $test->site->public_key, 'events' => [$event]]));
}

/** @return list<string> */
function pubIdIdentities($test, Contact $contact, string $type): array
{
    return ($test->in)(fn () => ContactIdentity::query()->where('contact_id', $contact->id)->where('type', $type)->pluck('value')->all());
}

function pubIdChat($test, array $body): TestResponse
{
    return $test->call('POST', '/p/'.$test->site->public_key.'/chat/messages', [], [], [], [
        'CONTENT_TYPE' => 'text/plain;charset=UTF-8', 'HTTP_ORIGIN' => 'https://tienda.co', 'REMOTE_ADDR' => '181.50.9.10', 'HTTP_USER_AGENT' => 'Mozilla/5.0',
    ], json_encode($body + ['client_id' => 'c-'.Str::lower((string) Str::ulid()), 'chat_token' => null, 'user_token' => null]));
}

it('el navegador no puede declarar el correo, el teléfono ni la cuenta de otra persona (regresión: ya lo frenaban el esquema y el worker)', function () {
    // _envelope.json (allOf, desde el contrato v1): un evento del navegador con correo o teléfono se rechaza entero.
    pubIdBrowser($this, ['anonymous_id' => 'aid-atacante-0001', 'email' => 'ana@ejemplo.com', 'phone' => '+573001234567'])
        ->assertStatus(202)->assertJsonPath('accepted', 0)->assertJsonPath('rejected.0.reason', 'envelope');
    // La cuenta sí pasa el esquema, pero el worker la ignora sin el token firmado del sitio (eventos.md §8).
    pubIdBrowser($this, ['anonymous_id' => 'aid-atacante-0002', 'customer_ref' => 'wc:77'], ['consent' => ['marketing' => true, 'source' => 'cmp']])
        ->assertStatus(202)->assertJsonPath('accepted', 1);
    $this->runWorker();

    expect($this->chRows($this->ws, "SELECT count() AS n FROM events WHERE workspace_id = {workspace_id:UInt32} AND event = 'page.viewed'")[0]['n'])->toBe(1);
    ($this->in)(function () {
        expect(pubIdIdentities($this, $this->ana, 'anonymous_id'))->toBe(['aid-ana-00000001'])
            ->and(Contact::query()->count())->toBe(1)
            ->and(ContactConsent::query()->where('channel', 'ads')->exists())->toBeFalse();
    });
});

it('un formulario con el correo de una persona y el teléfono de otra no las fusiona ni le abre el WhatsApp ajeno', function () {
    // Bruno: otro cliente con su propio teléfono.
    $this->postSigned($this->site, $this->secret, [$this->envelope($this->site, 'order.paid', ['order' => $this->orderSnapshot([
        'order_id' => '2', 'number' => '2', 'customer_ref' => 'wc:88',
        'billing' => ['first_name' => 'Bruno', 'email' => 'bruno@ejemplo.com', 'phone' => '310 555 0000'],
    ])])])->assertStatus(202);
    $this->runWorker();

    $result = ($this->in)(fn () => app(CaptureContact::class)->handle($this->ws->fresh(), $this->site, new CaptureInput(
        source: 'widget:prueba', email: 'ana@ejemplo.com', phone: '310 555 0000', firstName: 'Atacante', anonymousId: 'aid-atacante-0003',
        consents: ['whatsapp' => true], country: 'CO',
    )));

    ($this->in)(function () use ($result) {
        $bruno = Contact::query()->where('id', '!=', $this->ana->id)->sole();
        expect($result->contact->id)->toBe($this->ana->id)
            ->and(Contact::query()->whereNotNull('merged_into_id')->count())->toBe(0)
            ->and($this->ana->fresh()->first_name)->toBe('Ana')
            ->and(pubIdIdentities($this, $this->ana, 'phone_hash'))->toBe([BlindIndex::phone($this->ws->id, '+573001234567')])
            ->and(pubIdIdentities($this, $this->ana, 'anonymous_id'))->toBe(['aid-ana-00000001'])
            ->and(pubIdIdentities($this, $bruno, 'email_hash'))->toBe([BlindIndex::email($this->ws->id, 'bruno@ejemplo.com')])
            ->and($result->granted)->toBe([])
            ->and(ContactConsent::query()->where('channel', 'whatsapp')->where('status', 'granted')->exists())->toBeFalse();
    });
});

it('el formulario del sitio con el correo de otra persona no le pasa el navegador ni revive su baja', function () {
    ($this->in)(fn () => ContactConsent::query()->create([
        'workspace_id' => $this->ws->id, 'contact_id' => $this->ana->id, 'channel' => 'email', 'purpose' => 'marketing',
        'status' => 'revoked', 'source' => 'unsubscribe', 'revoked_at' => now()->subDay(),
    ]));
    $form = $this->envelope($this->site, 'form.submitted', [
        'form_plugin' => 'cf7', 'form_id' => '12', 'form_name' => 'Contacto', 'page_path' => '/contacto/',
        'fields' => ['email' => 'ana@ejemplo.com', 'phone' => '315 999 8877', 'first_name' => 'Otra'],
        'consents' => ['email_marketing' => true, 'whatsapp_marketing' => true],
    ], ['identity' => ['anonymous_id' => 'aid-atacante-0004']]);
    $this->postSigned($this->site, $this->secret, [$form])->assertStatus(202);
    $this->runWorker();

    ($this->in)(function () {
        expect(pubIdIdentities($this, $this->ana, 'anonymous_id'))->toBe(['aid-ana-00000001'])
            ->and(pubIdIdentities($this, $this->ana, 'phone_hash'))->toBe([BlindIndex::phone($this->ws->id, '+573001234567')])
            ->and($this->ana->fresh()->first_name)->toBe('Ana')
            ->and(ContactConsent::query()->where('channel', 'email')->value('status'))->toBe('revoked')
            ->and(ContactConsent::query()->where('channel', 'whatsapp')->exists())->toBeFalse();
    });
});

it('un formulario del sitio con un correo nuevo sí identifica al visitante y le da su consentimiento', function () {
    $form = $this->envelope($this->site, 'form.submitted', [
        'form_plugin' => 'cf7', 'form_id' => '12', 'form_name' => 'Contacto', 'page_path' => '/contacto/',
        'fields' => ['email' => 'carla@ejemplo.com', 'first_name' => 'Carla'], 'consents' => ['email_marketing' => true],
    ], ['identity' => ['anonymous_id' => 'aid-carla-000001']]);
    $this->postSigned($this->site, $this->secret, [$form])->assertStatus(202);
    $this->runWorker();

    ($this->in)(function () {
        $carla = Contact::query()->where('id', '!=', $this->ana->id)->sole();
        expect($carla->first_name)->toBe('Carla')
            ->and(pubIdIdentities($this, $carla, 'anonymous_id'))->toBe(['aid-carla-000001'])
            ->and(ContactConsent::query()->where('contact_id', $carla->id)->where('channel', 'email')->value('status'))->toBe('granted');
    });
});

it('la captura temprana del checkout con el correo de otra persona no le pasa el navegador (G2)', function () {
    $this->postSigned($this->site, $this->secret, [$this->envelope($this->site, 'checkout.contact_captured',
        ['has_email' => true, 'has_phone' => false, 'cart_token' => 'c_tok_atacante', 'checkout' => 'blocks'],
        ['schema_version' => 6, 'identity' => ['email' => 'ana@ejemplo.com', 'anonymous_id' => 'aid-atacante-0005'], 'context' => ['page_type' => 'checkout', 'currency' => 'COP']],
    )])->assertStatus(202);
    $this->runWorker();

    expect($this->chRows($this->ws, "SELECT count() AS n FROM events WHERE workspace_id = {workspace_id:UInt32} AND event = 'checkout.contact_captured'")[0]['n'])->toBe(1)
        ->and(pubIdIdentities($this, $this->ana, 'anonymous_id'))->toBe(['aid-ana-00000001']);
});

it('el chat sin su token no retoma la conversación de una persona con datos aunque llegue con su navegador', function () {
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    $api = "/api/w/{$this->ws->publicId()}";
    $widget = $this->actingAs($this->owner)->postJson("{$api}/onsite/widgets", ['name' => 'Chat', 'kind' => 'web_chat'])->assertCreated()->json('id');
    $this->actingAs($this->owner)->postJson("{$api}/onsite/widgets/{$widget}/activate")->assertOk();

    // Ana escribe con su sesión del sitio y deja su conversación.
    $session = SiteToken::sign($this->secret, ['ref' => 'wc:77', 'site' => $this->site->publicId(), 'exp' => time() + 3600]);
    $first = pubIdChat($this, ['aid' => 'aid-ana-00000001', 'widget_id' => $widget, 'user_token' => $session, 'text' => 'Mi pedido 1234 a la calle 5'])->assertCreated();
    $anaChat = ChatToken::verify($this->site, $first->json('chat_token'))['cnv'];
    ($this->in)(fn () => expect(Conversation::query()->whereKey(substr($anaChat, 4))->value('contact_id'))->toBe($this->ana->id));

    // Otro con el mismo navegador (o un enlace reenviado) y sin el token de Ana.
    $other = pubIdChat($this, ['aid' => 'aid-ana-00000001', 'widget_id' => $widget, 'text' => '¿Qué compré?'])->assertCreated();
    $otherChat = ChatToken::verify($this->site, $other->json('chat_token'))['cnv'];

    expect($otherChat)->not->toBe($anaChat);
    ($this->in)(function () use ($otherChat) {
        $conversation = Conversation::query()->whereKey(substr($otherChat, 4))->sole();
        expect($conversation->contact_id)->not->toBe($this->ana->id)
            ->and(Message::query()->where('conversation_id', $conversation->id)->get()->map(fn (Message $m) => $m->payload['text'] ?? null)->all())->toBe(['¿Qué compré?']);
    });
    $poll = $this->call('GET', '/p/'.$this->site->public_key.'/chat/messages?t='.urlencode((string) $other->json('chat_token')), [], [], [], ['HTTP_ORIGIN' => 'https://tienda.co', 'REMOTE_ADDR' => '181.50.9.10'])
        ->assertOk();
    expect(json_encode($poll->json()))->not->toContain('calle 5');
});
