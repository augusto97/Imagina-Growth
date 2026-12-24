<?php

use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Campaigns\Queries\CampaignReport;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Campaigns\CampaignFixtures;
use Tests\Feature\Campaigns\CouponNeedFixtures;
use Tests\Feature\Campaigns\PaceFixtures;

/*
 * ¿Convino dar el cupón solo a quien lo necesitaba? (0.94.0): el informe compara a cada grupo con su control y lo dice también si no convino.
 */

uses(CampaignFixtures::class, PaceFixtures::class, CouponNeedFixtures::class);

/** Una campaña con 10 % de descuento, enviada: la mitad compra sin descuento. */
function needSent(object $test, int $people, int $holdout): Campaign
{
    $group = $test->crowd($people, channel: 'email');
    $test->bought(array_slice($test->peopleOf($group), 0, intdiv($people, 2)));
    $campaign = $test->plainOn($test->couponDraft($group, ['holdout_pct' => $holdout]));
    $test->actingAs($test->owner)->postJson($test->api("/{$campaign->publicId()}/schedule"))->assertOk();
    $test->artisan('igr:campaigns:tick', ['--sync' => true])->assertSuccessful();

    return $campaign->refresh();
}

/** De cada parte de la campaña compra ese porcentaje, al día siguiente: `['plain' => 0.5, 'plain:control' => 0.2, …]`. */
function needBuys(object $test, Campaign $campaign, array $shares, float $amount = 100000): array
{
    $bought = [];
    foreach ($shares as $part => $share) {
        [$group, $control] = [explode(':', $part)[0], str_contains($part, ':')];
        $ids = DB::table('campaign_recipients')->where('campaign_id', $campaign->id)->where('coupon_group', $group)->where('is_holdout', $control)->orderBy('id')->pluck('contact_id')->all();
        $bought[$part] = (int) round(count($ids) * $share);
        $at = now()->addDay();
        foreach (array_slice($ids, 0, $bought[$part]) as $id) {
            $order = strtoupper((string) Str::ulid());
            DB::table('orders')->insert(['id' => $order, 'workspace_id' => $test->ws->id, 'site_id' => 'S1', 'external_id' => $order, 'contact_id' => $id, 'status' => 'completed', 'is_paid' => true, 'paid_at' => $at,
                'currency' => 'COP', 'subtotal' => $amount, 'discount' => 0, 'shipping' => 0, 'total' => $amount, 'total_ws' => $amount, 'coupon_codes' => '[]', 'created_at' => $at, 'updated_at' => $at]);
        }
    }

    return $bought;
}

function needReport(object $test, Campaign $campaign): ?array
{
    return $test->inWs(fn () => app(CampaignReport::class)->handle($test->ws, $campaign->fresh()))['coupon_need'];
}

beforeEach(function () {
    $this->at('2026-11-23 09:00');
    $this->campaignWorkspace();
    $this->ws->forceFill(['currency' => 'COP'])->save();
    $this->fakeIssuer();
    $this->fake = FakeMessageDispatcher::install();
});

it('compara a cada grupo con su control y dice cuánto se dejó de regalar de verdad', function () {
    $campaign = needSent($this, 400, 25);
    $bought = needBuys($this, $campaign, ['plain' => 0.5, 'plain:control' => 0.3, 'coupon' => 0.5, 'coupon:control' => 0.3]);
    $report = needReport($this, $campaign);
    expect($report['verdict'])->toBe('wait')->and($report['complete'])->toBeFalse(); // faltan días de atribución

    $this->travel(6)->days();
    $report = needReport($this, $campaign);
    [$plain, $coupon] = $report['groups'];
    expect($plain['key'])->toBe('plain')->and($plain['treatment']['converted'])->toBe($bought['plain'])->and($plain['control']['converted'])->toBe($bought['plain:control'])
        ->and($plain['lift'])->toBeGreaterThan(0.1)->and($coupon['key'])->toBe('coupon')->and($coupon['treatment']['converted'])->toBe($bought['coupon'])
        ->and($plain['treatment']['recipients'] + $plain['control']['recipients'] + $coupon['treatment']['recipients'] + $coupon['control']['recipients'])->toBe(400)
        // 10 % de la primera compra de cada persona que compró con el mensaje sin cupón.
        ->and($report)->toMatchArray(['verdict' => 'paid_off', 'saved' => $bought['plain'] * 10000.0, 'bought' => $bought['plain'], 'lost' => null, 'window_days' => 5, 'complete' => true]);
    // Los dos grupos suman lo mismo que el incremento de toda la campaña.
    $uplift = $this->inWs(fn () => app(CampaignReport::class)->handle($this->ws, $campaign->fresh()))['uplift'];
    expect($uplift['treatment']['converted'])->toBe($plain['treatment']['converted'] + $coupon['treatment']['converted'])
        ->and($uplift['control']['recipients'])->toBe($plain['control']['recipients'] + $coupon['control']['recipients']);
});

it('si a los que iban sin cupón les fue peor que lo que se ahorró, lo dice igual de claro', function () {
    $campaign = needSent($this, 400, 25);
    $bought = needBuys($this, $campaign, ['plain' => 0.2, 'plain:control' => 0.2, 'coupon' => 0.6, 'coupon:control' => 0.2]);
    $this->travel(7)->days();
    $report = needReport($this, $campaign);
    expect($report['verdict'])->toBe('worse')->and($report['saved'])->toBe($bought['plain'] * 10000.0)->and($report['lost'])->toBeGreaterThan(5 * $report['saved']);
});

it('no saca conclusiones de pocos casos ni sin grupo de control', function () {
    $few = needSent($this, 40, 25);
    needBuys($this, $few, ['plain' => 0.5, 'coupon' => 0.5]);
    $none = needSent($this, 200, 0);
    needBuys($this, $none, ['plain' => 0.5, 'coupon' => 0.5]);
    $this->travel(7)->days();
    expect(needReport($this, $few)['verdict'])->toBe('few');
    $report = needReport($this, $none);
    expect($report['verdict'])->toBe('no_control')->and($report['groups'][0]['control'])->toBeNull()->and($report['groups'][0]['treatment'])->toMatchArray(['recipients' => 100, 'converted' => 50, 'rate' => 0.5]);
    // Una campaña de siempre no lo trae.
    $usual = $this->couponDraft($this->crowd(5, channel: 'email'));
    $this->postJson($this->api("/{$usual->publicId()}/schedule"))->assertOk();
    expect(needReport($this, $usual))->toBeNull();
});

it('lo que se dejó de regalar respeta la compra mínima, el valor fijo y a quien compró con otro cupón', function () {
    $group = $this->segmentOf('Clientes', [$ana = $this->contact('Ana'), $beto = $this->contact('Beto'), $caro = $this->contact('Caro'), $dana = $this->contact('Dana'), $this->contact('Eva')]);
    $this->bought([$ana, $beto, $caro, $dana]);
    $campaign = $this->plainOn($this->couponDraft($group, ['coupon' => ['kind' => 'fixed_cart', 'amount' => 20000, 'expires_in_days' => 5, 'minimum_amount' => 50000]]));
    $this->actingAs($this->owner)->postJson($this->api("/{$campaign->publicId()}/schedule"))->assertOk();
    $this->artisan('igr:campaigns:tick', ['--sync' => true])->assertSuccessful();
    $this->travel(1)->days();
    $this->bought([$ana, $ana], [0], amount: 80000);  // dos compras: el cupón era de un solo uso
    $this->bought([$beto], [0], amount: 30000);       // no llega a la compra mínima
    $this->bought([$caro], [0], coupon: true);        // ya usó otro cupón
    expect(needReport($this, $campaign))->toMatchArray(['saved' => 20000.0, 'bought' => 3]);
});
