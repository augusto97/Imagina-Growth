<?php

use App\Domain\Campaigns\Actions\CampaignSender;
use App\Domain\Campaigns\Jobs\SendCampaignBatch;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Campaigns\Models\CampaignRecipient;
use App\Domain\Campaigns\Queries\CampaignReport;
use App\Domain\Commerce\Contracts\CouponIssuer;
use App\Domain\Commerce\Data\CouponSpec;
use App\Domain\Commerce\Models\CouponIssued;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Sites\Models\Site;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Campaigns\CampaignFixtures;

/*
 * Cupón único por persona en campañas (0.34.0, M13; hub/CLAUDE.md §4): el cupón de otro espacio de trabajo nunca se
 * reutiliza ni se cuenta, aunque traiga los IDs de la campaña y de la persona, y la tienda conectada de uno no habilita
 * los cupones del otro.
 */

uses(CampaignFixtures::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-23 09:00:00', 'America/Bogota'));
    $this->campaignWorkspace();
    $this->connectedSite($this->ws);
    $this->otherOwner = $this->userWith2fa();
    $this->other = $this->workspaceFor($this->otherOwner, 'Otra tienda');
    [$this->otherSite] = $this->connectedSite($this->other);
    FakeMessageDispatcher::install();
    Bus::fake([SendCampaignBatch::class]);
    $this->issuer = new class implements CouponIssuer
    {
        /** @var list<CouponSpec> */
        public array $specs = [];

        public function issue(CouponSpec $spec): CouponIssued
        {
            $this->specs[] = $spec;
            $site = Site::query()->firstOrFail();

            return CouponIssued::query()->create([
                'workspace_id' => $site->workspace_id, 'site_id' => $site->id, 'code' => 'CMP-'.Str::upper(Str::random(8)), 'contact_id' => $spec->contactId,
                'source_type' => 'campaign', 'source_id' => $spec->sourceId, 'kind' => $spec->kind, 'amount' => $spec->amount, 'status' => 'active', 'expires_at' => now()->addDays(5),
            ]);
        }
    };
    app()->instance(CouponIssuer::class, $this->issuer);
});

/** Un cupón guardado en el otro espacio de trabajo con los IDs de esta campaña y esta persona. */
function foreignCampaignCoupon($test, Campaign $campaign, string $contactId, array $cols = []): string
{
    $id = strtoupper((string) Str::ulid());
    DB::table('coupons_issued')->insert($cols + [
        'id' => $id, 'workspace_id' => $test->other->id, 'site_id' => $test->otherSite->id, 'code' => 'AJENO-'.Str::upper(Str::random(6)), 'contact_id' => $contactId,
        'source_type' => 'campaign', 'source_id' => $campaign->id, 'kind' => 'percent', 'amount' => '50.00', 'status' => 'active',
        'expires_at' => now()->addDays(10), 'created_at' => now(), 'updated_at' => now(),
    ]);

    return $id;
}

it('nunca reutiliza ni cuenta el cupón de otro espacio de trabajo', function () {
    $ana = $this->contact('Ana');
    $tpl = $this->template('email');
    DB::table('templates')->where('id', substr($tpl, 4))->update(['body_html' => '<p>{{ cupon.codigo }}</p>', 'subject' => 'Tu regalo']);
    $campaign = $this->readyCampaign([$this->segmentOf('Clientes', [$ana])], ['template_id' => $tpl, 'coupon' => ['kind' => 'percent', 'amount' => 10]], 'email');
    $this->actingAs($this->owner)->postJson($this->api("/{$campaign->publicId()}/schedule"))->assertOk();

    // El otro espacio de trabajo tiene un cupón «de esta campaña y persona» y el destinatario apunta a otro de allá.
    foreignCampaignCoupon($this, $campaign, $ana->id);
    $pointed = foreignCampaignCoupon($this, $campaign, $ana->id, ['code' => 'AJENO-APUNTADO']);
    $this->inWs(fn () => CampaignRecipient::query()->where('campaign_id', $campaign->id)->update(['coupon_id' => $pointed]));

    $this->inWs(fn () => app(CampaignSender::class)->sendDue($this->ws, $campaign->refresh()));
    $recipient = $this->inWs(fn () => CampaignRecipient::query()->where('campaign_id', $campaign->id)->firstOrFail());
    $own = DB::table('coupons_issued')->where('id', $recipient->coupon_id)->first();
    expect($this->issuer->specs)->toHaveCount(1)
        ->and($own->workspace_id)->toBe($this->ws->id)
        ->and($own->code)->not->toStartWith('AJENO');

    // El informe solo cuenta los suyos.
    $report = $this->inWs(fn () => app(CampaignReport::class)->handle($this->ws, $campaign->refresh()));
    expect($report['coupons'])->toBe(['issued' => 1, 'redeemed' => 0]);
});

it('la tienda conectada de un espacio de trabajo no habilita los cupones de otro, y la campaña con cupón no se ve desde otro', function () {
    // El otro pierde su tienda: este sigue con la suya.
    DB::table('sites')->where('workspace_id', $this->other->id)->update(['status' => 'disconnected']);
    $this->actingAs($this->owner)->getJson($this->api('/options'))->assertOk()->assertJsonPath('coupons.available', true);
    $this->actingAs($this->otherOwner)->getJson("/api/w/{$this->other->publicId()}/campaigns/options")->assertOk()->assertJsonPath('coupons.available', false);

    $campaign = $this->readyCampaign([$this->segmentOf('Clientes', [$this->contact('Ana')])], ['coupon' => ['kind' => 'free_shipping']]);
    $this->actingAs($this->otherOwner)->getJson("/api/w/{$this->other->publicId()}/campaigns/{$campaign->publicId()}")->assertNotFound();
    $this->actingAs($this->otherOwner)->patchJson("/api/w/{$this->other->publicId()}/campaigns/{$campaign->publicId()}", ['coupon' => null])->assertNotFound();
    expect($this->inWs(fn () => Campaign::query()->findOrFail($campaign->id))->coupon['kind'])->toBe('free_shipping');
});
