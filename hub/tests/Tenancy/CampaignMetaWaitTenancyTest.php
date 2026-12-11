<?php

use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Messaging\Models\WaTemplate;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Campañas que esperan a Meta (0.28.0, M5; hub/CLAUDE.md §4): «Programar cuando Meta la apruebe» no toca la campaña
 * de otro espacio de trabajo, y que Meta apruebe la plantilla de un negocio solo programa las campañas de ese negocio.
 */

function waitingCampaign(object $test, string $k, string $metaStatus): array
{
    $ws = $test->{$k}['ws'];
    $waId = strtoupper((string) Str::ulid());
    $tplId = strtoupper((string) Str::ulid());
    DB::table('wa_templates')->insert(['id' => $waId, 'workspace_id' => $ws->id, 'channel_account_id' => strtoupper((string) Str::ulid()), 'name' => 'promo_'.$k,
        'language' => 'es_CO', 'category' => 'MARKETING', 'status' => $metaStatus, 'components' => '[]', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('templates')->insert(['id' => $tplId, 'workspace_id' => $ws->id, 'channel' => 'whatsapp', 'name' => 'Promo '.$k, 'wa_template_id' => $waId,
        'category' => 'marketing', 'status' => 'ready', 'body_text' => 'Hola', 'created_at' => now(), 'updated_at' => now()]);
    $campaign = app(CurrentWorkspace::class)->run($ws, fn () => Campaign::query()->create([
        'workspace_id' => $ws->id, 'name' => 'Campaña '.$k, 'channel' => 'whatsapp', 'status' => Campaign::AWAITING_META,
        'audience' => ['all_contacts' => true], 'template_id' => $tplId, 'send_mode' => 'now', 'meta_wait' => ['since' => now()->toIso8601String(), 'by' => null],
    ]));

    return [$campaign, $waId];
}

beforeEach(function () {
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Negocio {$k}");
        $this->{$k} = compact('owner', 'ws');
    }
});

it('no deja esperar a Meta la campaña de otro espacio de trabajo', function () {
    [$theirs] = waitingCampaign($this, 'b', 'PENDING');
    DB::table('campaigns')->where('id', $theirs->id)->update(['status' => Campaign::DRAFT]);
    $this->actingAs($this->a['owner'])->postJson("/api/w/{$this->a['ws']->publicId()}/campaigns/{$theirs->publicId()}/wait-for-meta")->assertNotFound();
    $this->actingAs($this->a['owner'])->postJson("/api/w/{$this->b['ws']->publicId()}/campaigns/{$theirs->publicId()}/wait-for-meta")->assertNotFound(); // no es miembro
    expect(DB::table('campaigns')->where('id', $theirs->id)->value('status'))->toBe(Campaign::DRAFT);
});

it('la aprobación de Meta de un negocio solo programa las campañas de ese negocio', function () {
    [$mine, $myWa] = waitingCampaign($this, 'a', 'PENDING');
    [$theirs] = waitingCampaign($this, 'b', 'PENDING');

    app(CurrentWorkspace::class)->run($this->a['ws'], fn () => WaTemplate::query()->findOrFail($myWa)->forceFill(['status' => 'REJECTED', 'rejected_reason' => 'PROMOTIONAL'])->save());

    expect(DB::table('campaigns')->where('id', $mine->id)->value('status'))->toBe(Campaign::DRAFT)
        ->and(DB::table('campaigns')->where('id', $theirs->id)->value('status'))->toBe(Campaign::AWAITING_META)
        ->and(DB::table('audit_logs')->where('action', 'campaign.meta_rejected')->pluck('workspace_id')->all())->toBe([$this->a['ws']->id]);
});
