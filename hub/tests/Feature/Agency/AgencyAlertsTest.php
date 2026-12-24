<?php

use App\Domain\Agency\Mail\AgencyAlertMail;
use App\Domain\Agency\Models\AgencyAlert;
use App\Domain\Capture\Models\LeadAdSource;
use App\Domain\Connections\Mail\ConnectionAlertMail;
use App\Domain\Connections\Models\OAuthConnection;
use App\Domain\Connections\Support\ConnectionAlerts;
use App\Domain\Inbox\Push\FakePushNotifier;
use App\Domain\Intelligence\Ai\Keys\Models\AiProviderKey;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Support\ChannelHealth;
use App\Domain\Notices\Models\Notice;
use App\Domain\Sites\Alerts\SiteAlerts;
use App\Domain\Sites\Mail\SiteAlertMail;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Actions\ChangeMemberRole;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Agency\AgencyWorld;

/*
 * A la agencia le llega cuando a un cliente suyo se le cae un canal o su web, y cuando vuelve (0.87.0,
 * docs/diseno/agente-pregunta-equipo.md §9): con el nombre del cliente y a dónde ir, un aviso por cambio y uno solo si se caen
 * varios a la vez. Nunca a quien ya salió de la agencia, y cada quien lo apaga en «Mis avisos».
 */

beforeEach(function () {
    config(['mail.default' => 'array', 'mail.from.address' => 'no-responder@imagina.test', 'mail.from.name' => 'Imagina Growth']);
    $this->travelTo(CarbonImmutable::parse('2026-11-20 09:00:00', 'America/Bogota'));
    $this->w = AgencyWorld::make($this);
    Mail::fake();
    $this->push = FakePushNotifier::install();
});

function agcalIn(Workspace $ws, Closure $do): mixed
{
    return app(CurrentWorkspace::class)->run($ws, $do);
}

/** El negocio propio de la agencia: el primero de su cuenta, con su dueña adentro. */
function agcalOwn($test): Workspace
{
    $own = $test->workspaceFor($test->w->owner, 'Imagina La Web');
    $old = $own->account_id;
    $own->forceFill(['account_id' => $test->w->agency->id, 'created_at' => now()->subYear()])->save();
    DB::table('accounts')->where('id', $old)->delete();

    return $own->refresh();
}

function agcalClient($test, string $name): Workspace
{
    $ws = $test->workspaceFor($test->userWith2fa(), $name);
    $old = $ws->account_id;
    $ws->forceFill(['account_id' => $test->w->agency->id])->save();
    DB::table('accounts')->where('id', $old)->delete();

    return $ws->refresh();
}

/** @param array<string, mixed> $attrs */
function agcalNumber(Workspace $ws, string $phone = '+57 300 111 2233', array $attrs = []): ChannelAccount
{
    return agcalIn($ws, fn () => ChannelAccount::query()->forceCreate($attrs + ['workspace_id' => $ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
        'display_name' => 'WhatsApp', 'identity' => $phone, 'external_id' => 'pn'.preg_replace('/\D/', '', $phone), 'status' => 'active', 'is_default' => true]));
}

/** Meta desconecta el número (`DisconnectWhatsAppFromMeta`). */
function agcalDrop(ChannelAccount $a, string $why = 'Se quitó el permiso de la app en Meta.'): ChannelAccount
{
    agcalIn(Workspace::query()->findOrFail($a->workspace_id), function () use ($a, $why): void {
        $a->forceFill(['status' => 'disconnected', 'last_error' => $why])->save();
        app(ConnectionAlerts::class)->channelDisconnected($a);
    });

    return $a;
}

function agcalRestore(ChannelAccount $a): void
{
    agcalIn(Workspace::query()->findOrFail($a->workspace_id), fn () => $a->forceFill(['status' => 'active', 'last_error' => null, 'alert_state' => null, 'alert_sent_at' => null])->save());
}

function agcalTick($test, int $minutes = 0): void
{
    if ($minutes > 0) {
        $test->travel($minutes)->minutes();
    }
    $test->artisan('igr:agency:alerts')->assertSuccessful();
}

/** @return list<string> los asuntos de los correos de la agencia, en orden */
function agcalMails(User $who): array
{
    return Mail::queued(AgencyAlertMail::class, fn (AgencyAlertMail $m) => $m->hasTo($who->email))
        ->map(fn (AgencyAlertMail $m) => (string) $m->envelope()->subject)->values()->all();
}

/** @return Collection<int, Notice> */
function agcalBell(User $who): Collection
{
    return Notice::withoutWorkspaceScope()->where('user_id', $who->id)->where('kind', 'like', 'agency.%')->orderBy('id')->get();
}

/** @return list<string> de qué negocio son los correos sueltos que recibió esa persona */
function agcalLoose(User $who): array
{
    return Mail::sent(ConnectionAlertMail::class, fn (ConnectionAlertMail $m) => $m->hasTo($who->email))->map(fn (ConnectionAlertMail $m) => $m->workspaceName)->values()->all();
}

it('a la gente de la agencia le llega qué se le cayó al cliente, con su nombre y a dónde ir, una sola vez', function () {
    $w = $this->w;
    agcalDrop(agcalNumber($w->a));
    agcalTick($this, 1);
    // Primero se espera un momento, por si vuelve solo o se cae algo más.
    expect(agcalMails($w->owner))->toBe([])->and(agcalBell($w->owner))->toHaveCount(0);

    agcalTick($this, 5);
    foreach ([$w->owner, $w->member] as $person) {
        expect(agcalMails($person))->toBe(['Pinturas La 14: WhatsApp +57 300 111 2233 se desconectó']);
        $bell = agcalBell($person);
        expect($bell)->toHaveCount(1)
            ->and($bell[0]->kind)->toBe('agency.client_down')
            ->and($bell[0]->title)->toBe('Pinturas La 14: WhatsApp +57 300 111 2233 se desconectó')
            ->and($bell[0]->body)->toBe('Se quitó el permiso de la app en Meta.')
            ->and($bell[0]->url)->toBe('/w/'.$w->a->publicId().'/conexiones');
    }
    Mail::assertQueued(AgencyAlertMail::class, function (AgencyAlertMail $m) use ($w) {
        $html = $m->render();
        expect($html)->toContain('Pinturas La 14')->toContain('WhatsApp +57 300 111 2233 se desconectó')->toContain('Se quitó el permiso de la app en Meta.')
            ->toContain('/w/'.$w->a->publicId().'/conexiones')->toContain('Clientes de tu agencia');

        return true;
    });
    // Al dueño del negocio, lo de siempre; a la otra agencia, nada.
    expect(agcalLoose($w->clientOwnerA))->toBe(['Pinturas La 14'])->and(agcalMails($w->clientOwnerA))->toBe([])->and(agcalBell($w->clientOwnerA))->toHaveCount(0)
        ->and(agcalMails($w->foreignOwner))->toBe([])->and(agcalBell($w->foreignOwner))->toHaveCount(0);

    agcalTick($this, 30);
    agcalTick($this, 300);
    expect(agcalMails($w->owner))->toHaveCount(1)->and(agcalBell($w->owner))->toHaveCount(1);
});

it('cuando vuelve también se lo dice, una vez, y otra caída después es otro aviso', function () {
    $w = $this->w;
    $number = agcalDrop(agcalNumber($w->a));
    agcalTick($this, 6);
    agcalRestore($number);
    agcalTick($this, 1);
    expect(agcalMails($w->member))->toHaveCount(1);

    agcalTick($this, 20);
    expect(agcalMails($w->member))->toBe(['Pinturas La 14: WhatsApp +57 300 111 2233 se desconectó', 'Pinturas La 14: WhatsApp +57 300 111 2233 ya funciona']);
    expect(agcalBell($w->member)->last())->toMatchArray(['kind' => 'agency.client_back', 'body' => null, 'url' => '/w/'.$w->a->publicId().'/conexiones']);
    agcalTick($this, 120);
    expect(agcalMails($w->member))->toHaveCount(2);

    agcalDrop($number);
    agcalTick($this, 6);
    expect(agcalMails($w->member))->toHaveCount(3)->and(AgencyAlert::withoutWorkspaceScope()->count())->toBe(2);
});

it('si vuelve antes de avisar no dice nada, y si se cae otra vez antes de contar que volvió tampoco repite', function () {
    $w = $this->w;
    $number = agcalDrop(agcalNumber($w->a));
    $this->travel(2)->minutes();
    agcalRestore($number);
    agcalTick($this, 4);
    agcalTick($this, 60);
    expect(agcalMails($w->owner))->toBe([])->and(agcalBell($w->owner))->toHaveCount(0);

    // Ya se avisó; vuelve un momento y se cae otra vez: siguen sabiendo lo mismo.
    agcalDrop($number);
    agcalTick($this, 6);
    agcalRestore($number);
    agcalTick($this, 1);
    agcalDrop($number);
    agcalTick($this, 20);
    agcalTick($this, 60);
    expect(agcalMails($w->owner))->toBe(['Pinturas La 14: WhatsApp +57 300 111 2233 se desconectó'])
        // Lo mismo si se cae sin un aviso nuevo (como mucho uno por hora en el negocio): se mira cómo está de verdad.
        ->and(AgencyAlert::withoutWorkspaceScope()->whereNull('closed_at')->count())->toBe(1);
    agcalRestore($number);
    agcalTick($this, 1);
    agcalIn($w->a, fn () => $number->forceFill(['status' => 'disconnected'])->save());
    agcalTick($this, 20);
    expect(agcalMails($w->owner))->toHaveCount(1);
});

it('si se caen varios clientes a la vez llega un solo aviso con la lista, y lo que pasa enseguida espera su turno', function () {
    $w = $this->w;
    $own = agcalOwn($this);
    $llano = agcalClient($this, 'Repuestos El Llano');
    $luna = agcalClient($this, 'Estudio Luna');
    agcalDrop(agcalNumber($w->a, '+57 300 111 0001'));
    agcalDrop(agcalNumber($w->b, '+57 300 111 0002'));
    $this->travel(4)->minutes();
    agcalDrop(agcalNumber($llano, '+57 300 111 0003'));
    agcalTick($this, 2);

    expect(agcalMails($w->owner))->toBe(['3 clientes de tu agencia tienen algo caído'])->and(agcalMails($w->member))->toHaveCount(1);
    $bell = agcalBell($w->owner);
    expect($bell)->toHaveCount(1)->and($bell[0]->url)->toBe('/w/'.$own->publicId().'/agencia')->and($bell[0]->workspace_id)->toBe($own->id)
        ->and($bell[0]->body)->toContain('Pinturas La 14')->toContain('Café Sierra')->toContain('Repuestos El Llano');
    Mail::assertQueued(AgencyAlertMail::class, function (AgencyAlertMail $m) use ($w, $llano) {
        $html = $m->render();
        foreach ([$w->a, $w->b, $llano] as $client) {
            expect($html)->toContain($client->name)->toContain('/w/'.$client->publicId().'/conexiones');
        }

        return true;
    });
    // El del celular va al negocio donde la persona está de verdad, y abre lo mismo que la campana.
    expect($this->push->sent)->toHaveCount(1)
        ->and($this->push->sent[0])->toMatchArray(['workspace' => $own->id, 'user' => $w->owner->id, 'title' => '3 clientes de tu agencia tienen algo caído', 'url' => '/w/'.$own->publicId().'/agencia', 'ring' => true]);

    // A los dos minutos se cae otro: no sale otro correo hasta que pasen quince desde el anterior.
    $this->travel(2)->minutes();
    agcalDrop(agcalNumber($luna, '+57 300 111 0004'));
    agcalTick($this, 6);
    expect(agcalMails($w->owner))->toHaveCount(1);
    agcalTick($this, 8);
    expect(agcalMails($w->owner))->toBe(['3 clientes de tu agencia tienen algo caído', 'Estudio Luna: WhatsApp +57 300 111 0004 se desconectó']);
});

it('varias cosas del mismo cliente también llegan juntas, y lo que se cayó y lo que volvió van aparte', function () {
    $w = $this->w;
    $one = agcalDrop(agcalNumber($w->b, '+57 300 111 0001'));
    $two = agcalDrop(agcalNumber($w->b, '+57 300 111 0002'));
    $a = agcalDrop(agcalNumber($w->a, '+57 300 111 0003'));
    agcalRestore($a);
    agcalTick($this, 6);
    expect(agcalMails($w->owner))->toBe(['Café Sierra tiene 2 cosas caídas']);
    expect(agcalBell($w->owner)[0]->url)->toBe('/w/'.$w->b->publicId().'/conexiones')
        ->and(agcalBell($w->owner)[0]->body)->toBe('WhatsApp +57 300 111 0001 se desconectó · WhatsApp +57 300 111 0002 se desconectó');

    agcalRestore($one);
    agcalRestore($two);
    agcalDrop($a);
    agcalTick($this, 1);
    agcalTick($this, 20);
    expect(array_slice(agcalMails($w->owner), 1))->toEqualCanonicalizing(['Pinturas La 14: WhatsApp +57 300 111 0003 se desconectó', 'En Café Sierra ya funcionan 2 cosas que estaban caídas']);
});

it('si lo que se cayó se arregla en pantallas distintas, el correo lleva a cada una', function () {
    $w = $this->w;
    agcalIn($w->a, function () use ($w): void {
        $key = AiProviderKey::query()->create(['workspace_id' => $w->a->id, 'provider' => 'openai', 'secret' => 'sk-x', 'hint' => 'xxxx', 'models' => ['uno'], 'status' => 'error']);
        app(ConnectionAlerts::class)->aiKey($w->a, $key, 'billing', 'uno');
    });
    agcalDrop(agcalNumber($w->a));
    agcalTick($this, 6);
    $mail = Mail::queued(AgencyAlertMail::class, fn (AgencyAlertMail $m) => $m->hasTo($w->owner->email))->first();
    $base = config('app.url').'/w/'.$w->a->publicId();
    $html = $mail->render();
    preg_match_all('~<a [^>]*href="([^"]+)"[^>]*>\s*([^<]+?)\s*</a>~', $html, $links, PREG_SET_ORDER);
    $places = collect($links)->mapWithKeys(fn (array $l) => [html_entity_decode($l[2]) => $l[1]])->all();
    expect($places)->toHaveKey('Abrir Conexiones', $base.'/conexiones')->toHaveKey('Abrir Ajustes → IA', $base.'/ia')
        ->and($html)->toContain('La clave de IA de OpenAI dejó de funcionar')->toContain('WhatsApp +57 300 111 2233 se desconectó');
});

it('quien maneja varios clientes recibe un correo con todos y no uno por cada uno; lo de su propio negocio llega como siempre', function () {
    $w = $this->w;
    $own = agcalOwn($this);
    foreach ([$w->a, $w->b] as $client) {
        $client->users()->attach($w->owner->id, ['role' => 'owner']);
    }
    $numbers = [agcalDrop(agcalNumber($w->a, '+57 300 111 0001')), agcalDrop(agcalNumber($w->b, '+57 300 111 0002')), agcalDrop(agcalNumber($own, '+57 300 111 0003'))];
    expect(agcalLoose($w->owner))->toBe(['Imagina La Web'])->and(agcalLoose($w->clientOwnerA))->toBe(['Pinturas La 14'])->and(agcalLoose($w->clientOwnerB))->toBe(['Café Sierra']);
    // La campana de cada negocio donde está sigue igual: ahí no estorba.
    expect(Notice::withoutWorkspaceScope()->where('user_id', $w->owner->id)->where('kind', 'connection.alert')->count())->toBe(3);

    agcalTick($this, 6);
    expect(agcalMails($w->owner))->toBe(['2 clientes de tu agencia tienen algo caído'])
        // Quien es de la agencia y no está en su negocio propio sí se entera de los tres.
        ->and(agcalMails($w->member))->toBe(['3 clientes de tu agencia tienen algo caído']);

    // Al volver, lo mismo: nada suelto por cliente.
    foreach ($numbers as $number) {
        agcalRestore($number);
    }
    agcalTick($this, 1);
    agcalTick($this, 20);
    expect(agcalMails($w->owner))->toBe(['2 clientes de tu agencia tienen algo caído', '2 clientes de tu agencia recuperaron algo que estaba caído'])->and(agcalLoose($w->owner))->toHaveCount(1);
});

it('no le llega a quien ya salió de la agencia, aunque lo quitaran después de la caída', function () {
    $w = $this->w;
    $own = agcalOwn($this);
    $w->a->users()->attach($w->member->id, ['role' => 'admin']);
    $gone = $this->userWith2fa(['name' => 'Dora']);
    $w->agency->users()->attach($gone->id, ['role' => 'agency_member', 'created_at' => now()->subMonth(), 'updated_at' => now()->subMonth()]);
    $own->users()->attach($gone->id, ['role' => 'admin']);
    $w->a->users()->attach($gone->id, ['role' => 'owner']);
    $partner = $this->userWith2fa(['name' => 'Efra']);
    $w->agency->users()->attach($partner->id, ['role' => 'agency_member', 'created_at' => now()->subMonth(), 'updated_at' => now()->subMonth()]);
    $w->b->users()->attach($partner->id, ['role' => 'admin']);

    agcalDrop(agcalNumber($w->b));
    // A Beto lo saca la plataforma, a Dora la quitan en «Equipo» del negocio de la agencia y a Efra del único cliente donde estaba.
    $w->agency->users()->detach($w->member->id);
    $this->actingAs($w->owner);
    app(ChangeMemberRole::class)->handle($own, $gone, null, WorkspaceRole::Owner);
    app(ChangeMemberRole::class)->handle($w->b, $partner, null, WorkspaceRole::Owner);
    agcalTick($this, 6);
    foreach ([$w->member, $gone, $partner] as $person) {
        expect(agcalMails($person))->toBe([])->and(agcalBell($person))->toHaveCount(0);
    }
    expect(agcalMails($w->owner))->toHaveCount(1);

    // De los clientes donde sigue siendo dueña o administrador, lo de siempre y solo de esos.
    agcalDrop(agcalNumber($w->a, '+57 300 111 0009'));
    agcalTick($this, 20);
    expect(agcalLoose($gone))->toBe(['Pinturas La 14'])->and(agcalLoose($w->member))->toBe(['Pinturas La 14'])
        ->and(agcalMails($gone))->toBe([])->and(agcalMails($w->member))->toBe([]);

    // Tocar «Mis avisos» no la devuelve a la agencia; que la vuelvan a invitar (`AcceptInvitation`), sí.
    $this->actingAs($gone)->putJson($w->api($w->a, 'notices/preferences'), ['settings' => ['agency' => ['email' => true]]])->assertOk();
    agcalDrop(agcalNumber($w->b, '+57 300 111 0010'));
    agcalTick($this, 20);
    expect(agcalMails($gone))->toBe([]);
    $gone->accounts()->syncWithoutDetaching([$w->agency->id => ['role' => 'agency_member']]);
    agcalDrop(agcalNumber($w->b, '+57 300 111 0011'));
    agcalTick($this, 20);
    expect(agcalMails($gone))->toHaveCount(1);
});

it('cada quien lo apaga en «Mis avisos», desde cualquier negocio de su agencia', function () {
    $w = $this->w;
    $own = agcalOwn($this);
    $url = fn (Workspace $ws) => $w->api($ws, 'notices/preferences');
    $this->actingAs($w->owner)->getJson($url($own))->assertOk()->assertJsonPath('settings.agency', ['in_app' => true, 'email' => true, 'push' => true])
        ->assertJsonPath('channels.agency', ['in_app', 'email', 'push']);
    // Desde un cliente donde no es del equipo también: vale para todos sus clientes.
    $this->actingAs($w->owner)->putJson($url($w->a), ['settings' => ['agency' => ['email' => false, 'push' => false, 'whatsapp' => true], 'connections' => ['in_app' => true]]])->assertOk()
        ->assertJsonPath('settings.agency', ['in_app' => true, 'email' => false, 'push' => false]);
    $this->actingAs($w->owner)->getJson($url($own))->assertJsonPath('settings.agency.email', false);
    $this->actingAs($w->member)->putJson($url($w->b), ['settings' => ['agency' => ['in_app' => false, 'email' => false, 'push' => false]]])->assertOk();

    $w->a->users()->attach($w->owner->id, ['role' => 'owner']);
    agcalDrop(agcalNumber($w->a));
    agcalTick($this, 6);
    expect(agcalBell($w->owner))->toHaveCount(1)->and(agcalMails($w->owner))->toBe([])->and(agcalLoose($w->owner))->toBe([])->and($this->push->sent)->toBe([])
        ->and(agcalBell($w->member))->toHaveCount(0)->and(agcalMails($w->member))->toBe([]);

    // El dueño de un cliente no ve ese ajuste, y lo que mande se ignora.
    $this->actingAs($w->clientOwnerA)->getJson($url($w->a))->assertOk()->assertJsonMissingPath('settings.agency')->assertJsonMissingPath('channels.agency');
    $this->actingAs($w->clientOwnerA)->putJson($url($w->a), ['settings' => ['agency' => ['email' => false]]])->assertOk()->assertJsonMissingPath('settings.agency');
    expect(DB::table('account_user')->where('user_id', $w->clientOwnerA->id)->exists())->toBeFalse();
});

it('en un cliente, «Mis avisos» de quien entra por la agencia guarda lo de la agencia y nada de ese negocio', function () {
    $w = $this->w;
    $url = $w->api($w->a, 'notices/preferences');
    $this->actingAs($w->owner)->putJson($url, ['settings' => ['agency' => ['email' => false], 'appointments' => ['email' => false], 'conversations' => ['push' => false]], 'phone' => '+57 300 111 2233'])->assertOk()
        ->assertJsonPath('settings.agency.email', false)->assertJsonPath('settings.appointments.email', true)->assertJsonPath('settings.conversations.push', true)->assertJsonPath('phone', null);
    // Sin una fila que no le sirve a nadie, ni su teléfono entre los datos de ese negocio.
    expect(DB::table('notice_preferences')->count())->toBe(0);
    // Lo mismo si entra como soporte de la plataforma.
    $this->actingAs($this->userWith2fa(['is_platform_admin' => true]))->postJson('/api/platform/workspaces/'.$w->a->publicId().'/support', ['reason' => 'No le llegan los avisos'])->assertCreated();
    $this->putJson($url, ['settings' => ['appointments' => ['email' => false]]])->assertOk()->assertJsonMissingPath('settings.agency');
    expect(DB::table('notice_preferences')->count())->toBe(0);

    // Si además es de su equipo, todo sirve.
    $w->a->users()->attach($w->owner->id, ['role' => 'admin']);
    $this->actingAs($w->owner->fresh())->putJson($url, ['settings' => ['appointments' => ['email' => false]]])->assertOk()->assertJsonPath('settings.appointments.email', false);
    expect(DB::table('notice_preferences')->where('user_id', $w->owner->id)->count())->toBe(1);
});

it('sin agencia no cambia nada', function () {
    $owner = $this->userWith2fa();
    $ws = $this->workspaceFor($owner, 'Ferretería Sola');
    agcalDrop(agcalNumber($ws));
    agcalTick($this, 6);
    expect(agcalLoose($owner))->toBe(['Ferretería Sola'])->and(AgencyAlert::withoutWorkspaceScope()->count())->toBe(0);
    Mail::assertNotQueued(AgencyAlertMail::class);
    $this->actingAs($owner)->getJson('/api/w/'.$ws->publicId().'/notices/preferences')->assertOk()->assertJsonMissingPath('settings.agency');
});

it('lo que no es una caída se queda en el negocio', function () {
    $w = $this->w;
    $w->a->users()->attach($w->owner->id, ['role' => 'owner']);
    agcalOwn($this);
    $number = agcalNumber($w->a);
    [$site] = $this->connectedSite($w->a, 'pinturas.co');
    agcalIn($w->a, function () use ($w, $number, $site): void {
        $alerts = app(ConnectionAlerts::class);
        // Por vencer, el calendario de una persona, poco saldo y una infracción que no prohíbe nada.
        $alerts->check(OAuthConnection::query()->create(['workspace_id' => $w->a->id, 'provider' => 'meta', 'subject' => '', 'status' => 'active', 'expires_at' => now()->addDays(5),
            'credentials' => ['access_token' => 'x']]));
        $alerts->check(OAuthConnection::query()->create(['workspace_id' => $w->a->id, 'provider' => 'google', 'subject' => 'staff:01JSTAFF0000000000000000AB', 'status' => 'expired']));
        $alerts->smsBalanceLow(ChannelAccount::query()->create(['workspace_id' => $w->a->id, 'channel' => 'sms', 'provider' => 'twilio', 'display_name' => 'SMS', 'status' => 'active']));
        $number->forceFill(['restriction' => ['event' => 'ACCOUNT_VIOLATION', 'violation' => true, 'at' => now()->getTimestamp()]])->save();
        $alerts->channelRestricted($number, 'Meta dice que tu cuenta incumplió una política.');
        app(SiteAlerts::class)->couponCap($w->a, $site, 'Popup', 'wgt_1', 200);
    });
    agcalTick($this, 6);
    expect(AgencyAlert::withoutWorkspaceScope()->count())->toBe(0)->and(agcalMails($w->member))->toBe([])
        // Y como no llega otra versión, a quien también es dueña del cliente le llega el correo de siempre.
        ->and(agcalLoose($w->owner))->toHaveCount(4);
    Mail::assertSent(SiteAlertMail::class, fn (SiteAlertMail $m) => $m->hasTo($w->owner->email));
});

it('si lo de la agencia falla, el aviso del negocio sale igual y le llega a todos', function () {
    $w = $this->w;
    agcalOwn($this);
    $w->a->users()->attach($w->owner->id, ['role' => 'owner']);
    AgencyAlert::creating(fn () => throw new RuntimeException('sin base'));
    agcalDrop(agcalNumber($w->a));
    expect(agcalLoose($w->owner))->toBe(['Pinturas La 14'])->and(agcalLoose($w->clientOwnerA))->toBe(['Pinturas La 14']);
});

it('avisa de cada cosa que se cae con sus palabras y a dónde ir, y sabe cuándo volvió', function () {
    $w = $this->w;
    $ws = $w->a;
    [$site] = $this->connectedSite($ws, 'pinturas.co');
    $alerts = fn (): ConnectionAlerts => app(ConnectionAlerts::class);
    $cases = [
        'un acceso vencido' => [
            function () use ($ws, $alerts) {
                $c = OAuthConnection::query()->create(['workspace_id' => $ws->id, 'provider' => 'google', 'subject' => '', 'status' => 'expired', 'account_name' => 'Pinturas SAS', 'last_error' => 'El permiso venció.']);
                $alerts()->check($c);

                return $c;
            },
            fn (OAuthConnection $c) => $c->forceFill(['status' => 'active', 'alert_state' => null])->save(),
            'hay que volver a conectar Google (Pinturas SAS)', 'Google (Pinturas SAS) está conectado otra vez', 'conexiones',
        ],
        'un canal que no envía' => [
            function () use ($ws, $alerts) {
                $a = agcalNumber($ws, '+57 300 222 0001', ['problem' => 'billing', 'problem_since' => now()]);
                $alerts()->channelProblem($a);

                return $a;
            },
            fn (ChannelAccount $a) => $a->forceFill(['problem' => null, 'problem_since' => null, 'alert_state' => null])->save(),
            'WhatsApp +57 300 222 0001 dejó de enviar', 'WhatsApp +57 300 222 0001 ya funciona', 'conexiones',
        ],
        'lo que Meta restringe' => [
            function () use ($ws, $alerts) {
                $a = agcalNumber($ws, '+57 300 222 0002', ['restriction' => ['event' => 'ACCOUNT_RESTRICTION', 'blocks' => ['start' => null], 'at' => now()->getTimestamp()]]);
                $alerts()->channelRestricted($a, 'Meta no te deja iniciar conversaciones.');

                return $a;
            },
            fn (ChannelAccount $a) => $a->forceFill(['restriction' => null])->save(),
            'Meta restringió WhatsApp +57 300 222 0002', 'WhatsApp +57 300 222 0002 ya funciona', 'conexiones',
        ],
        'otro asistente' => [
            function () use ($ws, $alerts) {
                $a = agcalNumber($ws, '+57 300 222 0003', ['other_assistant' => ['since' => now()->toIso8601String(), 'seen' => now()->toIso8601String(), 'visible' => true]]);
                $alerts()->channelOtherAssistant($a, ConnectionAlerts::OTHER_ASSISTANT);

                return $a;
            },
            fn (ChannelAccount $a) => $a->forceFill(['other_assistant' => ['direct' => now()->toIso8601String()] + (array) $a->other_assistant])->save(),
            'otro asistente contesta los chats de WhatsApp +57 300 222 0003', 'los chats de WhatsApp +57 300 222 0003 vuelven a llegar', 'conexiones',
        ],
        'la clave de IA' => [
            function () use ($ws, $alerts) {
                $k = AiProviderKey::query()->create(['workspace_id' => $ws->id, 'provider' => 'openai', 'secret' => 'sk-x', 'hint' => 'xxxx', 'models' => ['uno'], 'status' => 'error']);
                $alerts()->aiKey($ws, $k, 'billing', 'uno');

                return $k;
            },
            fn (AiProviderKey $k) => $k->forceFill(['status' => 'active'])->save(),
            'la clave de IA de OpenAI dejó de funcionar', 'la clave de IA de OpenAI ya funciona', 'ia',
        ],
        'los leads de anuncios' => [
            function () use ($ws, $alerts) {
                $s = LeadAdSource::query()->create(['workspace_id' => $ws->id, 'platform' => 'meta', 'external_id' => '55', 'name' => 'Pinturas en Facebook', 'status' => 'error', 'last_error' => 'La página quitó el permiso.']);
                $alerts()->leadSource($s);

                return $s;
            },
            fn (LeadAdSource $s) => $s->forceFill(['status' => 'active'])->save(),
            'dejaron de llegar los leads de Facebook e Instagram (Pinturas en Facebook)', 'vuelven a llegar los leads de Facebook e Instagram (Pinturas en Facebook)', 'leads-de-anuncios',
        ],
        'la web' => [
            function () use ($ws, $site) {
                app(SiteAlerts::class)->review($ws, $site, [['key' => 'server_silent', 'severity' => 'critical', 'params' => ['hours' => 25]]]);

                return $site;
            },
            fn (Site $s) => app(SiteAlerts::class)->review($ws, $s, []),
            'pinturas.co dejó de enviar datos', 'pinturas.co volvió a enviar datos', 'sitios/'.$site->publicId(),
        ],
    ];
    $told = 0;
    foreach ($cases as $name => [$fall, $rise, $down, $back, $path]) {
        $thing = agcalIn($ws, $fall);
        agcalTick($this, 20);
        $bell = agcalBell($w->member);
        expect($bell)->toHaveCount(++$told, $name)->and($bell->last()->title)->toBe('Pinturas La 14: '.$down)->and($bell->last()->url)->toBe('/w/'.$ws->publicId().'/'.$path, $name);
        // Mientras siga así, nada nuevo.
        agcalTick($this, 40);
        expect(agcalBell($w->member))->toHaveCount($told, $name);

        agcalIn($ws, fn () => $rise($thing));
        agcalTick($this, 1);
        agcalTick($this, 20);
        $bell = agcalBell($w->member);
        expect($bell)->toHaveCount(++$told, $name)->and($bell->last()->title)->toBe('Pinturas La 14: '.$back)->and($bell->last()->kind)->toBe('agency.client_back');
    }
    expect(AgencyAlert::withoutWorkspaceScope()->whereNull('closed_at')->count())->toBe(0)
        // Un acceso vencido dice qué deja de funcionar y no solo el motivo que dio el proveedor.
        ->and(agcalBell($w->member)[0]->body)->toStartWith('Mientras no se vuelva a conectar')->toContain('Detalle: El permiso venció.');
});

it('un canal que «se vuelve a intentar» no ha vuelto todavía', function () {
    $w = $this->w;
    $number = agcalNumber($w->a, '+57 300 111 2233', ['problem' => 'auth', 'problem_since' => now()]);
    agcalIn($w->a, fn () => app(ConnectionAlerts::class)->channelProblem($number));
    agcalTick($this, 6);
    // «Comprobar conexión» quita el motivo y vuelve a intentar; que funciona se sabe con el primer envío bueno.
    agcalIn($w->a, fn () => app(ChannelHealth::class)->retry($number->refresh()));
    agcalTick($this, 30);
    agcalTick($this, 30);
    expect(agcalMails($w->owner))->toBe(['Pinturas La 14: WhatsApp +57 300 111 2233 dejó de enviar']);
    agcalIn($w->a, fn () => app(ChannelHealth::class)->recovered($number->refresh()));
    agcalTick($this, 1);
    agcalTick($this, 20);
    expect(agcalMails($w->owner))->toHaveCount(2);
});

it('volver a conectar el mismo número cuenta como que volvió, aunque quede en otra cuenta', function () {
    $w = $this->w;
    agcalDrop(agcalNumber($w->a));
    agcalTick($this, 6);
    agcalNumber($w->a);
    agcalTick($this, 1);
    agcalTick($this, 20);
    expect(agcalMails($w->owner))->toHaveCount(2)->and(agcalMails($w->owner)[1])->toBe('Pinturas La 14: WhatsApp +57 300 111 2233 ya funciona');
});

it('lo que una persona quita a propósito se cierra sin decir que volvió', function (Closure $quit) {
    $w = $this->w;
    $number = agcalDrop(agcalNumber($w->a));
    agcalTick($this, 6);
    $quit($w, $number);
    agcalTick($this, 1);
    agcalTick($this, 30);
    expect(agcalMails($w->owner))->toHaveCount(1)->and(AgencyAlert::withoutWorkspaceScope()->whereNull('closed_at')->count())->toBe(0);
})->with([
    'lo quitó de Conexiones' => [fn (AgencyWorld $w, ChannelAccount $a) => DB::table('channel_accounts')->where('id', $a->id)->update(['removed_at' => now()])],
    'borró la cuenta' => [fn (AgencyWorld $w, ChannelAccount $a) => DB::table('channel_accounts')->where('id', $a->id)->delete()],
    'cerró el negocio' => [fn (AgencyWorld $w, ChannelAccount $a) => $w->a->forceFill(['closed_at' => now()])->save()],
    'el negocio pasó a otra agencia' => [fn (AgencyWorld $w, ChannelAccount $a) => $w->a->forceFill(['account_id' => $w->foreign->id])->save()],
    'la agencia dejó de serlo' => [fn (AgencyWorld $w, ChannelAccount $a) => $w->agency->forceFill(['type' => 'direct'])->save()],
]);

it('si lo que tardaba en volver termina desconectado, lo dice otra vez: ahora sí hay que hacer algo', function () {
    $w = $this->w;
    $number = agcalNumber($w->a, '+57 300 111 2233', ['status' => 'reconnecting']);
    agcalIn($w->a, fn () => app(ConnectionAlerts::class)->channelReconnecting($number));
    agcalTick($this, 6);
    agcalDrop($number, 'Meta no terminó de reconectarlo.');
    agcalTick($this, 20);
    expect(agcalMails($w->owner))->toBe(['Pinturas La 14: WhatsApp +57 300 111 2233 todavía no vuelve', 'Pinturas La 14: WhatsApp +57 300 111 2233 se desconectó'])
        ->and(AgencyAlert::withoutWorkspaceScope()->count())->toBe(1);
    // El aviso del negocio no trae motivo mientras Meta reconecta: aquí se dice qué hacer.
    expect(agcalBell($w->owner)[0]->body)->toContain('WhatsApp Business')->toContain('internet')->and(agcalBell($w->owner)[1]->body)->toBe('Meta no terminó de reconectarlo.');
    // Que cambie el motivo de algo que ya está dañado no es otro aviso.
    agcalIn($w->a, function () use ($number): void {
        $number->forceFill(['status' => 'active', 'problem' => 'auth', 'problem_since' => now()])->save();
        app(ConnectionAlerts::class)->channelProblem($number);
    });
    agcalTick($this, 20);
    expect(agcalMails($w->owner))->toHaveCount(2);
    agcalIn($w->a, fn () => app(ChannelHealth::class)->recovered($number->refresh()));
    agcalTick($this, 1);
    agcalTick($this, 20);
    expect(agcalMails($w->owner))->toHaveCount(3);
});

it('la lista de clientes de la agencia dice lo mismo que el aviso, y deja de decirlo cuando vuelve', function () {
    $w = $this->w;
    $row = fn (Workspace $ws) => collect($this->actingAs($w->owner)->getJson($w->api($w->a, 'agency/overview'))->assertOk()->json('clients'))->firstWhere('id', $ws->publicId());
    // A Pinturas le falla el pago de un número y su web no envía datos; Café Sierra se quedó sin su único WhatsApp.
    $number = agcalNumber($w->a, '+57 300 222 0001', ['problem' => 'billing', 'problem_since' => now()]);
    [$site] = $this->connectedSite($w->a, 'pinturas.co');
    agcalIn($w->a, function () use ($w, $number, $site): void {
        app(ConnectionAlerts::class)->channelProblem($number);
        app(SiteAlerts::class)->review($w->a, $site, [['key' => 'server_silent', 'severity' => 'critical', 'params' => ['hours' => 25]]]);
    });
    agcalDrop(agcalNumber($w->b));

    $paint = $row($w->a);
    expect($paint['fallen'])->toBe([['text' => 'WhatsApp +57 300 222 0001 dejó de enviar', 'covers' => 'whatsapp_problem'], ['text' => 'pinturas.co dejó de enviar datos', 'covers' => 'site_degraded']])
        ->and($paint['state']['reason'])->toBe('fallen')->and($paint['state']['level'])->toBe('critical');
    // Lo que ya dice una señal más urgente («WhatsApp desconectado…») no se repite.
    expect($row($w->b)['state']['reason'])->toBe('whatsapp_down')->and($row($w->b)['fallen'])->toBe([])->and($row($w->b)['state']['signals'])->not->toContain('fallen');

    agcalIn($w->a, fn () => $number->forceFill(['problem' => null, 'problem_since' => null, 'alert_state' => null])->save());
    agcalTick($this, 6);
    expect(array_column($row($w->a)['fallen'], 'text'))->toBe(['pinturas.co dejó de enviar datos']);
});

it('de noche el celular no suena, y que algo volvió nunca suena', function () {
    $w = $this->w;
    agcalOwn($this);
    $number = agcalDrop(agcalNumber($w->a));
    $this->travelTo(CarbonImmutable::parse('2026-11-20 23:10:00', 'America/Bogota'));
    agcalTick($this);
    $this->travelTo(CarbonImmutable::parse('2026-11-21 10:00:00', 'America/Bogota'));
    agcalRestore($number);
    agcalTick($this);
    agcalTick($this, 6);
    expect(array_column($this->push->sent, 'ring'))->toBe([false, false]);
});

it('las que ya terminaron se borran a los 90 días', function () {
    $number = agcalDrop(agcalNumber($this->w->a));
    agcalDrop(agcalNumber($this->w->b));
    agcalTick($this, 6);
    agcalRestore($number);
    agcalTick($this, 1);
    agcalTick($this, 20);
    $this->travel(89)->days();
    $this->artisan('igr:retention:purge')->assertSuccessful();
    expect(AgencyAlert::withoutWorkspaceScope()->count())->toBe(2);
    $this->travel(2)->days();
    $this->artisan('igr:retention:purge')->assertSuccessful();
    // La que sigue abierta queda: hace falta para saber cuándo vuelve.
    expect(AgencyAlert::withoutWorkspaceScope()->pluck('workspace_id')->all())->toBe([$this->w->b->id]);
});
