<?php

use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Forms\Models\WaForm;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * Volver a conectar un número o una página (0.77.0, modulos.md M07): es la misma cuenta, con su historial, sus reglas y sus
 * ajustes; solo cambian los identificadores y el token. «Comprobar conexión» vuelve a suscribir y solo quita el aviso si quedó
 * suscrita, y una conexión a mano cambia su token en la tarjeta.
 */

uses(MessagingFixtures::class);

beforeEach(function () {
    $this->setUpMessaging();
    $this->api = '/api/w/'.$this->ws->publicId();
    config(['igr-connections.meta.app_id' => '1234']);
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    // Lo que responde Meta: `$this->meta['ruta']` manda; si no, el número o la página con lo de siempre.
    $this->meta = [];
    $this->numbers = ['11111' => '+57 300 9998877', '11112' => '+57 300 9998877', '11119' => '+57 311 0000000'];
    Http::fake(['graph.test/*' => function (Request $r) {
        $path = preg_replace('#^/v[\d.]+/#', '', (string) parse_url($r->url(), PHP_URL_PATH));
        $answer = $this->meta[$r->method().' '.$path] ?? $this->meta[$path] ?? null;
        if ($answer !== null) {
            return $answer instanceof Closure ? $answer($r) : Http::response(...$answer);
        }

        return match (true) {
            str_ends_with($path, '/subscribed_apps') => Http::response($r->method() === 'GET' ? ['data' => [['whatsapp_business_api_data' => ['id' => '1234']], ['id' => '1234', 'subscribed_fields' => ['messages', 'messaging_postbacks', 'message_deliveries', 'message_reads', 'feed', 'leadgen']]]] : ['success' => true]),
            str_ends_with($path, '/message_templates') => Http::response(['data' => [['id' => '77', 'name' => 'nueva', 'language' => 'es', 'category' => 'UTILITY', 'status' => 'APPROVED', 'components' => []]]]),
            isset($this->numbers[$path]) => Http::response(['display_phone_number' => $this->numbers[$path], 'verified_name' => 'Pinturas en Meta', 'quality_rating' => 'GREEN', 'platform_type' => 'CLOUD_API', 'status' => 'CONNECTED']),
            $path === '55512' => Http::response(str_contains($r->url(), 'fields=access_token') ? ['id' => '55512'] : ['id' => '55512', 'name' => 'Página en Meta', 'instagram_business_account' => ['id' => '17845', 'username' => 'pinturas']]),
            default => Http::response(['error' => ['message' => 'Unsupported get request', 'code' => 100]], 400),
        };
    }]);
    $this->calling = ['enabled' => true, 'icon' => true];
    ($this->in)(fn () => $this->wa->forceFill(['identity' => '+57 300 9998877', 'external_id' => '11111', 'display_name' => 'Ventas',
        'config' => ['waba_id' => '22222', 'phone_number_id' => '11111'] + $this->wa->config + ['calling' => $this->calling, 'two_step_pin' => '123456']])->save());
    $this->manual = fn (string $phone = '11111', string $waba = '22222', array $more = []) => $this->actingAs($this->owner)->postJson("{$this->api}/channels/whatsapp/manual",
        $more + ['waba_id' => $waba, 'phone_number_id' => $phone, 'access_token' => 'EAAB-nuevo-'.str_repeat('n', 20)]);
    $this->fresh = fn (ChannelAccount $a): ChannelAccount => ChannelAccount::withoutWorkspaceScope()->findOrFail($a->id);
});

it('desconectar y volver a conectar el número a mano usa la misma cuenta, con sus chats y sus ajustes', function () {
    $chat = ($this->in)(fn () => Conversation::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel_account_id' => $this->wa->id, 'status' => 'open']));
    $this->actingAs($this->owner)->deleteJson("{$this->api}/channels/{$this->wa->publicId()}")->assertOk();
    $gone = ($this->fresh)($this->wa);
    // Los ajustes se guardan para cuando vuelva; ningún token.
    expect($gone->status)->toBe('disconnected')->and($gone->removed_at)->not->toBeNull()
        ->and($gone->config)->toEqual(['waba_id' => '22222', 'phone_number_id' => '11111', 'calling' => $this->calling, 'two_step_pin' => '123456']);

    ($this->manual)()->assertCreated()->assertJsonPath('data.id', $this->wa->publicId())->assertJsonPath('data.display_name', 'Ventas')->assertJsonPath('data.is_default', true);
    $back = ($this->fresh)($this->wa);
    expect($back->status)->toBe('active')->and($back->removed_at)->toBeNull()->and($back->credential('access_token'))->toStartWith('EAAB-nuevo')
        ->and($back->config['calling'])->toBe($this->calling)->and($back->config['two_step_pin'])->toBe('123456')
        ->and($chat->fresh()->channel_account_id)->toBe($this->wa->id)
        ->and(ChannelAccount::withoutWorkspaceScope()->where('provider', 'meta_cloud')->count())->toBe(1);
});

it('volver a conectar el número que sigue conectado conserva los ajustes; si Meta no acepta el token, no cambia nada', function () {
    ($this->in)(fn () => $this->wa->forceFill(['config' => $this->wa->config + ['synced' => ['history' => 'x'], 'capi_dataset_id' => '900', 'reconnect' => ['since' => 1, 'at' => null]]])->save());
    $this->meta['11111'] = [['error' => ['message' => 'Invalid OAuth access token']], 401];
    ($this->manual)()->assertUnprocessable()->assertJsonValidationErrors('access_token');
    expect(($this->fresh)($this->wa)->credential('access_token'))->toBe('EAAB-token-de-prueba');

    $this->meta = [];
    ($this->manual)('11111', '22222', ['display_name' => 'Ventas Cali'])->assertCreated()->assertJsonPath('data.id', $this->wa->publicId())->assertJsonPath('data.display_name', 'Ventas Cali');
    expect(($this->fresh)($this->wa)->config)->toHaveKeys(['calling', 'synced', 'capi_dataset_id'])->not->toHaveKey('reconnect');
});

it('el mismo teléfono en otra cuenta de WhatsApp de Meta sigue siendo la misma cuenta, sin lo que era de la anterior', function () {
    [$old, $form] = ($this->in)(fn () => [
        WaTemplate::query()->create(['workspace_id' => $this->ws->id, 'channel_account_id' => $this->wa->id, 'name' => 'vieja', 'language' => 'es', 'category' => 'UTILITY', 'status' => 'APPROVED', 'components' => [], 'synced_at' => now()->subDay()]),
        WaForm::query()->create(['workspace_id' => $this->ws->id, 'channel_account_id' => $this->wa->id, 'kind' => 'form', 'fingerprint' => 'f1', 'meta_flow_id' => '9', 'status' => WaForm::PUBLISHED]),
    ]);
    ($this->in)(fn () => $this->wa->forceFill(['restriction' => ['blocks' => ['start' => null]]])->save());
    $this->actingAs($this->owner)->deleteJson("{$this->api}/channels/{$this->wa->publicId()}")->assertOk();
    ($this->manual)('11112', '33333')->assertCreated()->assertJsonPath('data.id', $this->wa->publicId());
    $back = ($this->fresh)($this->wa);
    expect($back->external_id)->toBe('11112')->and($back->config['waba_id'])->toBe('33333')->and($back->config)->not->toHaveKey('calling')->and($back->restriction)->toBeNull()
        ->and($old->fresh()->status)->toBe('DELETED')->and($form->fresh()->status)->toBe(WaForm::RETIRED)
        ->and(($this->in)(fn () => WaTemplate::query()->where('name', 'nueva')->value('status')))->toBe('APPROVED');

    // Otro teléfono es otra cuenta.
    $new = ($this->manual)('11119', '33333')->assertCreated();
    expect($new->json('data.id'))->not->toBe($this->wa->publicId())->and($new->json('data.display_name'))->toBe('Pinturas en Meta');
});

it('una página de Messenger vuelve a su misma cuenta con las respuestas a comentarios y la IA de comentarios', function () {
    $page = ($this->in)(fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => Channel::Messenger, 'provider' => 'meta_messenger', 'display_name' => 'Nuestra página', 'status' => 'active',
        'external_id' => '55512', 'config' => ['page_id' => '55512', 'page_access_token' => 'EAAP-viejo', 'comment_replies' => ['enabled' => true], 'comment_ai' => ['mode' => 'draft']]]));
    $connect = fn () => $this->actingAs($this->owner)->postJson("{$this->api}/channels/messenger", ['page_id' => '55512', 'page_access_token' => 'EAAP-nuevo-'.str_repeat('p', 20)]);
    foreach ([false, true] as $disconnected) {
        if ($disconnected) {
            $this->actingAs($this->owner)->deleteJson("{$this->api}/channels/{$page->publicId()}")->assertOk();
            expect(($this->fresh)($page)->config)->not->toHaveKey('page_access_token');
        }
        $connect()->assertCreated()->assertJsonPath('data.id', $page->publicId())->assertJsonPath('data.display_name', 'Nuestra página')->assertJsonPath('data.is_default', true);
        expect(($this->fresh)($page)->config)->toMatchArray(['page_access_token' => 'EAAP-nuevo-'.str_repeat('p', 20), 'comment_replies' => ['enabled' => true], 'comment_ai' => ['mode' => 'draft']]);
    }
});

it('una cuenta desconectada de otro negocio no se reutiliza', function () {
    $other = $this->workspaceFor($this->userWith2fa(), 'Otro negocio');
    $theirs = app(CurrentWorkspace::class)->run($other, fn () => ChannelAccount::query()->create(['workspace_id' => $other->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'Suyo', 'status' => 'disconnected',
        'external_id' => '11119', 'identity' => '+57 311 0000000', 'config' => ['calling' => ['enabled' => true]]]));
    $id = ($this->manual)('11119')->assertCreated()->json('data.id');
    expect($id)->not->toBe($theirs->publicId())->and(($this->fresh)($theirs)->status)->toBe('disconnected');
});

it('«Comprobar conexión» de WhatsApp vuelve a suscribir y deja el aviso si no quedó suscrita', function () {
    ($this->in)(fn () => $this->wa->forceFill(['last_error' => 'No llegan los mensajes'])->save());
    $sync = fn () => $this->actingAs($this->owner)->postJson("{$this->api}/channels/{$this->wa->publicId()}/sync");
    $this->meta['POST 22222/subscribed_apps'] = [['error' => ['message' => 'Missing permission']], 403];
    expect($sync()->assertOk()->json('data.last_error'))->toContain('no pudimos suscribir')->toContain('Missing permission');
    // El token es de otra app: lo que escriben llega allá.
    $this->meta = ['GET 22222/subscribed_apps' => [['data' => [['whatsapp_business_api_data' => ['id' => '99']]]]]];
    expect($sync()->assertOk()->json('data.last_error'))->toContain('otra app de Meta');

    $this->meta = [];
    expect($sync()->assertOk()->json('data.last_error'))->toBeNull();
    Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '22222/subscribed_apps') && $r->hasHeader('Authorization', 'Bearer EAAB-token-de-prueba'));

    // Un token que ya no sirve dice qué hacer; Meta caída, también.
    $this->meta['11111'] = [['error' => ['message' => 'Session has expired', 'code' => 190]], 401];
    expect($sync()->assertUnprocessable()->json('errors.account.0'))->toBe('Session has expired. Si sigue igual, toca «Cambiar token» y pega uno nuevo.');
    $this->meta['11111'] = fn () => throw new ConnectionException('cURL error 28');
    expect($sync()->assertUnprocessable()->json('errors.account.0'))->toStartWith('No pudimos comunicarnos con Meta')->not->toContain('cURL');
});

it('un número que Meta no activó conserva su motivo hasta que funciona en la API', function () {
    ($this->in)(fn () => $this->wa->forceFill(['status' => 'error', 'is_default' => false, 'last_error' => 'Meta no activó el número'])->save());
    $sync = fn () => $this->actingAs($this->owner)->postJson("{$this->api}/channels/{$this->wa->publicId()}/sync")->assertOk()->json('data');
    $this->meta['11111'] = [['display_phone_number' => '+57 300 9998877', 'platform_type' => 'NOT_APPLICABLE', 'status' => 'PENDING']];
    expect($sync())->toMatchArray(['status' => 'error', 'last_error' => 'Meta no activó el número']);
    $this->meta = [];
    expect($sync())->toMatchArray(['status' => 'active', 'last_error' => null, 'is_default' => true]);
});

it('«Comprobar conexión» de una página vuelve a suscribirla y no dice que está bien si Meta no la suscribió', function () {
    $page = ($this->in)(fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => Channel::Messenger, 'provider' => 'meta_messenger', 'display_name' => 'Página', 'status' => 'active',
        'external_id' => '55512', 'last_error' => 'No se pudo suscribir', 'config' => ['page_id' => '55512', 'page_access_token' => 'EAAP-viejo', 'comments' => ['subscribed_at' => '2026-10-01T00:00:00+00:00']]]));
    $sync = fn () => $this->actingAs($this->owner)->postJson("{$this->api}/channels/{$page->publicId()}/sync");
    $this->meta['POST 55512/subscribed_apps'] = [['error' => ['message' => 'Requires pages_manage_metadata']], 403];
    expect($sync()->assertOk()->json('data.last_error'))->toContain('no va a llegar a la bandeja')->toContain('pages_manage_metadata');
    $this->meta = [];
    expect($sync()->assertOk()->json('data.last_error'))->toBeNull()
        ->and(($this->fresh)($page)->config['comments']['subscribed_at'])->toBe('2026-10-01T00:00:00+00:00');
});

it('«Cambiar token»: lo prueba antes de guardarlo, vuelve a suscribir y nunca lo muestra ni lo registra', function () {
    $token = 'EAAB-otro-'.str_repeat('z', 24);
    $url = "{$this->api}/channels/{$this->wa->publicId()}/token";
    ($this->in)(fn () => $this->wa->forceFill(['status' => 'error', 'last_error' => 'Session has expired'])->save());
    $this->actingAs($this->addMember($this->ws, WorkspaceRole::Marketing, true))->postJson($url, ['access_token' => $token])->assertForbidden();

    $this->meta['11111'] = [['error' => ['message' => 'Invalid OAuth access token.']], 401];
    $bad = $this->actingAs($this->owner)->postJson($url, ['access_token' => $token])->assertUnprocessable()->assertJsonValidationErrors(['access_token' => 'Sigue guardado el de antes']);
    expect($bad->getContent())->not->toContain($token)->and(($this->fresh)($this->wa)->credential('access_token'))->toBe('EAAB-token-de-prueba');

    $this->meta = [];
    $ok = $this->actingAs($this->owner)->postJson($url, ['access_token' => $token])->assertOk()->assertJsonPath('warning', null);
    expect($ok->json('data'))->toMatchArray(['status' => 'active', 'last_error' => null, 'can_change_token' => true])->and($ok->getContent())->not->toContain($token)
        ->and(($this->fresh)($this->wa)->credential('access_token'))->toBe($token)->and(($this->fresh)($this->wa)->config['calling'])->toBe($this->calling)
        ->and((string) DB::table('channel_accounts')->where('id', $this->wa->id)->value('config'))->not->toContain($token)
        ->and((string) DB::table('audit_logs')->where('action', 'channel.token_changed')->value('changes'))->not->toContain($token)->toContain('meta_cloud');
    Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '22222/subscribed_apps') && $r->hasHeader('Authorization', 'Bearer '.$token));

    // Una de un clic no tiene token que pegar, y la de otro negocio no existe aquí.
    $other = $this->workspaceFor($this->owner, 'Otro negocio');
    $this->actingAs($this->owner)->postJson("/api/w/{$other->publicId()}/channels/{$this->wa->publicId()}/token", ['access_token' => $token])->assertNotFound();
    $this->actingAs($this->owner)->postJson("{$this->api}/channels/{$this->email->publicId()}/token", ['access_token' => $token])->assertUnprocessable();
});

it('«Cambiar token» de una página cambia el del usuario del sistema por el de la página', function () {
    $page = ($this->in)(fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => Channel::Instagram, 'provider' => 'meta_instagram', 'display_name' => '@pinturas', 'status' => 'active',
        'external_id' => '17845', 'config' => ['page_id' => '55512', 'ig_user_id' => '17845', 'page_access_token' => 'EAAP-viejo', 'comment_ai' => ['mode' => 'draft']]]));
    $this->meta['GET 55512'] = fn (Request $r) => Http::response(str_contains($r->url(), 'fields=access_token') ? ['access_token' => 'EAAP-de-la-pagina', 'id' => '55512'] : ['id' => '55512', 'name' => 'Página', 'instagram_business_account' => ['id' => '17845', 'username' => 'pinturas']]);
    $res = $this->actingAs($this->owner)->postJson("{$this->api}/channels/{$page->publicId()}/token", ['access_token' => 'EAAS-usuario-del-sistema-'.str_repeat('s', 10)])->assertOk();
    expect($res->json('data.last_error'))->toBeNull()->and($res->getContent())->not->toContain('EAAP-de-la-pagina')
        ->and(($this->fresh)($page)->config)->toMatchArray(['page_access_token' => 'EAAP-de-la-pagina', 'comment_ai' => ['mode' => 'draft']]);
});
