<?php

use App\Domain\Connections\Mail\ConnectionAlertMail;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\ChannelFault;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * Un canal que deja de enviar (0.77.0, modulos.md M07): la falla de la cuenta (la clave, el saldo, una sanción) deja el canal
 * «Con problemas» con el motivo en palabras y un aviso, los mensajes automáticos esperan en vez de perderse y el primer envío
 * bueno lo limpia. Las fallas de la persona y los tropiezos del proveedor no cuentan. Todo con respuestas simuladas.
 */

uses(MessagingFixtures::class);

beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-11-17 10:00:00', 'America/Bogota'));
    Mail::fake();
    Log::spy();
    $this->error = null; // [código, estado HTTP] que contesta Meta al enviar
    $this->canSend = 'BLOCKED';
    $this->sends = 0;
    Http::fake(['graph.test/*' => function (HttpRequest $r) {
        if (str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/messages')) {
            $this->sends++;

            return $this->error === null ? Http::response(['messages' => [['id' => 'wamid.OUT'.$this->sends]]])
                : Http::response(['error' => ['code' => $this->error[0], 'message' => 'Error de prueba con EAAB-token-de-prueba y 573001234567']], $this->error[1]);
        }

        return str_contains($r->url(), 'health_status') ? Http::response(['health_status' => ['can_send_message' => $this->canSend]])
            : Http::response(['success' => true, 'data' => [], 'display_phone_number' => '+57 300 0000000', 'quality_rating' => 'GREEN', 'platform_type' => 'CLOUD_API', 'status' => 'CONNECTED', 'id' => '1111']);
    }]);
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->api = "/api/w/{$this->ws->publicId()}";
});

/** Un aviso automático de WhatsApp a otra persona (así la frecuencia no estorba). */
function healthSend($test, string $key, string $source = 'system'): Message
{
    return ($test->in)(function () use ($test, $key, $source) {
        $phone = '+57310'.str_pad((string) abs(crc32($key) % 10000000), 7, '0', STR_PAD_LEFT);
        $contact = Contact::query()->create(['workspace_id' => $test->ws->id, 'first_name' => $key, 'country' => 'CO', 'phone' => $phone, 'phone_bidx' => BlindIndex::phone($test->ws->id, $phone)]);
        $result = app(MessageDispatcher::class)->dispatch(new OutboundMessage($test->ws->id, $contact->id, Channel::WhatsApp, MessageKind::Utility, $source, templateId: 'tpl_wa', idempotencyKey: $key));

        return Message::query()->findOrFail($result->messageId);
    });
}

function healthStatus($test, string $providerId, string $status, ?int $code = null): void
{
    $row = ['id' => $providerId, 'status' => $status, 'timestamp' => (string) now()->getTimestamp(), 'recipient_id' => '573001234567']
        + ($code !== null ? ['errors' => [['code' => $code, 'title' => 'Error de prueba']]] : []);
    $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [['field' => 'messages', 'value' => ['metadata' => ['phone_number_id' => '1111'], 'statuses' => [$row]]]]]]]);
    $test->call('POST', '/webhooks/meta', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'meta-app-secret')], $body)->assertOk();
}

function healthMails(string $state): int
{
    return Mail::sent(ConnectionAlertMail::class, fn (ConnectionAlertMail $m) => $m->state === $state)->count();
}

it('la clave rechazada deja el canal con problemas, avisa una vez, guarda los mensajes y el primer envío bueno lo limpia', function () {
    $this->error = [190, 401];
    $first = healthSend($this, 'uno');
    $second = healthSend($this, 'dos');
    $third = healthSend($this, 'tres');
    expect($this->wa->refresh())->status->toBe('active')->problem->toBe(ChannelFault::AUTH)->problem_since->not->toBeNull();
    foreach ([$first, $second, $third] as $message) {
        expect($message->refresh())->status->toBe('deferred')->policy_reason->toBe('channel_problem')->deferred_until->not->toBeNull();
    }
    // El primero la descubre, el segundo prueba otra vez y el tercero ya no molesta a Meta.
    expect($this->sends)->toBe(2)->and(healthMails('problem'))->toBe(1)
        ->and(DB::table('notices')->where('workspace_id', $this->ws->id)->where('kind', 'connection.alert')->count())->toBe(1);

    // La tarjeta y el aviso de Conexiones dicen qué pasó y qué botón lo arregla.
    $row = collect($this->actingAs($this->owner)->getJson("{$this->api}/channels")->assertOk()->json('data'))->firstWhere('provider', 'meta_cloud');
    expect($row['problem'])->toMatchArray(['code' => 'auth', 'action' => 'token'])->and($row['problem']['message'])->toContain('Cambiar token');
    $alert = $this->actingAs($this->owner)->getJson("{$this->api}/connections/alerts")->assertOk()->json('data.0');
    expect($alert)->toMatchArray(['kind' => 'channel', 'state' => 'problem', 'action' => 'token', 'id' => $this->wa->publicId()]);

    // Ni la clave ni el teléfono quedan en los registros ni en lo que ve el dueño.
    Log::shouldNotHaveReceived('warning', fn (string $m, array $c = []) => str_contains(json_encode($c) ?: '', 'EAAB') || str_contains(json_encode($c) ?: '', '573001234567'));
    expect(json_encode([$row['problem'], $alert]))->not->toContain('EAAB')->not->toContain('573001234567');

    // Arreglado: sale lo que esperaba, una vez cada uno, y se avisa una vez que ya funciona.
    $this->error = null;
    $this->travel(16)->minutes();
    $this->artisan('igr:messages:requeue')->assertSuccessful();
    $this->artisan('igr:messages:requeue')->assertSuccessful();
    expect($this->wa->refresh())->problem->toBeNull()->send_failures->toBe(0)->alert_state->toBeNull();
    foreach ([$first, $second, $third] as $message) {
        expect($message->refresh()->status)->toBe('sent');
    }
    expect($this->sends)->toBe(5)->and(healthMails('problem_ok'))->toBe(1)->and(healthMails('problem'))->toBe(1);
    expect($this->actingAs($this->owner)->getJson("{$this->api}/connections/alerts")->json('data'))->toBe([]);
});

it('las fallas de la persona, de la plantilla y los tropiezos de Meta no son de la cuenta', function (int $code, int $status) {
    $this->error = [$code, $status];
    foreach (['a', 'b', 'c', 'd'] as $key) {
        healthSend($this, $key);
    }
    expect($this->wa->refresh())->problem->toBeNull()->send_failures->toBe(0)->and(healthMails('problem'))->toBe(0);
})->with(['sin WhatsApp' => [131026, 400], 'plantilla en pausa' => [132015, 400], 'caída de Meta' => [131000, 500], 'velocidad' => [130429, 429]]);

it('un aviso automático que Meta devuelve porque pausó la plantilla espera y sale cuando la reactiva', function () {
    $this->error = [132015, 400];
    $message = healthSend($this, 'pausada', 'flow');
    expect($message->refresh())->status->toBe('deferred')->policy_reason->toBe('template_problem')->deferred_until->not->toBeNull()
        ->and($this->wa->refresh()->problem)->toBeNull();
    $this->error = null;
    $this->travel(16)->minutes();
    $this->artisan('igr:messages:requeue')->assertSuccessful();
    expect($message->refresh()->status)->toBe('sent')->and($this->sends)->toBe(2);

    // Lo que ya no se arregla solo (desactivada) falla como siempre, y al día deja de esperar.
    $this->error = [132016, 400];
    expect(healthSend($this, 'desactivada', 'flow')->refresh()->status)->toBe('failed');
    $this->error = [132015, 400];
    $late = healthSend($this, 'tarde', 'flow');
    foreach (range(1, 3) as $_) {
        $this->travel(9)->hours();
        $this->artisan('igr:messages:requeue')->assertSuccessful();
    }
    expect($late->refresh()->status)->toBe('failed');
});

it('una falla que puede ser de un mensaje cuenta a la tercera seguida, y un envío bueno la borra', function () {
    $this->error = [10, 403];
    healthSend($this, 'a');
    healthSend($this, 'b');
    expect($this->wa->refresh())->problem->toBeNull()->send_failures->toBe(2);
    $this->error = null;
    healthSend($this, 'c');
    expect($this->wa->refresh()->send_failures)->toBe(0);
    $this->error = [10, 403];
    foreach (['d', 'e', 'f'] as $key) {
        healthSend($this, $key);
    }
    expect($this->wa->refresh())->problem->toBe(ChannelFault::PERMISSION)->and(healthMails('problem'))->toBe(1);
});

it('un envío bueno sin fallas anotadas no escribe en la cuenta', function () {
    healthSend($this, 'calentar');
    $writes = 0;
    DB::listen(function ($query) use (&$writes) {
        $writes += preg_match('/^\s*update\s+`?channel_accounts/i', $query->sql) === 1 ? 1 : 0;
    });
    healthSend($this, 'bueno');
    expect($writes)->toBe(0)->and($this->sends)->toBe(2);
});

it('Meta avisa después que no pudo cobrar: el mensaje vuelve a esperar y solo una entrega dice que ya funciona', function () {
    $message = healthSend($this, 'cobro');
    expect($message->status)->toBe('sent');
    healthStatus($this, 'wamid.OUT1', 'failed', 131042);
    expect($message->refresh())->status->toBe('deferred')->policy_reason->toBe('channel_problem')->provider_message_id->toBeNull()
        ->and($this->wa->refresh()->problem)->toBe(ChannelFault::BILLING)->and(healthMails('problem'))->toBe(1);

    // Meta lo vuelve a aceptar, que no prueba nada: sigue con problemas hasta que alguno llega.
    $this->travel(16)->minutes();
    $this->artisan('igr:messages:requeue')->assertSuccessful();
    expect($message->refresh())->status->toBe('sent')->provider_message_id->toBe('wamid.OUT2')->and($this->wa->refresh()->problem)->toBe(ChannelFault::BILLING);
    healthStatus($this, 'wamid.OUT2', 'delivered');
    expect($message->refresh()->status)->toBe('delivered')->and($this->wa->refresh()->problem)->toBeNull()->and(healthMails('problem_ok'))->toBe(1);
});

it('«Comprobar conexión» y la revisión de cada hora le preguntan a Meta si ya puede enviar', function () {
    $message = healthSend($this, 'cobro');
    healthStatus($this, 'wamid.OUT1', 'failed', 131042);
    $this->actingAs($this->owner)->postJson("{$this->api}/channels/{$this->wa->publicId()}/sync")->assertOk()->assertJsonPath('data.problem.code', 'billing');
    $this->artisan('igr:whatsapp:numbers')->assertSuccessful();
    expect($this->wa->refresh()->problem)->toBe(ChannelFault::BILLING);

    $this->canSend = 'AVAILABLE';
    $this->artisan('igr:whatsapp:numbers')->assertSuccessful();
    expect($this->wa->refresh()->problem)->toBeNull()->and($message->refresh()->deferred_until->lessThanOrEqualTo(now()))->toBeTrue();
});

it('un mensaje no espera para siempre: al día queda fallido con su motivo', function () {
    $this->error = [190, 401];
    $message = healthSend($this, 'viejo');
    $this->travel(12)->hours();
    $this->artisan('igr:messages:requeue')->assertSuccessful();
    expect($message->refresh()->status)->toBe('deferred');
    $this->travel(13)->hours();
    $this->artisan('igr:messages:requeue')->assertSuccessful();
    expect($message->refresh())->status->toBe('failed')->error_code->toBe('190')->failed_reason->not->toBeNull();
});

it('un correo SMTP con la contraseña cambiada: «Comprobar conexión» lo vuelve a intentar', function () {
    $smtp = ($this->in)(fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'email', 'provider' => 'smtp', 'display_name' => 'SMTP', 'status' => 'active', 'external_id' => 'smtp.test',
        'config' => ['host' => 'smtp.test', 'username' => 'u', 'password' => 'p']]));
    $smtp->forceFill(['problem' => ChannelFault::AUTH, 'problem_since' => now(), 'send_failures' => 1])->save();
    $this->actingAs($this->owner)->postJson("{$this->api}/channels/{$smtp->publicId()}/sync")->assertOk()->assertJsonPath('data.problem', null);

    // Y cambiar la clave también lo da por arreglado.
    $smtp->refresh()->forceFill(['problem' => ChannelFault::AUTH, 'problem_since' => now(), 'send_failures' => 1])->save();
    $smtp->mergeConfig(['password' => 'nueva']);
    $smtp->save();
    expect($smtp->refresh())->problem->toBeNull()->send_failures->toBe(0);
});

it('la bandeja dice por qué el número no está enviando, y lo que se escribe a mano falla al momento con el motivo', function () {
    $chat = ($this->in)(fn () => Conversation::query()->create(['workspace_id' => $this->ws->id, 'channel_account_id' => $this->wa->id, 'contact_id' => $this->contact->id, 'status' => 'open', 'last_inbound_at' => now(), 'window_expires_at' => now()->addDay()]));
    $detail = fn () => $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations/{$chat->publicId()}")->assertOk()->json('account.problem');
    expect($detail())->toBeNull();
    $this->error = [190, 401];
    $reply = ($this->in)(fn () => Message::query()->findOrFail(app(MessageDispatcher::class)->dispatch(new OutboundMessage($this->ws->id, $this->contact->id, Channel::WhatsApp, MessageKind::Service, 'inbox', context: ['text' => 'Hola'], channelAccountId: $this->wa->id))->messageId));
    expect($reply->status)->toBe('failed')->and($detail())->toMatchArray(['templates_only' => false])->and($detail()['message'])->toContain('Cambiar token');
});

it('cada proveedor dice cuándo la falla es de la cuenta', function (string $provider, string $code, ?string $fault) {
    expect(ChannelFault::fromCode($provider, $code))->toBe($fault);
})->with([
    ['imagina_whats', 'unauthenticated', 'auth'], ['imagina_whats', 'insufficient_credits', 'billing'], ['imagina_whats', 'wa_account_unavailable', 'phone'], ['imagina_whats', 'not_on_whatsapp', null],
    ['imagina_whats', 'recipient_blocked', null], ['zender', '401', 'auth'], ['smtp', 'smtp_535', 'auth'], ['smtp', 'smtp_550', null], ['ses', 'SendingPausedException', 'blocked'],
    ['twilio', '20003', 'auth'], ['twilio', '21610', null], ['bulkgate', 'low_credit', 'billing'], ['meta_messenger', '190', 'auth'], ['meta_instagram', '551', null], ['meta_cloud', '130497', null],
]);
