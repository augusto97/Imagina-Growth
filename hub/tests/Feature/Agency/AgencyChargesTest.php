<?php

use App\Domain\Agency\Mail\ChargesDueMail;
use App\Domain\Inbox\Push\FakePushNotifier;
use App\Domain\Notices\Models\Notice;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Agency\AgencyWorld;

/*
 * «Hoy te toca cobrarle a…» (0.94.0, docs/diseno/para-la-agencia.md §5): un aviso el día elegido, en la app y por correo, uno solo con todos los de
 * ese día y solo para los dueños de la agencia. «Ya le cobré» lo marca; no marcarlo no cambia ninguna cuenta. Se apaga en «Mis avisos».
 */

beforeEach(function () {
    config(['mail.default' => 'array', 'mail.from.address' => 'no-responder@imagina.test', 'mail.from.name' => 'Imagina Growth']);
    $this->travelTo(CarbonImmutable::parse('2026-11-03 10:00:00', 'America/Bogota'));
    $this->w = AgencyWorld::make($this);
    $this->own = agchgClient($this, 'Imagina La Web', $this->w->owner, '2024-01-10 12:00:00');
    foreach ([$this->w->a, $this->w->b] as $ws) {
        $ws->forceFill(['created_at' => '2025-02-10 12:00:00'])->save();
    }
    DB::table('accounts')->where('id', $this->w->agency->id)->update(['plan_id' => 'agencias', 'country' => 'CO']);
    Mail::fake();
    $this->push = FakePushNotifier::install();
});

function agchgClient(object $t, string $name, ?User $owner = null, string $since = '2025-06-10 12:00:00'): Workspace
{
    $ws = $t->workspaceFor($owner ?? $t->userWith2fa(), $name);
    $old = $ws->account_id;
    $ws->forceFill(['account_id' => $t->w->agency->id, 'created_at' => $since])->save();
    DB::table('accounts')->where('id', $old)->delete();

    return $ws->refresh();
}

/** @param array<string, mixed> $terms */
function agchgPrice(object $t, Workspace $client, int|string $amount, array $terms = []): void
{
    $t->actingAs($t->w->owner)->putJson($t->w->api($t->own, 'agency/clients/'.$client->publicId().'/price'), $terms + ['amount' => $amount, 'currency' => 'COP', 'every' => 'month', 'day' => 5])->assertOk();
}

/** El reloj de cada hora, a esa hora de Bogotá. */
function agchgClock(object $t, string $local): void
{
    $t->travelTo(CarbonImmutable::parse($local, 'America/Bogota'));
    $t->artisan('igr:agency:charges')->assertSuccessful();
}

/** @return list<array{title: string, body: string|null, url: string|null}> los avisos de cobro de esa persona */
function agchgTold(User $user): array
{
    return Notice::withoutWorkspaceScope()->where('user_id', $user->id)->where('kind', 'agency.charge_due')->orderBy('created_at')->orderBy('id')->get()
        ->map(fn (Notice $n): array => ['title' => (string) $n->title, 'body' => $n->body, 'url' => $n->url])->all();
}

/** @return list<array<string, mixed>> */
function agchgDue(object $t): array
{
    return $t->actingAs($t->w->owner)->getJson($t->w->api($t->own, 'agency/earnings'))->assertOk()->json('accounts.0.due');
}

it('avisa el día del cobro, uno solo con todos, y una sola vez', function () {
    $third = agchgClient($this, 'Taller Ruta 40');
    agchgPrice($this, $this->w->a, 400000, ['day' => 31]);
    agchgPrice($this, $this->w->b, 120, ['currency' => 'USD', 'day' => 30]);
    agchgPrice($this, $third, 250000, ['day' => 29]);

    agchgClock($this, '2026-11-30 07:10:00'); // antes de las 8 no
    expect(agchgTold($this->w->owner))->toBe([]);
    // Noviembre tiene 30 días: el del 31 también es hoy. El del 29 fue ayer.
    agchgClock($this, '2026-11-30 08:10:00');
    agchgClock($this, '2026-11-30 09:10:00');
    expect(agchgTold($this->w->owner))->toBe([['title' => 'Hoy te toca cobrarles a 2 clientes', 'body' => 'Café Sierra, US$120,00 · Pinturas La 14, $400.000', 'url' => '/w/'.$this->own->publicId().'/agencia']]);
    Mail::assertQueuedCount(1);
    Mail::assertQueued(ChargesDueMail::class, function (ChargesDueMail $m) {
        $html = $m->render();

        return $m->hasTo($this->w->owner->email) && str_contains($m->envelope()->subject, 'Hoy te toca cobrarles a 2 clientes')
            && str_contains($html, 'Pinturas La 14') && str_contains($html, '$400.000') && str_contains($html, 'US$120,00') && ! str_contains($html, 'Taller Ruta 40');
    });
    expect($this->push->sent)->toBe([]);

    agchgClock($this, '2026-12-05 08:10:00');
    expect(agchgTold($this->w->owner))->toHaveCount(1);
    agchgClock($this, '2026-12-31 08:10:00');
    expect(agchgTold($this->w->owner)[1])->toMatchArray(['title' => 'Hoy te toca cobrarle a Pinturas La 14', 'body' => '$400.000']);
});

it('un trimestre y un año, solo en sus meses', function () {
    agchgPrice($this, $this->w->a, 900000, ['every' => 'quarter', 'day' => 10, 'month' => 12]);
    agchgPrice($this, $this->w->b, 3000000, ['every' => 'year', 'day' => 10, 'month' => 2]);
    foreach (['2026-11-10', '2026-12-10', '2027-01-10', '2027-02-10', '2027-03-10', '2027-04-10'] as $day) {
        agchgClock($this, $day.' 08:10:00');
    }
    expect(array_column(agchgTold($this->w->owner), 'title'))->toBe(['Hoy te toca cobrarle a Pinturas La 14', 'Hoy te toca cobrarle a Café Sierra', 'Hoy te toca cobrarle a Pinturas La 14'])
        ->and(agchgTold($this->w->owner)[1]['body'])->toBe('$3.000.000 del año')->and(agchgTold($this->w->owner)[0]['body'])->toBe('$900.000 de tres meses');
});

it('le llega a cada dueño de la agencia y a nadie más', function () {
    $second = $this->userWith2fa(['name' => 'Socia']);
    $this->w->agency->users()->attach($second->id, ['role' => 'agency_owner']);
    agchgPrice($this, $this->w->a, 400000);
    agchgClock($this, '2026-11-05 08:10:00');

    expect(agchgTold($this->w->owner))->toHaveCount(1)->and(agchgTold($second))->toHaveCount(1)
        ->and(agchgTold($this->w->member))->toBe([])->and(agchgTold($this->w->clientOwnerA))->toBe([])->and(agchgTold($this->w->foreignOwner))->toBe([]);
    Mail::assertQueuedCount(2);
});

it('«Ya le cobré» lo quita de la lista, se deshace y no cambia ninguna cuenta', function () {
    agchgPrice($this, $this->w->a, 400000, ['day' => 5]);
    agchgPrice($this, $this->w->b, 300000, ['day' => 8]);
    agchgClock($this, '2026-11-08 08:10:00');
    $id = fn (Workspace $ws): string => $ws->publicId();
    expect(agchgDue($this))->toBe([
        ['id' => $id($this->w->b), 'name' => 'Café Sierra', 'on' => '2026-11-08', 'amount' => '300000.00', 'currency' => 'COP'],
        ['id' => $id($this->w->a), 'name' => 'Pinturas La 14', 'on' => '2026-11-05', 'amount' => '400000.00', 'currency' => 'COP'],
    ]);
    $mark = fn (array $clients, bool $charged) => $this->actingAs($this->w->owner)->postJson($this->w->api($this->own, 'agency/earnings/charged'), ['clients' => $clients, 'charged' => $charged]);
    $both = [['id' => $id($this->w->a), 'on' => '2026-11-05'], ['id' => $id($this->w->b), 'on' => '2026-11-08']];

    $res = $mark($both, true)->assertOk();
    expect($res->json('accounts.0.due'))->toBe([])->and($res->json('accounts.0.income.0.amount'))->toBe('700000.00');
    expect(array_column($mark([$both[0]], false)->json('accounts.0.due'), 'name'))->toBe(['Pinturas La 14']);
    // Un cobro que ya no es el que está a la vista no marca nada.
    $mark([['id' => $id($this->w->a), 'on' => '2026-10-05']], true)->assertOk();
    expect(array_column(agchgDue($this), 'name'))->toBe(['Pinturas La 14']);
    $mark([], true)->assertStatus(422);

    // El mes siguiente vuelve a tocar.
    agchgClock($this, '2026-12-08 08:10:00');
    expect(array_column(agchgDue($this), 'on'))->toBe(['2026-12-08', '2026-12-05']);
});

it('marcado antes de que salga el aviso, ya no avisa', function () {
    agchgPrice($this, $this->w->a, 400000, ['day' => 5]);
    $this->travelTo(CarbonImmutable::parse('2026-11-05 07:00:00', 'America/Bogota'));
    $this->actingAs($this->w->owner)->postJson($this->w->api($this->own, 'agency/earnings/charged'), ['clients' => [['id' => $this->w->a->publicId(), 'on' => '2026-11-05']], 'charged' => true])->assertOk();
    agchgClock($this, '2026-11-05 08:10:00');
    expect(agchgTold($this->w->owner))->toBe([]);
});

it('al poner un precio no reclama el cobro que ya pasó; el de hoy lo muestra sin avisar', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-20 10:00:00', 'America/Bogota'));
    agchgPrice($this, $this->w->a, 400000, ['day' => 5]);
    agchgPrice($this, $this->w->b, 300000, ['day' => 20]);
    expect(array_column(agchgDue($this), 'name'))->toBe(['Café Sierra']);
    agchgClock($this, '2026-11-20 11:10:00');
    expect(agchgTold($this->w->owner))->toBe([]);

    // Corregir el valor el mismo día no lo vuelve a reclamar ni lo da por cobrado.
    agchgPrice($this, $this->w->b, 320000, ['day' => 20]);
    expect(agchgDue($this)[0])->toMatchArray(['name' => 'Café Sierra', 'amount' => '320000.00']);
    // Mover el cobro a un día que falta lo deja por cobrar.
    agchgPrice($this, $this->w->a, 400000, ['day' => 25]);
    agchgClock($this, '2026-11-25 08:10:00');
    expect(agchgTold($this->w->owner))->toHaveCount(1)->and(array_column(agchgDue($this), 'name'))->toBe(['Pinturas La 14', 'Café Sierra']);
});

it('un cambio de precio con un cobro sin marcar deja ese cobro como estaba', function () {
    agchgPrice($this, $this->w->a, 400000, ['day' => 5]);
    $this->travelTo(CarbonImmutable::parse('2026-11-10 10:00:00', 'America/Bogota'));
    agchgPrice($this, $this->w->a, 500000, ['day' => 5]);
    expect(agchgDue($this)[0])->toMatchArray(['on' => '2026-11-05', 'amount' => '400000.00']);
    agchgPrice($this, $this->w->a, 500000, ['day' => 5, 'this_month' => true]);
    expect(agchgDue($this)[0])->toMatchArray(['on' => '2026-11-05', 'amount' => '500000.00']);
});

it('quien está en pausa o se fue antes de su cobro no sale; quien se fue debiendo, sí', function () {
    $owes = agchgClient($this, 'Se fue debiendo');
    agchgPrice($this, $this->w->a, 400000, ['day' => 20]);
    agchgPrice($this, $this->w->b, 300000, ['day' => 20]);
    agchgPrice($this, $owes, 200000, ['day' => 5]);
    $this->travelTo(CarbonImmutable::parse('2026-11-10 10:00:00', 'America/Bogota'));
    $this->actingAs($this->w->owner)->deleteJson($this->w->api($this->own, 'agency/clients/'.$this->w->a->publicId().'/price'))->assertOk();
    foreach ([$this->w->b, $owes] as $ws) {
        $ws->forceFill(['status' => 'closed', 'closed_at' => now()])->save();
    }
    agchgClock($this, '2026-11-20 08:10:00');
    expect(agchgTold($this->w->owner))->toBe([])->and(array_column(agchgDue($this), 'name'))->toBe(['Se fue debiendo']);
    // A los 31 días deja de estar a la vista.
    agchgClock($this, '2026-12-06 08:10:00');
    expect(agchgDue($this))->toBe([]);
});

it('se apaga en «Mis avisos», que solo lo muestra a los dueños y no toca lo demás', function () {
    $url = $this->w->api($this->own, 'notices/preferences');
    $data = $this->actingAs($this->w->owner)->getJson($url)->assertOk();
    expect($data->json('settings.agency_charges'))->toBe(['in_app' => true, 'email' => true])->and($data->json('channels.agency_charges'))->toBe(['in_app', 'email']);
    expect($this->actingAs($this->w->member)->getJson($this->w->api($this->w->a, 'notices/preferences'))->assertOk()->json('channels'))->toHaveKey('agency')->not->toHaveKey('agency_charges');
    // Quien no es dueño no puede prenderlo a la fuerza.
    $this->actingAs($this->w->member)->putJson($this->w->api($this->w->a, 'notices/preferences'), ['settings' => ['agency_charges' => ['in_app' => false]]])->assertOk();
    expect(DB::table('account_user')->where('user_id', $this->w->member->id)->value('notices'))->toBeNull();

    $this->actingAs($this->w->owner)->putJson($url, ['settings' => ['agency' => ['push' => false], 'agency_charges' => ['in_app' => true, 'email' => false]]])->assertOk();
    // Cambiar lo otro después no lo borra.
    $saved = $this->putJson($url, ['settings' => ['agency' => ['email' => false]]])->assertOk();
    expect($saved->json('settings.agency_charges'))->toBe(['in_app' => true, 'email' => false])->and($saved->json('settings.agency'))->toBe(['in_app' => true, 'email' => false, 'push' => false]);

    agchgPrice($this, $this->w->a, 400000);
    agchgClock($this, '2026-11-05 08:10:00');
    expect(agchgTold($this->w->owner))->toHaveCount(1);
    Mail::assertNothingQueued();
});

it('una agencia sin negocio propio también lo recibe, con la hora de su primer cliente', function () {
    DB::table('workspace_user')->where('workspace_id', $this->own->id)->delete();
    DB::table('workspaces')->where('id', $this->own->id)->delete();
    $this->actingAs($this->w->owner)->putJson($this->w->api($this->w->a, 'agency/clients/'.$this->w->a->publicId().'/price'), ['amount' => 400000, 'currency' => 'COP', 'every' => 'month', 'day' => 5])->assertOk();
    agchgClock($this, '2026-11-05 08:10:00');
    expect(agchgTold($this->w->owner))->toHaveCount(1)->and(agchgTold($this->w->clientOwnerA))->toBe([]);
});
