<?php

use App\Domain\Billing\Consumption\Savings\SavingsReport;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Segments\Models\Segment;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/* «Cómo pagar menos» (0.94.0): los consejos, el grupo y los botones son de cada negocio. */

it('los consejos de un negocio no miran los mensajes ni tocan los grupos de otro', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 15:00', 'UTC'));
    [$a, $b] = [$this->userWith2fa(), $this->userWith2fa()];
    [$wsA, $wsB] = [$this->workspaceFor($a), $this->workspaceFor($b, 'Otro negocio')];
    foreach ([$wsA, $wsB] as $ws) {
        app(CurrentWorkspace::class)->run($ws, function () use ($ws, $wsB): void {
            $account = ChannelAccount::query()->create(['workspace_id' => $ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'Ventas', 'status' => 'active']);
            foreach ($ws->id === $wsB->id ? range(1, 20) : [1] as $_) {
                $contact = Contact::query()->create(['workspace_id' => $ws->id, 'country' => 'VE']);
                foreach ([1, 8, 20] as $days) {
                    DB::table('messages')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $account->id, 'channel' => 'whatsapp', 'direction' => 'out',
                        'kind' => 'marketing', 'source_type' => 'campaign', 'campaign_id' => (string) Str::ulid(), 'status' => 'delivered', 'sent_at' => now()->subDays($days), 'delivered_at' => now()->subDays($days),
                        'cost_estimated' => 0.074, 'cost_currency' => 'USD', 'created_at' => now()->subDays($days), 'updated_at' => now()]);
                }
            }
        });
    }
    $url = fn ($ws): string => "/api/w/{$ws->publicId()}/consumption/savings";
    expect($this->actingAs($b)->getJson($url($wsB))->assertOk()->json('tips.0.people'))->toBe(20)
        ->and($this->actingAs($a)->getJson($url($wsA))->assertOk()->json('tips'))->toBe([]);

    $theirs = $this->actingAs($b)->postJson($url($wsB).'/never_read')->assertOk()->json('group.id');
    SavingsReport::forget($wsA);
    foreach (['', '/open_chat', '/never_read', '/split_replies'] as $path) {
        $path === '' ? $this->actingAs($a)->getJson($url($wsB))->assertNotFound() : $this->actingAs($a)->postJson($url($wsB).$path, ['flows' => ['fl_x']])->assertNotFound();
    }
    // El mismo consejo en A guarda su propio grupo, y una campaña de A no puede usar el de B.
    $mine = $this->actingAs($a)->postJson($url($wsA).'/never_read')->assertOk()->json('group.id');
    expect($mine)->not->toBe($theirs)->and(Segment::withoutWorkspaceScope()->where('is_system', false)->pluck('workspace_id')->sort()->values()->all())->toBe(collect([$wsA->id, $wsB->id])->sort()->values()->all());
    $this->postJson("/api/w/{$wsA->publicId()}/campaigns", ['name' => 'X', 'channel' => 'whatsapp', 'segments_exclude' => [$theirs]])->assertStatus(422);
});
