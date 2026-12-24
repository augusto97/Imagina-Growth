<?php

use App\Domain\Agency\Mail\AgencyAlertMail;
use App\Domain\Agency\Models\AgencyAlert;
use App\Domain\Connections\Support\ConnectionAlerts;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Notices\Models\Notice;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Agency\AgencyWorld;

/*
 * Lo que se le cae a un cliente solo lo sabe su agencia (0.87.0): con dos agencias y clientes caídos a la vez, a cada una le llegan los
 * suyos y ningún aviso nombra al de la otra. Los ajustes de «Clientes de tu agencia» son de cada persona en cada agencia.
 */

beforeEach(function () {
    config(['mail.default' => 'array', 'mail.from.address' => 'no-responder@imagina.test', 'mail.from.name' => 'Imagina Growth']);
    $this->w = AgencyWorld::make($this);
    Mail::fake();
});

function agcalTenancyDrop(Workspace $ws, string $phone): void
{
    app(CurrentWorkspace::class)->run($ws, function () use ($ws, $phone): void {
        $account = ChannelAccount::query()->create(['workspace_id' => $ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'WhatsApp', 'identity' => $phone,
            'status' => 'disconnected', 'last_error' => 'Se quitó el permiso.', 'is_default' => true]);
        app(ConnectionAlerts::class)->channelDisconnected($account);
    });
}

it('cada agencia recibe solo lo de sus clientes', function () {
    $w = $this->w;
    agcalTenancyDrop($w->a, '+57 300 000 0001');
    agcalTenancyDrop($w->b, '+57 300 000 0002');
    agcalTenancyDrop($w->c, '+52 55 0000 0003');
    $this->travel(6)->minutes();
    $this->artisan('igr:agency:alerts')->assertSuccessful();

    $text = fn (string $userId): string => Notice::withoutWorkspaceScope()->where('user_id', $userId)->where('kind', 'like', 'agency.%')->get()->map(fn (Notice $n) => $n->title.' '.$n->body.' '.$n->url)->implode("\n");
    expect($text($w->owner->id))->toContain('Pinturas La 14')->toContain('Café Sierra')->not->toContain('Tienda Ajena')->not->toContain($w->c->publicId())
        ->and($text($w->foreignOwner->id))->toContain('Tienda Ajena')->not->toContain('Pinturas')->not->toContain('Café Sierra');
    foreach ([[$w->owner, 'Tienda Ajena'], [$w->member, 'Tienda Ajena'], [$w->foreignOwner, 'Café Sierra']] as [$person, $never]) {
        $mails = Mail::queued(AgencyAlertMail::class, fn (AgencyAlertMail $m) => $m->hasTo($person->email));
        expect($mails)->toHaveCount(1)->and($mails->first()->render().$mails->first()->envelope()->subject)->not->toContain($never);
    }
    // Los dueños de cada negocio no reciben nada de los demás.
    foreach ([$w->clientOwnerA, $w->clientOwnerB] as $client) {
        expect($text($client->id))->toBe('');
        Mail::assertNotQueued(AgencyAlertMail::class, fn (AgencyAlertMail $m) => $m->hasTo($client->email));
    }
    // Con un negocio activo solo se ve lo de ese negocio, cifrado en la base.
    expect(app(CurrentWorkspace::class)->run($w->a, fn () => AgencyAlert::query()->pluck('workspace_id')->all()))->toBe([$w->a->id])
        ->and(DB::table('agency_alerts')->pluck('label')->implode(' '))->not->toContain('300 000');
});

it('la lista de clientes de cada agencia solo dice lo que se les cayó a los suyos', function () {
    $w = $this->w;
    foreach ([[$w->a, '+57 300 000 0001'], [$w->c, '+52 55 0000 0003']] as [$ws, $phone]) {
        app(CurrentWorkspace::class)->run($ws, fn () => app(ConnectionAlerts::class)->channelProblem(ChannelAccount::query()->forceCreate(['workspace_id' => $ws->id, 'channel' => 'whatsapp',
            'provider' => 'meta_cloud', 'display_name' => 'WhatsApp', 'identity' => $phone, 'status' => 'active', 'problem' => 'billing', 'problem_since' => now(), 'is_default' => true])));
    }
    $fallen = fn (User $who, Workspace $from): array => collect($this->actingAs($who)->getJson($w->api($from, 'agency/overview'))->assertOk()->json('clients'))
        ->flatMap(fn (array $c): array => array_column($c['fallen'], 'text'))->all();
    expect($fallen($w->owner, $w->a))->toBe(['WhatsApp +57 300 000 0001 dejó de enviar'])
        ->and($fallen($w->foreignOwner, $w->c))->toBe(['WhatsApp +52 55 0000 0003 dejó de enviar']);
});

it('lo de una agencia no se queda con lo de otra: quien trabaja en dos elige por separado', function () {
    $w = $this->w;
    $w->foreign->users()->attach($w->owner->id, ['role' => 'agency_member']);
    $this->actingAs($w->owner)->putJson($w->api($w->a, 'notices/preferences'), ['settings' => ['agency' => ['email' => false]]])->assertOk()->assertJsonPath('settings.agency.email', false);
    $this->actingAs($w->owner)->getJson($w->api($w->c, 'notices/preferences'))->assertOk()->assertJsonPath('settings.agency.email', true);
    $this->actingAs($w->foreignOwner)->putJson($w->api($w->a, 'notices/preferences'), ['settings' => ['agency' => ['email' => false]]])->assertNotFound();

    agcalTenancyDrop($w->a, '+57 300 000 0001');
    agcalTenancyDrop($w->c, '+52 55 0000 0003');
    $this->travel(6)->minutes();
    $this->artisan('igr:agency:alerts')->assertSuccessful();
    $mine = Mail::queued(AgencyAlertMail::class, fn (AgencyAlertMail $m) => $m->hasTo($w->owner->email));
    expect($mine)->toHaveCount(1)->and($mine->first()->envelope()->subject)->toContain('Tienda Ajena');
});
