<?php

use App\Domain\Agency\Models\AccountBranding;
use App\Domain\Approvals\Mail\RequesterMail;
use App\Domain\Approvals\Models\ApprovalRequest;
use App\Domain\Approvals\Support\ApprovalLink;
use App\Domain\Approvals\Support\CurrentApproval;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Inbox\Push\FakePushNotifier;
use App\Domain\Notices\Models\Notice;
use App\Domain\Notices\Support\NoticePreferences;
use App\Domain\Workspaces\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Agency\AgencyWorld;
use Tests\Feature\Approvals\ApprovalFixtures;

/*
 * La agencia arma la campaña y el cliente la aprueba (0.94.0, docs/diseno/para-la-agencia.md §3): a la agencia le llega la respuesta aunque no
 * sea del equipo del cliente, y que apruebe la agencia no es que apruebe el cliente.
 */

uses(ApprovalFixtures::class);

beforeEach(function () {
    config(['mail.default' => 'array', 'mail.from.address' => 'hola@growth.test']);
    $this->travelTo(CarbonImmutable::parse('2026-11-23 10:00:00', 'America/Bogota'));
    $this->w = AgencyWorld::make($this);
    Mail::fake();
    FakePushNotifier::install();
    // El negocio A, con su correo conectado y una campaña que arma la agencia.
    $this->campaignWorkspace();
    $this->owner = $this->w->member;
    DB::table('channel_accounts')->where('workspace_id', $this->ws->id)->update(['workspace_id' => $this->w->a->id]);
    $this->ws = $this->w->a;
    $this->campaign = $this->readyCampaign([$this->segmentOf('Clientes', [$this->contact('Rosa')])], ['send_mode' => 'scheduled', 'send_at' => '2026-11-26T15:00:00Z'], 'email');
});

function apqClient(object $test, User $who, string $method, string $path, array $data = [])
{
    return $test->actingAs($who)->json($method, $test->w->api($test->w->a, $path), $data);
}

it('la agencia se la pide al dueño del cliente, él la aprueba en la app y a la agencia le llega a su campana y su correo', function () {
    $options = apqClient($this, $this->w->member, 'GET', 'approvals/options?campaigns[]='.$this->campaign->publicId())->assertOk();
    expect(array_column($options->json('people'), 'name'))->toBe(['Carla Cliente']); // quien entra por la agencia no es del equipo

    $request = apqClient($this, $this->w->member, 'POST', 'approvals', ['campaigns' => [$this->campaign->publicId()], 'to' => ['user' => $this->w->clientOwnerA->publicId()], 'on_approve' => 'send'])->assertCreated();
    $bell = Notice::withoutWorkspaceScope()->where('user_id', $this->w->clientOwnerA->id)->where('kind', 'campaign.approval_asked')->sole();
    expect($bell->url)->toBe('/w/'.$this->w->a->publicId().'/aprobar/'.$request->json('id'))->and($bell->title)->toContain('Beto te pide aprobar una campaña de Pinturas La 14');

    // Que la responda la agencia no vale: es de Carla.
    $item = $request->json('items.0');
    apqClient($this, $this->w->member, 'POST', 'approvals/'.$request->json('id').'/answer', ['approve' => [$item['id'] => $item['fingerprint']]])->assertForbidden();
    apqClient($this, $this->w->clientOwnerA, 'POST', 'approvals/'.$request->json('id').'/answer', ['approve' => [$item['id'] => $item['fingerprint']]])->assertOk()->assertJsonPath('items.0.status', 'approved');
    expect($this->campaign->refresh()->status)->toBe(Campaign::SCHEDULED);

    $told = Notice::withoutWorkspaceScope()->where('user_id', $this->w->member->id)->where('kind', 'campaign.approval_approved')->sole();
    expect($told->title)->toBe('Carla aprobó «Black Friday VIP» · Pinturas La 14')
        ->and(str_replace("\u{a0}", ' ', (string) $told->body))->toBe('Sale sola: jueves 26 de noviembre a las 10:00 a. m.')
        ->and($told->url)->toBe('/w/'.$this->w->a->publicId().'/campanas/'.$this->campaign->publicId());
    Mail::assertQueued(RequesterMail::class, fn (RequesterMail $m) => $m->hasTo($this->w->member->email) && str_contains($m->url, '/w/'.$this->w->a->publicId().'/campanas/'));
    // La otra persona de la agencia no la pidió: no le llega nada.
    expect(Notice::withoutWorkspaceScope()->where('user_id', $this->w->owner->id)->where('kind', 'like', 'campaign.%')->count())->toBe(0);
});

it('la agencia abre el enlace para ver cómo quedó y no puede aprobar por su cliente, ni aunque se llame igual', function () {
    $this->w->member->forceFill(['name' => 'Carla Cliente'])->save();
    $request = apqClient($this, $this->w->owner, 'POST', 'approvals', ['campaigns' => [$this->campaign->publicId()], 'to' => ['name' => 'Carla', 'channel' => 'whatsapp', 'contact' => '300 123 4567'], 'on_approve' => 'send'])->assertCreated();
    $item = $request->json('items.0');
    $link = parse_url($request->json('share.link'), PHP_URL_PATH).'?ver=1';
    $approve = ['do' => 'approve:'.$item['id'], 'seen' => [$item['id'] => $item['fingerprint']]];
    foreach ([$this->w->owner, $this->w->member] as $who) {
        $this->apqPanel($who);
        $this->get($link)->assertOk()->assertSee('Así lo ve Carla.')->assertDontSee('<form', false);
        $this->post($link, $approve)->assertStatus(303);
        expect($this->campaign->refresh()->status)->toBe(Campaign::DRAFT);
    }
    // Carla tiene cuenta y se la mandaron por WhatsApp: es ella.
    $this->apqPanel($this->w->clientOwnerA);
    $this->get($link)->assertOk()->assertSee('Respondes como Carla.');
    $this->post($link, $approve)->assertStatus(303);
    expect($this->campaign->refresh()->status)->toBe(Campaign::SCHEDULED)->and($this->inWs(fn () => CurrentApproval::of($this->campaign))->answered_by)->toBe($this->w->clientOwnerA->id);
});

it('«Toda campaña necesita aprobación»: la prende la agencia, queda en el registro, y ella no puede aprobarse sola', function () {
    apqClient($this, $this->w->owner, 'PUT', 'approvals/rule', ['required' => true, 'users' => [], 'guest' => null])->assertOk()->assertJsonPath('approvers', ['Carla Cliente'])->assertJsonPath('can_approve', false);
    expect(DB::table('audit_logs')->where('action', 'workspace.campaign_approval_on')->where('workspace_id', $this->w->a->id)->value('user_id'))->toBe($this->w->owner->id);

    foreach ([$this->w->owner, $this->w->member] as $who) {
        $refused = apqClient($this, $who, 'POST', 'campaigns/'.$this->campaign->publicId().'/schedule')->assertUnprocessable();
        expect($refused->json('errors.approval.0'))->toContain('Pídesela a Carla Cliente');
    }
    expect($this->campaign->refresh()->status)->toBe(Campaign::DRAFT);
    apqClient($this, $this->w->clientOwnerA, 'POST', 'campaigns/'.$this->campaign->publicId().'/review')->assertOk();
    apqClient($this, $this->w->clientOwnerA, 'POST', 'campaigns/'.$this->campaign->publicId().'/schedule')->assertOk()->assertJsonPath('approval.who', 'Carla');
});

it('si el cliente no tiene cuenta, la regla pide decir quién aprueba', function () {
    DB::table('workspace_user')->where('workspace_id', $this->w->a->id)->delete();
    apqClient($this, $this->w->owner, 'PUT', 'approvals/rule', ['required' => true, 'users' => [], 'guest' => null])->assertUnprocessable()->assertJsonValidationErrors('people');
    apqClient($this, $this->w->owner, 'PUT', 'approvals/rule', ['required' => true, 'users' => [], 'guest' => ['name' => 'Laura Gómez', 'channel' => 'whatsapp', 'contact' => '300 123 4567']])->assertOk()
        ->assertJsonPath('approvers', ['Laura Gómez'])->assertJsonPath('guest.contact', '+57 300 1234567');
    expect((string) DB::table('workspaces')->where('id', $this->w->a->id)->value('settings'))->not->toContain('Laura')->not->toContain('300');
});

it('otro cliente de la misma agencia y otra agencia no ven nada de esto', function () {
    $id = apqClient($this, $this->w->member, 'POST', 'approvals', ['campaigns' => [$this->campaign->publicId()], 'to' => ['name' => 'Laura', 'channel' => 'whatsapp', 'contact' => '3001234567'], 'on_approve' => 'send'])->assertCreated()->json('id');
    foreach ([$this->w->clientOwnerB, $this->w->foreignOwner] as $who) {
        foreach (['approvals/'.$id, 'approvals/rule', 'campaigns/'.$this->campaign->publicId().'/approvals'] as $path) {
            apqClient($this, $who, 'GET', $path)->assertNotFound();
        }
    }
    // Ni la agencia ve los contactos de un cliente en otro.
    $options = $this->actingAs($this->w->member)->getJson($this->w->api($this->w->b, 'approvals/options?campaigns[]='.$this->campaign->publicId()));
    $options->assertNotFound();
});

it('si quien la pidió ya no está, se le cuenta al dueño del negocio', function () {
    $request = apqClient($this, $this->w->member, 'POST', 'approvals', ['campaigns' => [$this->campaign->publicId()], 'to' => ['name' => 'Laura', 'channel' => 'whatsapp', 'contact' => '3001234567'], 'on_approve' => 'send'])->assertCreated();
    DB::table('account_user')->where('user_id', $this->w->member->id)->delete();
    $this->travelTo('2026-11-26 14:59:00');
    $this->artisan('igr:approvals:tick')->assertSuccessful();

    expect($request->json('items.0.status'))->toBe('waiting')
        ->and($this->inWs(fn () => CurrentApproval::of($this->campaign))->status)->toBe('expired')
        ->and(Notice::withoutWorkspaceScope()->where('user_id', $this->w->clientOwnerA->id)->where('kind', 'campaign.approval_expired')->sole()->title)->toBe('No salió «Black Friday VIP»: Laura no alcanzó a aprobarla');
});

it('quien apagó los correos de sus clientes no recibe correo, pero la campana sí le dice qué pasó', function () {
    DB::table('account_user')->where('user_id', $this->w->member->id)->update(['notices' => json_encode(['email' => false, 'push' => false])]);
    $request = apqClient($this, $this->w->member, 'POST', 'approvals', ['campaigns' => [$this->campaign->publicId()], 'to' => ['user' => $this->w->clientOwnerA->publicId()], 'on_approve' => 'notify'])->assertCreated();
    $item = $request->json('items.0');
    apqClient($this, $this->w->clientOwnerA, 'POST', 'approvals/'.$request->json('id').'/answer', ['change' => $item['id'], 'seen' => $item['fingerprint'], 'comment' => 'Que salga el viernes'])->assertOk()->assertJsonPath('items.0.status', 'changes');
    Mail::assertNotQueued(RequesterMail::class);
    expect(Notice::withoutWorkspaceScope()->where('user_id', $this->w->member->id)->where('kind', 'campaign.approval_changes')->sole()->body)->toBe('Que salga el viernes')
        ->and(NoticePreferences::GROUPS)->toContain('campaigns');
});

it('el enlace lleva la marca de la agencia; sin ella, la del negocio', function (bool $brand) {
    if ($brand) {
        AccountBranding::query()->create(['account_id' => $this->w->agency->id, 'brand_name' => 'Imagina La Web', 'primary_color' => '#0f766e', 'white_label' => true]);
    }
    $id = apqClient($this, $this->w->member, 'POST', 'approvals', ['campaigns' => [$this->campaign->publicId()], 'to' => ['name' => 'Laura', 'channel' => 'whatsapp', 'contact' => '3001234567'], 'on_approve' => 'send'])->assertCreated()->json('id');
    $link = (string) parse_url($this->inWs(fn () => ApprovalLink::url($this->w->a->refresh(), ApprovalRequest::findByPublicId($id))), PHP_URL_PATH);
    app('auth')->forgetGuards();
    $page = (string) $this->withHeader('User-Agent', 'Mozilla/5.0 (Linux; Android 14; SM-A155M) AppleWebKit/537.36 Chrome/129.0.0.0 Mobile Safari/537.36')->get($link)->assertOk()->getContent();

    // Nunca dice nada de otro cliente.
    expect($page)->toContain('la preparó para Pinturas La 14')->not->toContain((string) $this->w->b->name)
        ->toContain($brand ? '<title>Aprobar una campaña · Imagina La Web</title>' : '<title>Aprobar una campaña · Pinturas La 14</title>');
    expect(str_contains($page, 'Con Imagina Growth'))->toBe(! $brand)->and(stripos($page, '#0f766e') !== false)->toBe($brand);
})->with(['con marca' => true, 'sin marca' => false]);
