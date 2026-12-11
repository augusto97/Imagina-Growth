<?php

use App\Domain\Agency\Models\AgencyTemplate;
use App\Domain\Flows\Models\Flow;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Agency\AgencyWorld;

/*
 * «Copiar esta estrategia a…» y los kits (0.31.0, A3; hub/CLAUDE.md §4): cada agencia ve, copia y aplica solo lo suyo.
 * Lo que una agencia copia o aplica cae solo en el cliente elegido, nunca en los de otra agencia ni en otro de la misma.
 */

function agkTnIn(Workspace $ws, Closure $fn): mixed
{
    return app(CurrentWorkspace::class)->run($ws, $fn);
}

function agkTnReady($test, Workspace $ws, string $host): void
{
    [$site] = $test->connectedSite($ws, $host);
    agkTnIn($ws, fn () => Site::query()->whereKey($site->id)->update(['backfill_state' => json_encode(['status' => 'completed', 'entities' => []])]));
    DB::table('channel_accounts')->insert([
        'id' => strtoupper((string) Str::ulid()), 'workspace_id' => $ws->id, 'channel' => 'email', 'provider' => 'ses',
        'display_name' => 'email', 'status' => 'active', 'is_default' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);
}

beforeEach(function () {
    FakeAiGateway::install();
    $this->w = $w = AgencyWorld::make($this);
    agkTnReady($this, $w->a, 'pinturas.co');
    agkTnReady($this, $w->b, 'cafe.co');
    agkTnReady($this, $w->c, 'ajena.mx');
    $this->actingAs($w->clientOwnerA)->postJson($w->api($w->a, 'strategies/abandoned_cart/activate'))->assertOk();
    // La otra agencia prende la misma estrategia en su cliente C, entrando como agencia.
    $this->actingAs($w->foreignOwner)->postJson($w->api($w->c, 'strategies/abandoned_cart/activate'))->assertOk();
});

it('cada agencia lista y aplica solo sus kits', function () {
    $w = $this->w;
    $mine = $this->actingAs($w->member)->postJson($w->api($w->a, 'agency/kits'), [
        'source_workspace' => $w->a->publicId(), 'name' => 'Kit Imagina', 'business' => 'store', 'agent' => false, 'strategies' => ['abandoned_cart'],
    ])->assertCreated()->json('kit.id');
    $theirs = $this->actingAs($w->foreignOwner)->postJson($w->api($w->c, 'agency/kits'), [
        'source_workspace' => $w->c->publicId(), 'name' => 'Kit Ajeno', 'business' => 'store', 'agent' => false, 'strategies' => ['abandoned_cart'],
    ])->assertCreated()->json('kit.id');

    expect($this->actingAs($w->member)->getJson($w->api($w->a, 'agency/kits'))->json('kits.*.id'))->toBe([$mine])
        ->and($this->actingAs($w->foreignOwner)->getJson($w->api($w->c, 'agency/kits'))->json('kits.*.id'))->toBe([$theirs]);

    // Con el kit de la otra agencia no se crea el cliente (ni a medias).
    $this->actingAs($w->member)->postJson($w->api($w->a, 'agency/clients'), [
        'account_id' => $w->agency->publicId(), 'name' => 'Con kit ajeno', 'country' => 'CO', 'currency' => 'COP', 'timezone' => 'America/Bogota', 'kit_id' => $theirs,
    ])->assertNotFound();
    expect(Workspace::query()->where('name', 'Con kit ajeno')->exists())->toBeFalse()
        ->and(AgencyTemplate::query()->where('kind', 'kit')->count())->toBe(2);
});

it('una copia de estrategia cae solo en el cliente elegido', function () {
    $w = $this->w;
    $before = agkTnIn($w->c, fn () => Flow::query()->pluck('id')->all());
    $this->actingAs($w->member)->postJson($w->api($w->a, 'agency/strategies/copy'), [
        'source_workspace' => $w->a->publicId(), 'strategy' => 'abandoned_cart', 'workspaces' => [$w->b->publicId()],
    ])->assertOk()->assertJsonPath('results.0.ok', true);

    expect(agkTnIn($w->b, fn () => Flow::query()->where('template_key', 'abandoned_cart')->pluck('status')->all()))->toBe(['draft'])
        ->and(agkTnIn($w->c, fn () => Flow::query()->pluck('id')->all()))->toBe($before)
        ->and(agkTnIn($w->a, fn () => Flow::query()->where('template_key', 'abandoned_cart')->count()))->toBe(1)
        ->and(DB::table('audit_logs')->where('action', 'agency.strategy_received')->pluck('workspace_id')->all())->toBe([$w->b->id]);

    // La otra agencia no lee las estrategias de A ni copia desde C hacia A o B.
    $this->actingAs($w->foreignOwner)->getJson($w->api($w->c, 'agency/clients/'.$w->a->publicId().'/strategies'))->assertNotFound();
    $this->actingAs($w->foreignOwner)->postJson($w->api($w->c, 'agency/strategies/copy'), [
        'source_workspace' => $w->c->publicId(), 'strategy' => 'abandoned_cart', 'workspaces' => [$w->a->publicId()],
    ])->assertNotFound();
    expect(agkTnIn($w->a, fn () => Flow::query()->where('template_key', 'abandoned_cart')->count()))->toBe(1);
});
