<?php

use App\Domain\Commerce\Contracts\CouponIssuer;
use App\Domain\Commerce\Data\CouponSpec;
use App\Domain\Commerce\Exceptions\CouponIssueException;
use App\Domain\Sites\Alerts\SiteAlerts;
use App\Domain\Sites\Mail\SiteAlertMail;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Models\SiteAddress;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

/*
 * S9 de la auditoría 0.84: nadie se enteraba de que la tienda dejó de enviar datos o de aceptar órdenes. El dueño y los
 * administradores reciben un aviso (en la app y por correo) cuando pasa y cuando se arregla, una sola vez por cambio.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    [$this->site] = $this->connectedSite($this->ws);
    // El hub viene funcionando: después de una caída suya no se avisa de nadie (abajo).
    Cache::put('igr:sites:health:ran', 1, 3600);
    $this->lastData = function (int $hours): void {
        $at = now()->subHours($hours);
        $this->site->forceFill(['status' => Site::STATUS_CONNECTED, 'connected_at' => now()->subMonth(), 'last_seen_at' => $at, 'last_event_at' => $at,
            'health' => ['heartbeat_at' => $at->toIso8601String()], 'plugin_version' => '0.1.29'])->save();
        Cache::forget('ws:'.$this->ws->id.':sites:health:'.md5($this->site->id));
    };
    $this->review = function (): void {
        Cache::put('igr:sites:health:ran', 1, 3600);
        $this->artisan('igr:sites:health')->assertSuccessful();
    };
    Mail::fake();
});

function siteAlertMails(string $state): int
{
    return Mail::sent(SiteAlertMail::class, fn (SiteAlertMail $m) => $m->state === $state)->count();
}

it('avisa una vez cuando la tienda lleva un día sin enviar y otra cuando vuelve', function () {
    ($this->lastData)(5);
    ($this->review)();
    Mail::assertNothingSent();

    ($this->lastData)(25);
    ($this->review)();
    ($this->review)();
    Mail::assertSent(SiteAlertMail::class, 1);
    Mail::assertSent(SiteAlertMail::class, function (SiteAlertMail $m) {
        expect($m->render())->toContain('tienda.co')->toContain('25 horas');

        return $m->hasTo($this->owner->email) && $m->state === SiteAlerts::SILENT && str_contains((string) $m->envelope()->subject, 'tienda.co');
    });
    expect($this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/notices")->json('data.0.kind'))->toBe('connection.alert');

    ($this->lastData)(0);
    ($this->review)();
    ($this->review)();
    expect(siteAlertMails(SiteAlerts::BACK))->toBe(1)->and($this->site->fresh()->alerts)->toBeNull();
    Mail::assertSent(SiteAlertMail::class, 2);

    // Si vuelve a pasar, es otro aviso.
    ($this->lastData)(26);
    ($this->review)();
    expect(siteAlertMails(SiteAlerts::SILENT))->toBe(2);
});

it('al actualizar no sale una ola de avisos por tiendas calladas hace días, ni después de una caída del hub', function () {
    ($this->lastData)(80);
    ($this->review)();
    Mail::assertNothingSent();

    // El hub estuvo caído un día: las tiendas no pudieron enviar y todavía están volviendo.
    ($this->lastData)(26);
    Cache::forget('igr:sites:health:ran');
    $this->artisan('igr:sites:health')->assertSuccessful();
    Mail::assertNothingSent();
    ($this->review)();
    Mail::assertNothingSent();
    $this->travel(14)->hours();
    ($this->lastData)(40);
    ($this->review)();
    expect(siteAlertMails(SiteAlerts::SILENT))->toBe(1);
});

it('si los datos llegan desde otra dirección no se dice que la tienda está callada', function () {
    ($this->lastData)(25);
    app(CurrentWorkspace::class)->run($this->ws, fn () => SiteAddress::query()->create(['workspace_id' => $this->ws->id, 'site_id' => $this->site->id,
        'address' => 'nueva.co', 'address_key' => 'nueva.co', 'url' => 'https://nueva.co', 'status' => SiteAddress::PENDING, 'first_seen_at' => now()->subDay(), 'last_seen_at' => now()]));
    ($this->review)();
    Mail::assertNothingSent();
});

it('avisa cuando la tienda no deja crear cupones, con el motivo, y se borra solo al crear uno', function () {
    ($this->lastData)(0);
    $answer = fn () => throw new ConnectionException('cURL error 28: Operation timed out');
    Http::fake(function ($request) use (&$answer) {
        return str_contains($request->url(), '/wp-json/') ? $answer($request) : null;
    });
    $issue = fn () => app(CurrentWorkspace::class)->run($this->ws, function () {
        try {
            app(CouponIssuer::class)->issue(new CouponSpec(kind: 'percent', amount: '10', sourceType: 'widget', siteId: $this->site->id));
        } catch (CouponIssueException) {
        }
    });
    $issue();
    $issue();
    ($this->review)();
    Mail::assertNothingSent();

    $answer = fn () => Http::response('Forbidden', 403);
    $issue();
    ($this->review)();
    ($this->review)();
    expect(siteAlertMails(SiteAlerts::COUPONS))->toBe(1);
    Mail::assertSent(SiteAlertMail::class, fn (SiteAlertMail $m) => str_contains($m->render(), 'cortafuegos'));
    $health = $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/sites/{$this->site->publicId()}")->json('site.health_status');
    expect(collect($health['causes'])->firstWhere('key', 'coupons_failing'))->toMatchArray(['severity' => 'warning', 'params' => ['count' => 3, 'reason' => 'blocked']]);

    $this->travel(6)->minutes();
    $answer = fn () => Http::response(['ok' => true, 'data' => ['coupon_id' => '1']]);
    $issue();
    expect($this->site->fresh()->alerts)->toBeNull();
    ($this->review)();
    Mail::assertSent(SiteAlertMail::class, 1);
});

it('avisa a dueños y administradores, no al resto del equipo ni a otros negocios', function () {
    $admin = $this->userWith2fa();
    $agent = $this->userWith2fa();
    $this->ws->users()->attach($admin->id, ['role' => WorkspaceRole::Admin->value]);
    $this->ws->users()->attach($agent->id, ['role' => WorkspaceRole::Agent->value]);
    $stranger = $this->userWith2fa();
    [$other] = $this->connectedSite($this->workspaceFor($stranger), 'otra.co');
    $other->forceFill(['last_seen_at' => now(), 'last_event_at' => now(), 'health' => ['heartbeat_at' => now()->toIso8601String()]])->save();
    ($this->lastData)(25);
    ($this->review)();

    Mail::assertSent(SiteAlertMail::class, 2);
    foreach ([$this->owner, $admin] as $user) {
        Mail::assertSent(SiteAlertMail::class, fn (SiteAlertMail $m) => $m->hasTo($user->email));
    }
});
