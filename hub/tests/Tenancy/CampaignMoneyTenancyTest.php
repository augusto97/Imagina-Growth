<?php

use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Flows\Models\Flow;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Queries\ReplySales;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Dinero y respuestas en campañas y automatizaciones (M6, hub/CLAUDE.md §4): las ventas, las respuestas y las ventas en
 * el chat de un espacio de trabajo nunca suman en otro, ni por un mensaje o un pedido que se cruce de IDs.
 */

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-15 10:00:00', 'UTC'));
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Tienda {$k}");
        $ws->forceFill(['country' => 'CO', 'currency' => 'COP'])->save();
        [$account, $contact, $campaign, $flow] = app(CurrentWorkspace::class)->run($ws, fn () => [
            ChannelAccount::query()->create(['workspace_id' => $ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'WA', 'status' => 'active', 'is_default' => true]),
            Contact::query()->create(['workspace_id' => $ws->id, 'first_name' => 'Ana']),
            Campaign::query()->create(['workspace_id' => $ws->id, 'name' => "Navidad {$k}", 'channel' => 'whatsapp', 'status' => 'sent',
                'audience' => ['segments_include' => []], 'started_at' => '2026-12-02 10:00:00']),
            Flow::query()->create(['workspace_id' => $ws->id, 'name' => "Recompra {$k}", 'status' => 'active', 'trigger' => ['type' => 'manual']]),
        ]);
        $this->{$k} = (object) compact('owner', 'ws', 'account', 'contact', 'campaign', 'flow');
    }
    $a = $this->a;
    $msg = function (object $w, string $direction, string $at, array $cols = []) use ($a): string {
        $id = strtoupper((string) Str::ulid());
        DB::table('messages')->insert($cols + ['id' => $id, 'workspace_id' => $w->ws->id, 'contact_id' => $a->contact->id, 'channel_account_id' => $a->account->id,
            'channel' => 'whatsapp', 'direction' => $direction, 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'delivered',
            'sent_at' => $direction === 'out' ? $at : null, 'created_at' => $at, 'updated_at' => $at]);
        if (isset($cols['campaign_id'])) {
            DB::table('campaign_recipients')->insert(['workspace_id' => $w->ws->id, 'campaign_id' => $cols['campaign_id'], 'contact_id' => $a->contact->id,
                'status' => 'sent', 'message_id' => $id, 'created_at' => $at, 'updated_at' => $at]);
        }

        return $id;
    };
    $beto = app(CurrentWorkspace::class)->run($a->ws, fn () => Contact::query()->create(['workspace_id' => $a->ws->id, 'first_name' => 'Beto']));
    $order = function (object $w, float $total, array $cols) use ($a): void {
        DB::table('orders')->insert($cols + ['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $w->ws->id, 'site_id' => 'S1', 'external_id' => (string) random_int(1, 999_999_999),
            'contact_id' => $a->contact->id, 'status' => 'processing', 'is_paid' => true, 'paid_at' => '2026-12-03 10:00:00', 'currency' => 'COP',
            'total' => $total, 'total_ws' => $total, 'created_at' => '2026-12-03 10:00:00', 'updated_at' => now()]);
    };
    // A: la campaña y el flujo de A salen (el flujo también a Beto, que no responde en A), Ana responde y compra en el
    // chat y por el enlace.
    $msg($a, 'out', '2026-12-02 10:00:00', ['campaign_id' => $a->campaign->id, 'source_type' => 'campaign', 'kind' => 'marketing']);
    $msg($a, 'out', '2026-12-02 10:00:00', ['flow_id' => $a->flow->id, 'source_type' => 'flow', 'kind' => 'marketing']);
    $msg($a, 'out', '2026-12-02 10:00:00', ['flow_id' => $a->flow->id, 'source_type' => 'flow', 'kind' => 'marketing', 'contact_id' => $beto->id]);
    $msg($a, 'in', '2026-12-02 11:00:00');
    $order($a, 50000, ['attributed_message_id' => $msg($a, 'out', '2026-12-02 11:10:00')]);
    $order($a, 100000, ['attributed_campaign_id' => $a->campaign->id]);
    $order($a, 80000, ['attributed_flow_id' => $a->flow->id]);
    // B, con los IDs del contacto y la cuenta de A a propósito: su campaña sale a «Ana» (la respuesta de Ana está en A,
    // no cuenta en B) y llega un mensaje de «Beto» en B (no cuenta en el flujo de A). Sus ventas son suyas.
    $msg($this->b, 'out', '2026-12-02 10:00:00', ['campaign_id' => $this->b->campaign->id, 'source_type' => 'campaign', 'kind' => 'marketing']);
    $msg($this->b, 'in', '2026-12-02 11:30:00', ['contact_id' => $beto->id]);
    $order($this->b, 999000, ['attributed_campaign_id' => $this->b->campaign->id]);
    $order($this->b, 888000, ['attributed_flow_id' => $this->b->flow->id]);
});

afterEach(fn () => CarbonImmutable::setTestNow());

it('cada espacio de trabajo ve solo su dinero y sus respuestas en campañas', function () {
    $a = $this->actingAs($this->a->owner)->getJson("/api/w/{$this->a->ws->publicId()}/campaigns")->assertOk();
    expect($a->json('data.0.money'))->toBe(['revenue' => '100000.00', 'orders' => 1, 'replied' => 1, 'chat_sales' => ['revenue' => '50000.00', 'orders' => 1]])
        ->and($a->json('meta.month.revenue'))->toBe('100000.00');

    $b = $this->actingAs($this->b->owner)->getJson("/api/w/{$this->b->ws->publicId()}/campaigns")->assertOk();
    expect($b->json('data.0.money'))->toBe(['revenue' => '999000.00', 'orders' => 1, 'replied' => 0, 'chat_sales' => ['revenue' => '0.00', 'orders' => 0]])
        ->and($b->json('meta.month'))->toMatchArray(['revenue' => '999000.00', 'orders' => 1, 'replied' => 0, 'chat_sales' => ['revenue' => '0.00', 'orders' => 0]]);

    // El reporte de la campaña de A no se abre desde B.
    $this->actingAs($this->b->owner)->getJson("/api/w/{$this->b->ws->publicId()}/campaigns/{$this->a->campaign->publicId()}/report")->assertNotFound();
    // Pedir a ReplySales los IDs de A dentro de B no trae nada de A.
    expect(app(ReplySales::class)->handle($this->b->ws, 'campaign', [$this->a->campaign->id])['total']['replied'])->toBe(0);
});

it('cada espacio de trabajo ve solo su dinero y sus respuestas en automatizaciones', function () {
    $a = $this->actingAs($this->a->owner)->getJson("/api/w/{$this->a->ws->publicId()}/flows")->assertOk();
    // Desde la 0.61.0 los totales traen además los logros, los mensajes, la minigráfica y el mes anterior.
    expect($a->json('meta.totals'))->toMatchArray(['revenue' => '80000.00', 'orders' => 1, 'replied' => 1, 'chat_sales' => ['revenue' => '50000.00', 'orders' => 1]])
        ->and($a->json('meta.totals.daily'))->toHaveCount(30);

    expect($a->json('data.0.month'))->toMatchArray(['revenue' => '80000.00', 'replied' => 1]);

    $b = $this->actingAs($this->b->owner)->getJson("/api/w/{$this->b->ws->publicId()}/flows")->assertOk();
    expect($b->json('meta.totals'))->toMatchArray(['revenue' => '888000.00', 'orders' => 1, 'replied' => 0, 'chat_sales' => ['revenue' => '0.00', 'orders' => 0]])
        ->and($b->json('meta.totals.messages'))->not->toBe($a->json('meta.totals.messages'))
        ->and($b->json('data.0.month'))->toMatchArray(['revenue' => '888000.00', 'replied' => 0]);
    $this->actingAs($this->b->owner)->getJson("/api/w/{$this->b->ws->publicId()}/flows/{$this->a->flow->publicId()}/analytics")->assertNotFound();
});
