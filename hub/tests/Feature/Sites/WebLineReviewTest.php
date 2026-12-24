<?php

use App\Domain\Agency\Alerts\AlertStates;
use App\Domain\Agency\Alerts\AlertWords;
use App\Domain\Agency\Models\AgencyAlert;
use App\Domain\Onsite\Models\OnsiteWidget;
use App\Domain\Sites\Alerts\SiteAlerts;
use App\Domain\Sites\Jobs\ReviewWebLineJob;
use App\Domain\Sites\Mail\SiteAlertMail;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Models\WebInstall;
use App\Domain\Sites\Web\WebLine;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Agency\AgencyWorld;
use Tests\Support\WebPages;

/*
 * Si la línea desaparece (0.95.0, docs/diseno/en-cualquier-web.md §2.3): una mirada al día, y un aviso solo si estaba escrita en la página, ya no está
 * en dos seguidas, nadie abrió la web con ella desde entonces y el chat o un formulario funcionaban ahí. Prefijo: «rwl».
 */

beforeEach(function () {
    $this->travelTo(now()->startOfDay()->addHours(15));
    config(['app.url' => 'https://app.growth.test', 'igr.urls.ingest' => 'https://in.growth.test']);
    $this->owner = $this->userWith2fa();
    rwlWorks($this, $this->workspaceFor($this->owner, 'Ropa Demo'));
    Http::fake(['*' => function () {
        return $this->page instanceof Closure ? ($this->page)() : $this->page;
    }]);
    Mail::fake();
    Queue::fake([ReviewWebLineJob::class]);
});

/** La web de ese negocio, donde el código ya se vio escrito y funcionando. */
function rwlWorks(object $test, Workspace $ws): void
{
    $test->ws = $ws;
    $test->web = $test->scriptSite($ws, 'mitienda.com', 'shopify');
    $test->line = WebLine::code($test->web);
    app(CurrentWorkspace::class)->run($ws, fn () => WebInstall::for($test->web)->forceFill(['checked_at' => now(), 'last_check' => ['result' => 'works_html']])->sawLine($test->web, '/')->save());
    $test->web->forceFill(['script_seen_at' => now()->subHour()])->save();
    $test->page = WebPages::fake('shopify', $test->line);
}

function rwlInstall(object $test): WebInstall
{
    return app(CurrentWorkspace::class)->run($test->ws, fn () => WebInstall::query()->where('site_id', $test->web->id)->sole());
}

/** Pasa un día, hasta la hora de esa web: la revisión y, después, la salud de cada diez minutos. `$outage`: el hub vuelve de una caída. */
function rwlDay(object $test, bool $visit = false, bool $outage = false): void
{
    $test->travelTo(WebInstall::nextCheck($test->web->id)->addMinutes(3));
    if ($visit) {
        $test->web->refresh()->forceFill(['script_seen_at' => now()->subHours(2)])->save();
    }
    $before = Queue::pushed(ReviewWebLineJob::class)->count();
    $test->artisan('igr:sites:web-line')->assertSuccessful();
    foreach (Queue::pushed(ReviewWebLineJob::class)->slice($before) as $job) {
        app(CurrentWorkspace::class)->run($test->ws, fn () => app()->call([$job, 'handle']));
    }
    $outage ? Cache::forget('igr:sites:health:ran') : Cache::put('igr:sites:health:ran', 1, 3600);
    $test->artisan('igr:sites:health')->assertSuccessful();
    $test->web->refresh();
}

function rwlChat(object $test, string $status = 'active'): void
{
    app(CurrentWorkspace::class)->run($test->ws, fn () => OnsiteWidget::query()->create(['workspace_id' => $test->ws->id, 'name' => 'Chat', 'kind' => 'web_chat', 'status' => $status]));
}

function rwlMails(string $state): int
{
    return Mail::sent(SiteAlertMail::class, fn (SiteAlertMail $m): bool => $m->state === $state)->count();
}

it('mira cada web una vez al día, repartidas en el día, y si todo sigue bien no dice nada', function () {
    rwlChat($this);
    rwlDay($this);
    rwlDay($this);
    Queue::assertPushed(ReviewWebLineJob::class, 2);
    // Otra vuelta el mismo día no la repite.
    $this->artisan('igr:sites:web-line');
    Queue::assertPushed(ReviewWebLineJob::class, 2);
    expect(rwlInstall($this)->html_seen_at?->isToday())->toBeTrue()->and($this->web->status)->toBe(Site::STATUS_CONNECTED)
        ->and(WebInstall::nextCheck('01MAM43G2GSWX51F7W1EYRYY45')->format('H:i'))->not->toBe(WebInstall::nextCheck('01MAM43NJH52JYTKZ245KBMCFS')->format('H:i'));
    Mail::assertNothingSent();
});

it('avisa a la segunda revisión sin verla, con la causa de su plataforma, y otra vez cuando vuelve', function () {
    rwlChat($this);
    $this->page = WebPages::fake('shopify');
    rwlDay($this);
    Mail::assertNothingSent();
    expect($this->web->status)->toBe(Site::STATUS_CONNECTED);

    rwlDay($this);
    expect(rwlMails(SiteAlerts::LINE_GONE))->toBe(1)->and($this->web->status)->toBe(Site::STATUS_DEGRADED);
    Mail::assertSent(SiteAlertMail::class, fn (SiteAlertMail $m): bool => $m->hasTo($this->owner->email) && str_contains($m->render(), 'Si cambiaste de tema') && str_contains($m->render(), 'mitienda.com')
        && str_contains($m->url, '/sitios/'.$this->web->publicId()));
    $this->actingAs($this->owner)->getJson('/api/w/'.$this->ws->publicId().'/notices')->assertJsonPath('data.0.kind', 'connection.alert');
    $this->getJson('/api/w/'.$this->ws->publicId().'/sites/'.$this->web->publicId())->assertJsonPath('site.web.line.state', 'gone')->assertJsonPath('site.health_status.causes.0.key', 'line_gone');

    // Una sola vez, aunque siga sin estar.
    rwlDay($this);
    rwlDay($this);
    Mail::assertSent(SiteAlertMail::class, 1);

    $this->page = WebPages::fake('shopify', $this->line);
    rwlDay($this);
    rwlDay($this);
    expect(rwlMails(SiteAlerts::LINE_BACK))->toBe(1)->and($this->web->status)->toBe(Site::STATUS_CONNECTED)->and($this->web->alerts)->toBeNull();
    Mail::assertSent(SiteAlertMail::class, 2);
});

it('si alguien la vio funcionar entre las dos, no se perdió: pudo ser una copia guardada', function () {
    rwlChat($this);
    $this->page = WebPages::fake('shopify');
    rwlDay($this);
    rwlDay($this, visit: true);
    Mail::assertNothingSent();
    expect(rwlInstall($this)->misses)->toBe(1);
    // Ya nadie la ve: ahora sí.
    rwlDay($this);
    expect(rwlMails(SiteAlerts::LINE_GONE))->toBe(1);
});

it('con Google Tag Manager no se ve en la página: nunca se da por perdida ni se avisa', function (string $platform, string $via) {
    rwlChat($this);
    // Se había visto escrita antes, y ahora la carga Google Tag Manager.
    $this->web->forceFill(['platform' => $platform])->save();
    rwlInstall($this)->forceFill(['via' => $via])->save();
    $this->page = WebPages::fake($platform, '<noscript><iframe src="https://www.googletagmanager.com/ns.html?id=GTM-ABC123"></iframe></noscript>');
    foreach (range(1, 4) as $i) {
        rwlDay($this);
    }
    Queue::assertPushed(ReviewWebLineJob::class, 1);
    Mail::assertNothingSent();
    expect($this->web->status)->toBe(Site::STATUS_CONNECTED)->and(rwlInstall($this))->next_check_at->toBeNull()->missing_since->toBeNull();
})->with(['Tiendanube' => ['tiendanube', 'code'], 'Shopify' => ['shopify', 'tag_manager'], 'Wix' => ['wix', 'tag_manager']]);

it('si ya se había avisado y ahora lo ponen con Google Tag Manager, no dice que volvió hasta que alguien lo ve', function () {
    rwlChat($this);
    $this->page = WebPages::fake('shopify');
    rwlDay($this);
    rwlDay($this);
    expect(rwlMails(SiteAlerts::LINE_GONE))->toBe(1);
    $this->actingAs($this->owner)->putJson('/api/w/'.$this->ws->publicId().'/sites/'.$this->web->publicId().'/web', ['via' => 'tag_manager'])->assertOk();
    rwlDay($this);
    rwlDay($this);
    expect(rwlMails(SiteAlerts::LINE_BACK))->toBe(0);
    rwlDay($this, visit: true);
    expect(rwlMails(SiteAlerts::LINE_BACK))->toBe(1)->and($this->web->status)->toBe(Site::STATUS_CONNECTED);
    Mail::assertSent(SiteAlertMail::class, 2);
});

it('si la pasaron a Google Tag Manager, las visitas siguen llegando y deja de mirar la página', function () {
    rwlChat($this);
    $this->page = WebPages::fake('shopify');
    foreach (range(1, 5) as $i) {
        rwlDay($this, visit: true);
    }
    expect(rwlInstall($this)->html_seen_at)->toBeNull()->and(rwlInstall($this)->next_check_at)->toBeNull();
    // Un fin de semana sin visitas no es una falla.
    rwlDay($this);
    rwlDay($this);
    Mail::assertNothingSent();
    expect($this->web->status)->toBe(Site::STATUS_CONNECTED);
});

it('la que nunca se vio escrita no se mira ni avisa', function () {
    rwlChat($this);
    rwlInstall($this)->forceFill(['html_seen_at' => null, 'next_check_at' => null])->save();
    $this->page = WebPages::fake('shopify');
    rwlDay($this);
    rwlDay($this);
    Queue::assertNothingPushed();
    Mail::assertNothingSent();
});

it('si no funcionaba nada ahí, la pantalla lo dice pero no se avisa, ni al irse ni al volver', function () {
    rwlChat($this, 'paused');
    $this->page = WebPages::fake('shopify');
    rwlDay($this);
    rwlDay($this);
    expect($this->web->status)->toBe(Site::STATUS_DEGRADED);
    $this->page = WebPages::fake('shopify', $this->line);
    rwlDay($this);
    Mail::assertNothingSent();
    expect($this->web->alerts)->toBeNull();
});

it('una web caída, o nuestra red, no dice nada de la línea: tres intentos y espera a la otra semana', function () {
    rwlChat($this);
    $this->page = fn () => throw new ConnectionException('cURL error 7: Failed to connect');
    rwlDay($this);
    rwlDay($this);
    rwlDay($this);
    Queue::assertPushed(ReviewWebLineJob::class, 3);
    $install = rwlInstall($this);
    expect($install->missing_since)->toBeNull()->and($install->last_check['result'] ?? null)->toBe('works_html')->and($install->next_check_at?->greaterThan(now()->addDays(4)))->toBeTrue();
    rwlDay($this);
    Queue::assertPushed(ReviewWebLineJob::class, 3);
    Mail::assertNothingSent();
    expect($this->web->status)->toBe(Site::STATUS_CONNECTED);

    // Volvió, y con la línea.
    $this->page = WebPages::fake('shopify', $this->line);
    $this->travel(5)->days();
    rwlDay($this);
    expect(rwlInstall($this)->fails)->toBe(0)->and(rwlInstall($this)->html_seen_at?->isToday())->toBeTrue();
});

it('una falla de una hora entre dos revisiones no cuenta ni perdona', function () {
    rwlChat($this);
    $this->page = WebPages::fake('shopify');
    rwlDay($this);
    $this->page = Http::response('Mantenimiento', 503);
    rwlDay($this);
    Mail::assertNothingSent();
    $this->page = WebPages::fake('shopify');
    rwlDay($this);
    expect(rwlMails(SiteAlerts::LINE_GONE))->toBe(1);
});

it('después de una caída nuestra no avisa nadie; cuando se asienta, sí', function () {
    rwlChat($this);
    $this->page = WebPages::fake('shopify');
    rwlDay($this);
    rwlDay($this, outage: true);
    Mail::assertNothingSent();
    $this->travel(14)->hours();
    Cache::put('igr:sites:health:ran', 1, 3600);
    $this->artisan('igr:sites:health')->assertSuccessful();
    expect(rwlMails(SiteAlerts::LINE_GONE))->toBe(1);
});

it('no mira una web desconectada, quitada ni con el plugin', function (array $values) {
    rwlChat($this);
    $this->web->forceFill($values)->save();
    $this->page = WebPages::fake('shopify');
    rwlDay($this);
    Http::assertNotSent(fn (ClientRequest $r): bool => str_contains($r->url(), 'mitienda.com'));
    expect(rwlInstall($this)->next_check_at)->toBeNull();
})->with([
    'desconectada' => [['status' => Site::STATUS_DISCONNECTED]],
    'quitada' => [['status' => Site::STATUS_DISCONNECTED, 'removed_at' => '2026-01-01 00:00:00']],
    'con el plugin' => [['install' => 'plugin', 'platform' => 'woocommerce']],
]);

it('lo que se cae y lo que vuelve también lo sabe la agencia, con su nombre', function () {
    rwlWorks($this, AgencyWorld::make($this)->a);
    rwlChat($this);
    $this->page = WebPages::fake('shopify');
    rwlDay($this);
    rwlDay($this);
    $alert = AgencyAlert::withoutWorkspaceScope()->sole();
    expect($alert->topic)->toBe(AgencyAlert::SITE)->and($alert->state)->toBe(SiteAlerts::LINE_GONE)
        ->and(AlertWords::down($alert))->toBe('mitienda.com ya no tiene el código')->and(AlertWords::back($alert))->toBe('mitienda.com ya tiene el código otra vez')
        ->and(array_values(AlertStates::of(AgencyAlert::withoutWorkspaceScope()->get())))->toBe(['down']);
    $this->page = WebPages::fake('shopify', $this->line);
    rwlDay($this);
    expect(array_values(AlertStates::of(AgencyAlert::withoutWorkspaceScope()->get())))->toBe(['back']);
});
