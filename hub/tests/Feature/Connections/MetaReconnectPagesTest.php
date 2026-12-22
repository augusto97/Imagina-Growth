<?php

use App\Domain\Capture\Models\LeadAdSource;
use App\Domain\Connections\Jobs\RenewMetaPages;
use App\Domain\Connections\Models\OAuthConnection;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Connections\Support\ConnectionFixtures;

/*
 * Volver a conectar Meta (0.77.0, modulos.md M07 y M15): las páginas de Messenger, las cuentas de Instagram y los formularios
 * de clientes potenciales que ya usaban la conexión toman su token nuevo y se vuelven a suscribir, sin elegirlas otra vez.
 */

uses(ConnectionFixtures::class);

beforeEach(function () {
    $this->setUpConnections();
    $this->in = fn (Closure $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->pages = ['55501' => 'EAAP-uno-nuevo', '55502' => 'EAAP-dos-nuevo'];
    $this->pageDown = false;
    Http::fake(['graph.test/*' => function (Request $r) {
        $path = preg_replace('#^/v[\d.]+/#', '', (string) parse_url($r->url(), PHP_URL_PATH));
        $page = substr($path, 0, 5);

        return match (true) {
            $path === 'oauth/access_token' => Http::response(['access_token' => 'EAAsys-nuevo', 'token_type' => 'bearer']),
            $path === 'debug_token' => Http::response($this->debugToken(['pages_show_list', 'pages_messaging', 'pages_manage_metadata', 'leads_retrieval'], ['pages_messaging' => array_keys($this->pages)])),
            $path === 'me' => Http::response(['id' => '777', 'name' => 'Pinturas La 14 SAS']),
            $path === '55501' && $this->pageDown => throw new ConnectionException('cURL error 28'),
            // La página que no se marcó al volver a autorizar.
            ! isset($this->pages[$page]) => Http::response(['error' => ['message' => '(#200) The permission pages_messaging was not granted', 'code' => 200]], 403),
            str_ends_with($path, '/subscribed_apps') => Http::response($r->method() === 'GET' ? ['data' => []] : ['success' => true]),
            default => Http::response(['id' => $page, 'name' => 'Página '.$page, 'access_token' => $this->pages[$page], 'instagram_business_account' => ['id' => '17'.$page, 'username' => 'pinturas']]),
        };
    }]);
    $this->authorize = function (): void {
        $state = $this->urlQuery((string) $this->actingAs($this->owner)->postJson("{$this->api}/connections/meta/start")->assertOk()->json('url'))['state'];
        $this->actingAs($this->owner)->get('/oauth/meta/callback?'.http_build_query(['state' => $state, 'code' => 'AQD']));
    };
    ($this->authorize)();
    $this->connection = OAuthConnection::withoutWorkspaceScope()->where('provider', 'meta')->sole();
    $page = fn (string $provider, string $id, array $more = []): ChannelAccount => ChannelAccount::query()->create($more + ['workspace_id' => $this->ws->id, 'channel' => $provider === 'meta_instagram' ? 'instagram' : 'messenger',
        'provider' => $provider, 'display_name' => 'Página '.$id, 'status' => 'active', 'external_id' => $provider === 'meta_instagram' ? '17'.$id : $id, 'oauth_connection_id' => $this->connection->id,
        'config' => ['page_id' => $id, 'page_access_token' => 'EAAP-viejo', 'comment_ai' => ['mode' => 'draft']] + ($provider === 'meta_instagram' ? ['ig_user_id' => '17'.$id] : [])]);
    ($this->in)(function () use ($page) {
        $this->messenger = $page('meta_messenger', '55501', ['last_error' => 'Session has expired', 'status' => 'error']);
        $this->instagram = $page('meta_instagram', '55501', ['status' => 'paused']);
        $this->left = $page('meta_messenger', '55509');
        $this->manual = $page('meta_messenger', '55502', ['oauth_connection_id' => null]);
        $this->leads = LeadAdSource::query()->create(['workspace_id' => $this->ws->id, 'platform' => LeadAdSource::META, 'external_id' => '55501', 'name' => 'Formularios', 'secret' => 'EAAP-viejo', 'status' => 'error', 'last_error' => 'Session has expired', 'oauth_connection_id' => $this->connection->id]);
        $this->leadsLeft = LeadAdSource::query()->create(['workspace_id' => $this->ws->id, 'platform' => LeadAdSource::META, 'external_id' => '55509', 'name' => 'Otra', 'secret' => 'EAAP-viejo', 'status' => 'active', 'oauth_connection_id' => $this->connection->id]);
    });
});

it('las páginas, Instagram y los formularios ya conectados toman su token nuevo y se vuelven a suscribir', function () {
    ($this->authorize)();
    foreach ([[$this->messenger, 'active'], [$this->instagram, 'paused']] as [$account, $status]) {
        $account->refresh();
        expect($account->credential('page_access_token'))->toBe('EAAP-uno-nuevo')->and($account->status)->toBe($status)->and($account->last_error)->toBeNull()
            ->and($account->config['comment_ai'])->toBe(['mode' => 'draft']);
    }
    $leads = $this->leads->fresh();
    expect($leads->secret)->toBe('EAAP-uno-nuevo')->and($leads->status)->toBe('active')->and($leads->last_error)->toBeNull()
        ->and($this->manual->fresh()->credential('page_access_token'))->toBe('EAAP-viejo');
    Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '55501/subscribed_apps') && $r->hasHeader('Authorization', 'Bearer EAAP-uno-nuevo') && str_contains((string) $r['subscribed_fields'], 'leadgen'));
    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '55502'));
});

it('la página que no quedó autorizada dice qué hacer y sigue con el token que tenía', function () {
    ($this->authorize)();
    $left = $this->left->fresh();
    expect($left->last_error)->toContain('no quedó autorizada')->toContain('deja marcada la página')->and($left->status)->toBe('active')
        ->and($left->credential('page_access_token'))->toBe('EAAP-viejo')
        ->and($this->leadsLeft->fresh()->last_error)->toContain('no quedó autorizada')->and($this->leadsLeft->fresh()->secret)->toBe('EAAP-viejo');
});

it('si Meta no responde no se marca como no autorizada: se intenta otra vez', function () {
    $this->pageDown = true;
    $job = (new RenewMetaPages($this->ws->id, $this->connection->id))->withFakeQueueInteractions();
    ($this->in)(fn () => app()->call([$job, 'handle']));
    $job->assertReleased(30);
    expect($this->messenger->fresh()->last_error)->toBe('Session has expired')->and($this->messenger->fresh()->credential('page_access_token'))->toBe('EAAP-viejo');

    $this->pageDown = false;
    ($this->in)(fn () => app()->call([new RenewMetaPages($this->ws->id, $this->connection->id), 'handle']));
    expect($this->messenger->fresh()->credential('page_access_token'))->toBe('EAAP-uno-nuevo');
});

it('«Comprobar conexión» de una página de un clic pide otra vez su token', function () {
    $this->actingAs($this->owner)->postJson("{$this->api}/channels/{$this->messenger->publicId()}/sync")->assertOk()->assertJsonPath('data.last_error', null)->assertJsonPath('data.status', 'active');
    expect($this->messenger->fresh()->credential('page_access_token'))->toBe('EAAP-uno-nuevo');
});

it('volver a conectar Meta quita «Con problemas» aunque el token sea el mismo; la página que no quedó autorizada lo conserva', function () {
    ($this->in)(function () {
        $this->messenger->mergeConfig(['page_access_token' => 'EAAP-uno-nuevo']);
        $this->messenger->forceFill(['status' => 'active'])->save();
        ChannelAccount::query()->whereKey([$this->messenger->id, $this->left->id])->update(['send_failures' => 3, 'problem' => 'permission', 'problem_since' => now()]);
    });
    ($this->authorize)();
    expect($this->messenger->fresh()->problem)->toBeNull()->and($this->messenger->fresh()->send_failures)->toBe(0)->and($this->left->fresh()->problem)->toBe('permission');
});
