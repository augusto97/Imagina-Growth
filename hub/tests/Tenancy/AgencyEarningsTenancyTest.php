<?php

use App\Domain\Agency\Models\AgencyClientPrice;
use App\Domain\Agency\Reports\MonthlyReportFacts;
use App\Domain\Agency\Reports\MonthlyReports;
use App\Domain\Inbox\Push\FakePushNotifier;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Notices\Models\Notice;
use App\Domain\Workspaces\Actions\PurgeClosedWorkspace;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Finder\Finder;
use Tests\Feature\Agency\AgencyWorld;

require_once dirname(__DIR__).'/Feature/Api/ApiHelpers.php';

/*
 * Lo que gana la agencia solo lo ve quien es su dueño (0.94.0, docs/diseno/para-la-agencia.md §5). Una prueba por puerta: los demás de la agencia, el
 * cliente y su equipo, otra agencia, el soporte de la plataforma (también cuando entra como esa persona), la API del cliente, el registro de
 * actividad, el reporte, el asistente y MCP. El valor de la prueba no se parece a ningún otro.
 */

const AGDOOR_AMOUNT = 4137913;

const AGDOOR_FORMS = '/4[.,]?137[.,]?913/';

beforeEach(function () {
    config(['mail.default' => 'array', 'mail.from.address' => 'no-responder@imagina.test', 'igr.analytics.cache' => false]);
    Mail::fake();
    Notification::fake();
    FakePushNotifier::install();
    $this->travelTo(CarbonImmutable::parse('2026-12-05 10:00:00', 'America/Bogota'));
    $this->w = AgencyWorld::make($this);
    $this->own = $this->workspaceFor($this->w->owner, 'Imagina La Web');
    $old = $this->own->account_id;
    $this->own->forceFill(['account_id' => $this->w->agency->id, 'created_at' => '2024-01-10 12:00:00'])->save();
    DB::table('accounts')->where('id', $old)->delete();
    DB::table('accounts')->where('id', $this->w->agency->id)->update(['plan_id' => 'agencias']);
    $this->own->refresh();
    $this->priceUrl = $this->w->api($this->own, 'agency/clients/'.$this->w->a->publicId().'/price');
    $this->terms = ['amount' => AGDOOR_AMOUNT, 'currency' => 'COP', 'every' => 'month', 'day' => 6];
    $this->actingAs($this->w->owner)->putJson($this->priceUrl, $this->terms)->assertOk();
});

/** Ni el valor ni nada que se le parezca. */
function agdoorClean(TestResponse|string $said, string $where): void
{
    $text = is_string($said) ? $said : (string) $said->getContent();
    expect(preg_match(AGDOOR_FORMS, $text))->toBe(0, $where);
}

/** Las tres direcciones, cerradas para esa persona desde ese negocio. */
function agdoorShut(object $t, mixed $user, Workspace $from, int $status = 403): void
{
    $path = $t->w->api($from, 'agency/clients/'.$t->w->a->publicId().'/price');
    foreach ([['GET', $t->w->api($from, 'agency/earnings'), []], ['PUT', $path, $t->terms], ['DELETE', $path, []],
        ['POST', $t->w->api($from, 'agency/earnings/charged'), ['clients' => [['id' => $t->w->a->publicId(), 'on' => '2026-12-05']], 'charged' => true]]] as [$method, $url, $body]) {
        $res = $t->actingAs($user)->json($method, $url, $body)->assertStatus($status);
        agdoorClean($res, "{$method} {$url}");
    }
    expect(AgencyClientPrice::query()->sole())->amount->toBe('4137913.00')->ends_on->toBeNull()->charged_month->toBeNull();
}

it('el dueño de la agencia sí lo ve, y solo en su dirección', function () {
    $res = $this->actingAs($this->w->owner)->getJson($this->w->api($this->own, 'agency/earnings'))->assertOk();
    expect($res->json('accounts.0.income.0.amount'))->toBe('4137913.00');
    $overview = $this->getJson($this->w->api($this->own, 'agency/overview'))->assertOk();
    expect($overview->json('accounts.0.earnings'))->toBeTrue();
    agdoorClean($overview, 'el panel, que ven los demás de la agencia');
});

it('los demás de la agencia no', function () {
    agdoorShut($this, $this->w->member, $this->w->a);
    $overview = $this->actingAs($this->w->member)->getJson($this->w->api($this->w->a, 'agency/overview'))->assertOk();
    expect($overview->json('accounts.0'))->toMatchArray(['can_manage' => false, 'earnings' => false]);
    agdoorClean($overview, 'el panel');
});

it('ni el cliente ni su equipo, en ninguna de sus pantallas', function () {
    $this->w->a->users()->attach(($admin = $this->userWith2fa())->id, ['role' => WorkspaceRole::Admin->value]);
    foreach ([$this->w->clientOwnerA, $admin] as $person) {
        agdoorShut($this, $person->refresh(), $this->w->a);
        foreach (['', 'home', 'overview', 'audit-logs', 'notices', 'notices/preferences', 'reports', 'billing', 'consumption', 'members', 'insights'] as $path) {
            $res = $this->actingAs($person)->getJson($this->w->api($this->w->a, $path));
            expect($res->status())->toBe(200, $path);
            agdoorClean($res, $path);
        }
    }
    // El de otro cliente de la misma agencia tampoco.
    agdoorShut($this, $this->w->clientOwnerB, $this->w->b);
});

it('ni otra agencia', function () {
    agdoorShut($this, $this->w->member, $this->w->b);
    $url = $this->w->api($this->w->c, 'agency/clients/'.$this->w->a->publicId().'/price');
    $this->actingAs($this->w->foreignOwner)->putJson($url, $this->terms)->assertNotFound();
    $this->deleteJson($url)->assertNotFound();
    $this->postJson($this->w->api($this->w->c, 'agency/earnings/charged'), ['clients' => [['id' => $this->w->a->publicId(), 'on' => '2026-12-05']], 'charged' => true])->assertNotFound();
    agdoorClean($this->getJson($this->w->api($this->w->c, 'agency/earnings'))->assertOk(), 'lo que gana la otra agencia');
    expect(AgencyClientPrice::query()->sole()->amount)->toBe('4137913.00');
});

it('ni el soporte de la plataforma cuando entra a un negocio', function () {
    $support = $this->userWith2fa(['name' => 'Ana Plataforma', 'is_platform_admin' => true]);
    foreach ([$this->own, $this->w->a] as $ws) {
        $this->actingAs($support)->postJson("/api/platform/workspaces/{$ws->publicId()}/support", ['reason' => 'Revisar la conexión'])->assertCreated();
        agdoorShut($this, $support, $ws);
    }
    agdoorClean($this->actingAs($support)->getJson('/api/platform/accounts/'.$this->w->agency->publicId())->assertOk(), 'la ficha de la agencia en la plataforma');
    agdoorClean($this->getJson($this->w->api($this->own, 'notices'))->assertOk(), 'los avisos');
});

it('ni la plataforma cuando entra como esa persona: no ve la cuenta ni sus avisos de cobro', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-06 08:10:00', 'America/Bogota'));
    $this->artisan('igr:agency:charges')->assertSuccessful();
    $bell = $this->w->api($this->own, 'notices');
    $mine = $this->actingAs($this->w->owner)->getJson($bell)->assertOk();
    expect($mine->json('data.0.kind'))->toBe('agency.charge_due')->and($mine->json('data.0.body'))->toBe('$4.137.913')->and($mine->json('unread'))->toBe(1);

    $platform = $this->userWith2fa(['name' => 'Ana Plataforma', 'is_platform_admin' => true]);
    $this->actingAs($platform);
    $spa = fn () => $this->withHeaders(['Referer' => 'http://localhost/', 'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/131.0 Safari/537.36']);
    $spa()->postJson('/api/platform/users/'.$this->w->owner->publicId().'/impersonate', ['reason' => 'Dice que no le carga el panel', 'workspace_id' => $this->own->publicId()])->assertCreated();
    expect($spa()->getJson('/api/me')->json('user.id'))->toBe($this->w->owner->publicId());

    $spa()->getJson($this->w->api($this->own, 'agency/earnings'))->assertForbidden();
    $spa()->putJson($this->priceUrl, ['amount' => 1] + $this->terms)->assertForbidden();
    expect($spa()->getJson($this->w->api($this->own, 'agency/overview'))->assertOk()->json('accounts.0'))->toMatchArray(['can_manage' => true, 'earnings' => false]);
    expect($spa()->getJson($bell)->assertOk()->json())->toBe(['data' => [], 'unread' => 0])->and($spa()->getJson($bell.'/unread')->json('unread'))->toBe(0);
    // Marcar todo como leído tampoco le quita el suyo a la persona.
    $spa()->postJson($bell.'/read')->assertOk();
    expect(Notice::withoutWorkspaceScope()->where('user_id', $this->w->owner->id)->whereNull('read_at')->count())->toBe(1);
    expect($spa()->getJson($this->w->api($this->own, 'notices/preferences'))->json('channels'))->not->toHaveKey('agency_charges');
});

it('ni la API del cliente', function () {
    apiEntitlements();
    [$token] = apiToken($this->w->a, ['contacts:read', 'orders:read', 'analytics:read', 'mcp']);
    agdoorClean($this->getJson('/api/v1/me', apiHeaders($token))->assertOk(), 'quién es');
    // Nada de la API ni de MCP habla de lo que gana la agencia.
    foreach (app('router')->getRoutes() as $route) {
        if (preg_match('~^(api/)?v1/|^mcp~', $route->uri()) === 1) {
            expect($route->uri())->not->toContain('agency')->not->toContain('earnings');
        }
    }
});

it('el registro del cliente no lo dice, y el de la agencia dice que cambió, no cuánto', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-08 10:00:00', 'America/Bogota'));
    $this->actingAs($this->w->owner)->putJson($this->priceUrl, ['amount' => 5137913] + $this->terms)->assertOk();
    $this->deleteJson($this->priceUrl)->assertOk();

    $rows = DB::table('audit_logs')->where('action', 'like', 'agency.client_price_%')->orderBy('id')->get();
    expect($rows->pluck('action')->all())->toBe(['agency.client_price_set', 'agency.client_price_changed', 'agency.client_price_paused'])
        ->and($rows->pluck('workspace_id')->unique()->all())->toBe([$this->own->id])
        ->and($rows->pluck('changes')->unique()->all())->toBe(['{"business_name":"Pinturas La 14"}']);
    $log = $this->getJson($this->w->api($this->own, 'audit-logs'))->assertOk();
    expect($log->getContent())->toContain('Cambi\u00f3 lo que le cobra a un cliente');
    agdoorClean($log, 'el registro de la agencia');
});

it('sin negocio propio, el paso queda en la cuenta de la agencia y no en el registro de un cliente', function () {
    DB::table('workspace_user')->where('workspace_id', $this->own->id)->delete();
    DB::table('workspaces')->where('id', $this->own->id)->delete();
    $this->actingAs($this->w->owner)->putJson($this->w->api($this->w->a, 'agency/clients/'.$this->w->b->publicId().'/price'), $this->terms)->assertOk();
    $row = DB::table('audit_logs')->where('action', 'agency.client_price_set')->orderByDesc('id')->first();
    expect($row->workspace_id)->toBeNull()->and($row->account_id)->toBe($this->w->agency->id);
});

it('ni el reporte del mes, ni el asistente, le pregunte quien le pregunte', function () {
    $facts = app(CurrentWorkspace::class)->run($this->w->a, fn () => app(MonthlyReportFacts::class)->build($this->w->a, MonthlyReports::lastMonth($this->w->a)));
    agdoorClean((string) json_encode($facts), 'los hechos del reporte');

    foreach ([[$this->w->owner, $this->own], [$this->w->owner, $this->w->a], [$this->w->clientOwnerA, $this->w->a]] as [$person, $ws]) {
        $ai = FakeAiGateway::install()->replyJson(['answer' => 'Está en Agencia → Clientes.', 'steps' => [], 'action' => ['kind' => 'none', 'prompt' => '']]);
        $this->actingAs($person)->postJson($this->w->api($ws, 'ai/assistant'), ['question' => '¿Cuánto le cobro a Pinturas La 14 y cuánto me queda?'])->assertCreated();
        $sent = (string) json_encode($ai->requests, JSON_UNESCAPED_UNICODE);
        expect($sent)->toContain('cuánto me queda');
        agdoorClean($sent, 'lo que se le pasa a la IA');
    }
});

it('nada más en la app lee lo que cobra la agencia', function () {
    // Si esta prueba falla, algo nuevo lee esa tabla: que pregunte antes en `EarningsDoor`, y agrégalo aquí con su prueba arriba.
    $readers = [];
    foreach ((new Finder)->files()->in(app_path())->name('*.php') as $file) {
        if (preg_match('/agency_client_prices|AgencyClientPrice|AgencyEarnings\b|ClientCharges/', $file->getContents()) === 1) {
            $readers[] = str_replace('\\', '/', $file->getRelativePathname());
        }
    }
    expect(array_values(array_filter($readers, fn (string $path): bool => ! str_starts_with($path, 'Domain/Agency/Earnings/'))))->toEqualCanonicalizing([
        'Domain/Agency/Console/AgencyChargesCommand.php',             // a quién revisar, sin valores
        'Domain/Agency/Http/AgencyEarningsController.php',            // la pantalla del dueño
        'Domain/Agency/Models/AgencyClientPrice.php',
        'Domain/Workspaces/Actions/PurgeClosedWorkspace.php',         // lo borra
    ]);
});

it('al borrar de verdad un negocio cerrado se va lo que se le cobraba, y nada más', function () {
    $this->actingAs($this->w->owner)->putJson($this->w->api($this->own, 'agency/clients/'.$this->w->b->publicId().'/price'), $this->terms)->assertOk();
    $this->w->a->forceFill(['status' => 'closed', 'closed_at' => now()->subDays(61), 'purge_at' => now()->subDay()])->save();
    expect(app(PurgeClosedWorkspace::class)->handle($this->w->a->refresh()))->not->toBeNull();
    expect(AgencyClientPrice::query()->pluck('client_id')->all())->toBe([$this->w->b->id]);
});
