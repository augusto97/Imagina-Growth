<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Flows\Models\Flow;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Automatizaciones (0.34.0, revisión de módulos M8): el recorrido del mes (entraron → recibieron → compraron), el grupo
 * de control en un clic y las sugeridas de la sección son de cada espacio de trabajo. Un run o un mensaje de otro
 * negocio con el ID de un flujo ajeno no suma, y nadie cambia ni ve lo de otro.
 */

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-15 10:00:00', 'UTC'));
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Tienda {$k}");
        $ws->forceFill(['country' => 'CO', 'currency' => 'COP'])->save();
        [$account, $contact, $flow] = app(CurrentWorkspace::class)->run($ws, fn () => [
            ChannelAccount::query()->create(['workspace_id' => $ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'WA', 'status' => 'active', 'is_default' => true]),
            Contact::query()->create(['workspace_id' => $ws->id, 'first_name' => 'Ana']),
            Flow::query()->create(['workspace_id' => $ws->id, 'name' => "Carrito {$k}", 'status' => 'active', 'trigger' => ['type' => 'manual'], 'holdout_pct' => 0]),
        ]);
        $this->{$k} = (object) compact('owner', 'ws', 'account', 'contact', 'flow');
    }
});

afterEach(fn () => CarbonImmutable::setTestNow());

function funnelRun(object $w, string $flowId, string $contactId, ?string $exit = null): void
{
    DB::table('flow_runs')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $w->ws->id, 'flow_id' => $flowId, 'flow_version_id' => strtoupper((string) Str::ulid()),
        'contact_id' => $contactId, 'status' => $exit === null ? 'waiting' : 'completed', 'is_holdout' => false, 'exit_reason' => $exit, 'trigger_key' => 'event:'.Str::ulid(),
        'context' => '{}', 'started_at' => '2026-12-05 10:00:00', 'ended_at' => $exit === null ? null : '2026-12-06 10:00:00', 'created_at' => now(), 'updated_at' => now()]);
}

function funnelMessage(object $w, string $flowId, string $contactId): void
{
    DB::table('messages')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $w->ws->id, 'contact_id' => $contactId, 'channel_account_id' => $w->account->id,
        'flow_id' => $flowId, 'channel' => 'whatsapp', 'direction' => 'out', 'kind' => 'marketing', 'source_type' => 'flow', 'status' => 'delivered',
        'sent_at' => '2026-12-05 11:00:00', 'created_at' => '2026-12-05 11:00:00', 'updated_at' => now()]);
}

it('el recorrido del mes de una automatización cuenta solo lo de su espacio de trabajo', function () {
    funnelRun($this->a, $this->a->flow->id, $this->a->contact->id, 'goal_reached');
    funnelMessage($this->a, $this->a->flow->id, $this->a->contact->id);
    // B, con el ID del flujo de A a propósito: no suma en A.
    $other = app(CurrentWorkspace::class)->run($this->b->ws, fn () => Contact::query()->create(['workspace_id' => $this->b->ws->id, 'first_name' => 'Beto']));
    funnelRun($this->b, $this->a->flow->id, $other->id, 'goal_reached');
    funnelMessage($this->b, $this->a->flow->id, $other->id);
    funnelRun($this->b, $this->b->flow->id, $other->id);

    $a = $this->actingAs($this->a->owner)->getJson("/api/w/{$this->a->ws->publicId()}/flows")->assertOk();
    expect($a->json('data.0.month'))->toMatchArray(['entered' => 1, 'received' => 1, 'converted' => 1]);
    $b = $this->actingAs($this->b->owner)->getJson("/api/w/{$this->b->ws->publicId()}/flows")->assertOk();
    expect($b->json('data.0.month'))->toMatchArray(['entered' => 1, 'received' => 0, 'converted' => 0]);
});

it('nadie mide con grupo de control ni ve las sugeridas de una automatización ajena', function () {
    $this->actingAs($this->b->owner)->patchJson("/api/w/{$this->b->ws->publicId()}/flows/{$this->a->flow->publicId()}", ['holdout_pct' => 10])->assertNotFound();
    $this->actingAs($this->b->owner)->patchJson("/api/w/{$this->a->ws->publicId()}/flows/{$this->a->flow->publicId()}", ['holdout_pct' => 10])->assertNotFound();
    // Lo que se pregunta al activar (0.78.0) dice cuántas personas entrarían: tampoco se ve desde otro negocio.
    $this->actingAs($this->b->owner)->getJson("/api/w/{$this->b->ws->publicId()}/flows/{$this->a->flow->publicId()}/entry")->assertNotFound();
    $this->actingAs($this->b->owner)->getJson("/api/w/{$this->a->ws->publicId()}/flows/{$this->a->flow->publicId()}/entry")->assertNotFound();
    expect($this->a->flow->fresh()->holdout_pct)->toBe(0);

    $this->actingAs($this->a->owner)->patchJson("/api/w/{$this->a->ws->publicId()}/flows/{$this->a->flow->publicId()}", ['holdout_pct' => 10])->assertOk();
    expect($this->a->flow->fresh()->holdout_pct)->toBe(10)->and($this->b->flow->fresh()->holdout_pct)->toBe(0);

    $this->actingAs($this->b->owner)->getJson("/api/w/{$this->a->ws->publicId()}/sections/automations/strategies")->assertNotFound();
    $this->actingAs($this->b->owner)->postJson("/api/w/{$this->a->ws->publicId()}/sections/automations/strategies/abandoned_cart/dismiss")->assertNotFound();
    $this->actingAs($this->a->owner)->postJson("/api/w/{$this->a->ws->publicId()}/sections/automations/strategies/abandoned_cart/dismiss")->assertOk();
    expect(DB::table('home_dismissals')->where('workspace_id', $this->b->ws->id)->count())->toBe(0);
});
