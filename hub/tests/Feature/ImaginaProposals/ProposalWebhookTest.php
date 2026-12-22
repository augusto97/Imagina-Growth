<?php

use App\Domain\ImaginaBase\Models\BaseConnection;
use App\Domain\ImaginaBase\Models\BaseSync;
use App\Domain\ImaginaProposals\Models\ProposalConnection;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\AuditLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

require_once __DIR__.'/../Leads/LeadsHelpers.php';

/*
 * Imagina Proposals (0.80.0, modulos.md M19): sus avisos firmados anotan en el lead que vieron, firmaron o pagaron la
 * propuesta, y lo pasan a la etapa que eligió el negocio, solo hacia adelante. El formato es el de la 2.57.0 del plugin.
 */

const PRC_SECRET = 'ea1fe1b799b3b586ba3336d8dcec94697299b617';

beforeEach(function () {
    leadsSetUp($this);
    Queue::fake();
    $this->ws->forceFill(['currency' => 'COP'])->save();
    $this->api = "/api/w/{$this->ws->publicId()}/integrations/imagina-proposals";
    $this->contact = leadsContact($this, ['email' => 'ana@ejemplo.co']);
    $this->lead = leadsRow($this, ['contact_id' => $this->contact->id, 'stage' => 'contacted']);
    $this->connect = function (array $stages = []): string {
        $url = $this->actingAs($this->owner)->postJson($this->api)->assertOk()->assertJsonPath('connection.ready', false)->json('connection.url');
        $this->putJson($this->api, ['secret' => PRC_SECRET, 'stages' => $stages])->assertOk()->assertJsonPath('connection.ready', true);

        return (string) parse_url($url, PHP_URL_PATH);
    };
    $this->send = function (string $path, string $event, array $more = [], string $secret = PRC_SECRET, ?string $id = null) {
        $raw = json_encode(['event' => $event, 'event_id' => $id ?? (string) Str::uuid(), 'timestamp' => now()->toIso8601String(), 'data' => $more + [
            'proposal' => ['id' => 54, 'document_number' => 'PROP-0147', 'hash' => '16c49bfb1e185dd3', 'subject' => 'Sitio web de Ana', 'status' => 'viewed', 'total' => 7200000, 'currency' => 'COP', 'public_url' => 'https://negocio.co/propuesta/16c49bfb1e185dd3/'],
            'contact' => ['id' => 6, 'email' => 'Ana@Ejemplo.co'],
        ]]);

        return $this->call('POST', $path, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_IMP_EVENT' => $event, 'HTTP_X_IMP_SIGNATURE' => 'sha256='.hash_hmac('sha256', $raw, $secret)], $raw);
    };
    $this->fresh = fn (): Lead => leadsRun($this, fn () => $this->lead->refresh());
    $this->steps = fn (): array => leadsActivities($this, $this->lead)->where('kind', 'proposal')->map(fn ($a) => $a->data['step'])->values()->all();
});

it('sin elegir etapas, el aviso solo queda anotado en el lead y sin datos que sobren', function () {
    $path = ($this->connect)();
    ($this->send)($path, 'proposal.viewed', id: 'e1')->assertOk();
    ($this->send)($path, 'proposal.viewed', id: 'e1')->assertOk();
    ($this->send)($path, 'proposal.accepted')->assertOk();
    ($this->send)($path, 'proposal.signed')->assertOk();
    ($this->send)($path, 'proposal.created')->assertOk();
    expect(($this->steps)())->toBe(['viewed', 'signed'])->and(($this->fresh)()->stage)->toBe('contacted');
    $saved = (string) DB::table('lead_activities')->where('kind', 'proposal')->value('data');
    expect(json_decode($saved, true))->toEqual(['step' => 'viewed', 'number' => 'PROP-0147', 'total' => '7200000.00', 'currency' => 'COP']);
    $this->getJson($this->api)->assertJsonPath('connection.last_result', 'noted')->assertJsonMissing(['secret' => PRC_SECRET]);
    expect((string) DB::table('proposal_connections')->value('secret'))->not->toContain(PRC_SECRET)
        ->and(leadsRun($this, fn () => AuditLog::query()->where('action', 'imagina_proposals.connected')->count()))->toBe(1);
});

it('con etapas elegidas pasa el lead, nunca hacia atrás, y al ganarlo usa el total de la propuesta', function () {
    $path = ($this->connect)(['viewed' => 'proposal', 'signed' => 'won']);
    ($this->send)($path, 'proposal.viewed')->assertOk();
    expect(($this->fresh)()->stage)->toBe('proposal');
    ($this->send)($path, 'proposal.signed')->assertOk();
    expect(($this->fresh)()->stage)->toBe('won')->and((float) ($this->fresh)()->value_ws)->toBe(7200000.0);
    // Ya ganado: el pago se anota y el lead no se mueve; tampoco si vuelven a ver otra propuesta.
    ($this->send)($path, 'proposal.payment.paid', ['extra' => ['amount' => 7200000, 'currency' => 'COP']])->assertOk();
    ($this->send)($path, 'proposal.viewed', ['proposal' => ['document_number' => 'PROP-0200', 'total' => 1, 'currency' => 'COP']])->assertOk();
    expect(($this->fresh)()->stage)->toBe('won')->and(($this->steps)())->toBe(['viewed', 'signed', 'paid', 'viewed']);
});

it('una propuesta en otra moneda no pone valor, y sin persona o sin lead no crea nada', function () {
    $path = ($this->connect)(['paid' => 'won']);
    leadsRun($this, fn () => $this->lead->forceFill(['value_ws' => '500000.00'])->save());
    ($this->send)($path, 'proposal.viewed', ['contact' => ['id' => 9, 'email' => 'otra@ejemplo.co']])->assertOk();
    $this->getJson($this->api)->assertJsonPath('connection.last_result', 'no_contact');
    ($this->send)($path, 'proposal.payment.paid', ['proposal' => ['document_number' => 'PROP-1', 'total' => 900, 'currency' => 'USD']])->assertOk();
    expect(($this->fresh)()->stage)->toBe('won')->and((float) ($this->fresh)()->value_ws)->toBe(500000.0)->and(leadsAll($this))->toHaveCount(1);
});

it('rechaza la firma mala, el aviso antes del secreto, a quien no administra y la conexión que ya no existe', function () {
    $url = (string) parse_url($this->actingAs($this->owner)->postJson($this->api)->json('connection.url'), PHP_URL_PATH);
    ($this->send)($url, 'webhook.test', secret: '')->assertUnauthorized();
    $this->putJson($this->api, ['secret' => PRC_SECRET, 'stages' => ['viewed' => 'inventada']])->assertUnprocessable();
    $path = ($this->connect = fn () => $url)();
    $this->putJson($this->api, ['secret' => PRC_SECRET])->assertOk();
    ($this->send)($path, 'proposal.viewed', secret: 'otro-secreto-cualquiera')->assertUnauthorized();
    ($this->send)($path, 'webhook.test')->assertOk();
    $this->getJson($this->api)->assertJsonPath('connection.last_result', 'test');
    $this->actingAs($this->addMember($this->ws, WorkspaceRole::Marketing, true))->getJson($this->api)->assertForbidden();
    $this->actingAs($this->owner)->deleteJson($this->api)->assertOk()->assertJsonPath('connection', null);
    ($this->send)($path, 'proposal.viewed')->assertStatus(410);
    expect(($this->steps)())->toBe([]);
});

it('los avisos de un negocio no tocan los leads de otro con el mismo correo', function () {
    $other = $this->workspaceFor($this->owner, 'Otro');
    $this->actingAs($this->owner)->postJson("/api/w/{$other->publicId()}/integrations/imagina-proposals")->assertOk();
    $this->putJson("/api/w/{$other->publicId()}/integrations/imagina-proposals", ['secret' => PRC_SECRET, 'stages' => ['viewed' => 'proposal']])->assertOk();
    $path = (string) parse_url(ProposalConnection::withoutWorkspaceScope()->where('workspace_id', $other->id)->sole()->url(), PHP_URL_PATH);
    ($this->send)($path, 'proposal.viewed')->assertOk();
    expect(($this->fresh)()->stage)->toBe('contacted')->and(($this->steps)())->toBe([]);
    $this->getJson($this->api)->assertJsonPath('connection', null);
});

it('la tarjeta dice que está conectado con la sincronización de Base y con los avisos, sin token (0.80.0)', function () {
    $get = fn (): array => array_column($this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/integrations")->assertOk()->json('ecosystem'), null, 'key');
    expect($get()['base'])->toMatchArray(['connected' => false, 'link' => null, 'way' => 'sync'])->and($get()['crm']['way'])->toBeNull();
    $sync = leadsRun($this, function () {
        $c = BaseConnection::query()->create(['workspace_id' => $this->ws->id, 'base_url' => 'https://base.prueba', 'config' => ['token' => 'x'], 'status' => 'active']);

        return BaseSync::query()->create(['workspace_id' => $this->ws->id, 'connection_id' => $c->id, 'source' => 'contacts', 'list_id' => 4, 'list_name' => 'Clientes', 'fields' => [], 'enabled' => true, 'status' => 'ok', 'last_synced_at' => now()]);
    });
    expect($get()['base']['connected'])->toBeTrue()->and($get()['base']['connections'])->toBe(0)->and($get()['base']['link'])->toMatchArray(['status' => 'ok', 'detail' => 'Clientes']);
    leadsRun($this, fn () => $sync->forceFill(['status' => 'error', 'last_error' => 'La lista ya no existe.'])->save());
    expect($get()['base']['link'])->toMatchArray(['status' => 'error', 'detail' => 'La lista ya no existe.']);
    ($this->connect)();
    expect($get()['proposals'])->toMatchArray(['connected' => true, 'way' => 'signals'])->and($get()['proposals']['link']['status'])->toBe('pending');
});
