<?php

use App\Domain\Campaigns\Actions\HoldCampaign;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Campaigns\Queries\CampaignReport;
use App\Domain\Campaigns\WithoutCoupon\CouponNeed;
use App\Domain\Campaigns\WithoutCoupon\PlainGroup;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Templates\Actions\SubmitWhatsAppTemplate;
use App\Domain\Templates\Models\Template;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Campaigns\CampaignFixtures;
use Tests\Feature\Campaigns\CouponNeedFixtures;
use Tests\Feature\Campaigns\PaceFixtures;

/*
 * El mensaje sin cupón por WhatsApp es otra plantilla (0.94.0): mientras Meta la revisa se le puede mandar ya a los del cupón, los demás
 * esperan con su motivo a la vista y nadie se queda en el limbo.
 */

uses(CampaignFixtures::class, PaceFixtures::class, CouponNeedFixtures::class);

/** @return array<string, int> grupo, estado y motivo → cuántas personas */
function plainStates(Campaign $campaign): array
{
    return DB::table('campaign_recipients')->where('campaign_id', $campaign->id)
        ->selectRaw("CONCAT(COALESCE(coupon_group, '-'), IF(is_holdout, ':control', CONCAT(':', status, IF(reason IS NULL, '', CONCAT(':', reason))))) AS g, COUNT(*) AS n")
        ->groupBy('g')->orderBy('g')->pluck('n', 'g')->map(fn ($n) => (int) $n)->all();
}

/** Una campaña de WhatsApp para 12 personas: 8 compran sin descuento. */
function plainCampaign(object $test, array $patch = []): Campaign
{
    $group = $test->crowd(12);
    $test->bought(array_slice($test->peopleOf($group), 0, 8));

    return $test->plainOn($test->couponDraft($group, $patch, 'whatsapp'));
}

function plainApprove(object $test, Campaign $campaign, bool $later = true): Campaign
{
    $test->actingAs($test->owner)->postJson($test->api("/{$campaign->publicId()}/schedule"), $later ? ['plain_later' => true] : [])->assertOk();

    return $campaign->refresh();
}

/** @return list<string> a quiénes les llegó un mensaje, una vez por mensaje */
function plainGot(object $test): array
{
    return array_map(fn ($m) => $m->contactId, $test->pacer->sent);
}

beforeEach(function () {
    $this->at('2026-11-23 09:00');
    $this->campaignWorkspace();
    $this->ws->forceFill(['currency' => 'COP'])->save();
    $this->fakeIssuer();
    $this->fakePacer();
    Queue::fake([DeliverTeamNotice::class]);
});

it('mientras Meta revisa el mensaje sin cupón se le manda ya a los del cupón, y los demás salen solos cuando lo aprueba', function () {
    $campaign = plainCampaign($this);
    $id = $campaign->publicId();
    // Sin enviarlo a Meta no hay nada que esperar: hay que crearla primero.
    $this->actingAs($this->owner)->postJson($this->api("/$id/schedule"))->assertUnprocessable()->assertJsonValidationErrors('template_id');
    $this->actingAs($this->owner)->postJson($this->api("/$id/schedule"), ['plain_later' => true])->assertUnprocessable()->assertJsonValidationErrors('template_id');
    $this->plainInMeta($campaign, 'PENDING');
    expect($this->actingAs($this->owner)->postJson($this->api("/$id/review"))->assertOk()->json('compliance.template_issues.0'))->toMatchArray(['variant' => 'plain', 'code' => 'pending']);
    $this->actingAs($this->owner)->postJson($this->api("/$id/schedule"))->assertUnprocessable();

    $campaign = plainApprove($this, $campaign);
    expect(plainStates($campaign))->toBe(['coupon:sent' => 4, 'plain:held:plain_waiting' => 8])
        ->and($campaign->status)->toBe(Campaign::SENDING);
    $this->actingAs($this->owner)->getJson($this->api("/$id"))->assertOk()->assertJsonPath('coupon_need.waiting.people', 8)->assertJsonPath('coupon_need.waiting.blocked', false);
    $this->minutes(3);
    expect($campaign->refresh()->status)->toBe(Campaign::SENDING)->and(plainGot($this))->toHaveCount(4);
    Queue::assertNotPushed(DeliverTeamNotice::class);

    // Meta la aprueba de noche: salen a la hora permitida.
    $this->at('2026-11-23 20:30');
    $this->plainInMeta($campaign, 'APPROVED');
    $this->tick();
    expect(plainStates($campaign))->toBe(['coupon:sent' => 4, 'plain:pending' => 8]);
    $this->at('2026-11-24 07:01');
    $this->tick();
    $this->tick();
    expect(plainStates($campaign))->toBe(['coupon:sent' => 4, 'plain:sent' => 8])
        ->and(plainGot($this))->toHaveCount(12)->and(array_unique(plainGot($this)))->toHaveCount(12)
        ->and($this->issuer->gave)->toHaveCount(4)
        ->and($campaign->refresh()->status)->toBe(Campaign::SENT)
        ->and($campaign->coupon_need)->not->toHaveKey('wait')->not->toHaveKey('later');
});

it('si Meta la rechaza avisa una vez y la persona decide: mandarles el que lleva cupón', function () {
    $campaign = plainCampaign($this, ['holdout_pct' => 0]);
    $this->plainInMeta($campaign, 'PENDING');
    $campaign = plainApprove($this, $campaign);
    $this->plainInMeta($campaign, 'REJECTED', 'INCORRECT_CATEGORY');
    $this->minutes(5);
    expect(plainStates($campaign))->toBe(['coupon:sent' => 4, 'plain:held:plain_blocked' => 8]);
    Queue::assertPushed(DeliverTeamNotice::class, 1);
    Queue::assertPushed(DeliverTeamNotice::class, fn (DeliverTeamNotice $j) => $j->notice['kind'] === 'campaign.plain_blocked' && str_contains($j->notice['body'], '8 personas esperan'));
    $this->actingAs($this->owner)->getJson($this->api("/{$campaign->publicId()}"))->assertOk()->assertJsonPath('coupon_need.waiting.blocked', true)->assertJsonPath('coupon_need.waiting.people', 8);

    $this->actingAs($this->owner)->postJson($this->api("/{$campaign->publicId()}/coupon-need/waiting"), ['do' => 'coupon'])->assertOk()->assertJsonPath('coupon_need.waiting', null);
    expect(plainStates($campaign))->toBe(['coupon:pending' => 8, 'coupon:sent' => 4]);
    $this->minutes(2);
    expect(plainStates($campaign))->toBe(['coupon:sent' => 12])->and($this->issuer->gave)->toHaveCount(12)
        ->and(collect($this->pacer->sent)->pluck('templateId')->unique()->all())->toBe([$campaign->template_id])
        ->and($campaign->refresh()->status)->toBe(Campaign::SENT);
    // Ya no espera nadie.
    $this->actingAs($this->owner)->postJson($this->api("/{$campaign->publicId()}/coupon-need/waiting"), ['do' => 'skip'])->assertUnprocessable();
    expect(DB::table('audit_logs')->where('action', 'campaign.coupon_need_decided')->where('subject_id', $campaign->id)->count())->toBe(1);
});

it('o dejarlas por fuera, con el motivo a la vista, y la campaña termina', function () {
    $campaign = plainCampaign($this);
    $this->plainInMeta($campaign, 'PENDING');
    $campaign = plainApprove($this, $campaign);
    $this->actingAs($this->owner)->postJson($this->api("/{$campaign->publicId()}/coupon-need/waiting"), ['do' => 'skip'])->assertOk();
    $this->tick();
    expect(plainStates($campaign))->toBe(['coupon:sent' => 4, 'plain:skipped:plain_left_out' => 8])->and($campaign->refresh()->status)->toBe(Campaign::SENT);
    $report = $this->inWs(fn () => app(CampaignReport::class)->handle($this->ws, $campaign));
    expect(collect($report['recipients']['reasons'])->firstWhere('reason', PlainGroup::LEFT_OUT))->toMatchArray(['status' => 'skipped', 'count' => 8]);
});

it('nadie espera para siempre: a los tres días quedan por fuera con aviso', function () {
    $campaign = plainCampaign($this);
    $this->plainInMeta($campaign, 'PENDING');
    $campaign = plainApprove($this, $campaign);
    $this->travel(PlainGroup::WAIT_DAYS * 24 - 1)->hours();
    $this->tick();
    expect(plainStates($campaign))->toBe(['coupon:sent' => 4, 'plain:held:plain_waiting' => 8]);
    $this->travel(2)->hours();
    $this->tick();
    $this->tick();
    expect(plainStates($campaign))->toBe(['coupon:sent' => 4, 'plain:skipped:plain_expired' => 8])->and($campaign->refresh()->status)->toBe(Campaign::SENT);
    Queue::assertPushed(DeliverTeamNotice::class, 1);
    Queue::assertPushed(DeliverTeamNotice::class, fn (DeliverTeamNotice $j) => $j->notice['kind'] === 'campaign.plain_expired' && str_contains($j->notice['body'], '8 personas quedaron por fuera'));
});

it('si Meta pausa la plantilla del mensaje sin cupón a mitad de camino, espera ese grupo y no la campaña', function () {
    $campaign = plainCampaign($this);
    $this->plainInMeta($campaign, 'APPROVED');
    $this->pacer->answer = fn ($m) => null;
    $this->actingAs($this->owner)->patchJson($this->api("/{$campaign->publicId()}"), ['pace' => ['size' => 6, 'every' => 10, 'hours' => 'legal']])->assertOk();
    $campaign = plainApprove($this, $campaign, later: false);
    expect(array_sum(plainStates($campaign)))->toBe(12)->and($this->sentTo($campaign))->toBe(6);
    $this->plainInMeta($campaign, 'PAUSED');
    $this->minutes(30);
    // Los del cupón salieron todos y la campaña sigue en marcha, esperando a los demás.
    expect(plainStates($campaign)['coupon:sent'])->toBe(4)->and(plainStates($campaign))->toHaveKey('plain:held:plain_blocked')
        ->and($campaign->refresh()->status)->toBe(Campaign::SENDING);
    $this->plainInMeta($campaign, 'APPROVED');
    $this->minutes(12);
    expect(plainStates($campaign))->toBe(['coupon:sent' => 4, 'plain:sent' => 8])->and(array_unique(plainGot($this)))->toHaveCount(12)->and(plainGot($this))->toHaveCount(12);
});

it('si Meta devuelve el mensaje sin cupón ya enviado, esos esperan con los demás y a nadie le llegan dos', function () {
    $campaign = plainCampaign($this);
    $this->plainInMeta($campaign, 'APPROVED');
    $this->pacer->status = 'queued'; // todavía en la fila: la campaña no ha terminado
    $campaign = plainApprove($this, $campaign, later: false);
    expect(plainStates($campaign))->toBe(['coupon:sent' => 4, 'plain:sent' => 8]);
    $id = $campaign->publicId();
    $this->pacer->status = 'delivered';
    // Dos de los ocho seguían en la fila: Meta no los recibe, aunque aquí la plantilla figure aprobada.
    $bounce = function (int $n) use ($campaign) {
        $rows = $this->inWs(fn () => Message::query()->where('campaign_id', $campaign->id)->where('template_id', CouponNeed::templateId($campaign->refresh()))->whereNull('error_code')->limit($n)->get());
        foreach ($rows as $message) {
            $message->forceFill(['status' => 'deferred', 'deferred_until' => null, 'policy_reason' => 'campaign_paused', 'error_code' => '132015', 'sent_at' => null, 'provider' => 'meta_cloud'])->save();
            expect($this->inWs(fn () => app(HoldCampaign::class)->byTemplate($this->ws, $message, '132015')))->toBeTrue();
        }

        return $rows;
    };
    $returned = $bounce(2);
    Message::withoutWorkspaceScope()->where('campaign_id', $campaign->id)->where('status', 'queued')->update(['status' => 'delivered']);
    $campaign->refresh();
    expect($campaign->status)->toBe(Campaign::SENDING)->and($campaign->coupon_need['wait']['code'])->toBe('refused');
    Queue::assertPushed(DeliverTeamNotice::class, 1);
    $this->minutes(3);
    // No se reintentan cada minuto ni la campaña se da por terminada: esperan a que alguien decida.
    expect(Message::withoutWorkspaceScope()->whereIn('id', $returned->pluck('id'))->pluck('status')->unique()->all())->toBe(['deferred'])
        ->and(Message::withoutWorkspaceScope()->whereIn('id', $returned->pluck('id'))->whereNotNull('deferred_until')->count())->toBe(0)
        ->and($campaign->refresh()->status)->toBe(Campaign::SENDING);
    $this->actingAs($this->owner)->getJson($this->api("/$id"))->assertOk()->assertJsonPath('coupon_need.waiting.people', 2)->assertJsonPath('coupon_need.waiting.blocked', true);

    // «Probar otra vez»: vuelven a la fila los mismos mensajes.
    $this->actingAs($this->owner)->postJson($this->api("/$id/coupon-need/waiting"), ['do' => 'retry'])->assertOk()->assertJsonPath('coupon_need.waiting', null);
    expect(Message::withoutWorkspaceScope()->whereIn('id', $returned->pluck('id'))->whereNotNull('deferred_until')->count())->toBe(2);

    // Meta los devuelve otra vez y se decide mandarles el que lleva cupón: el primero nunca salió, así que no les llegan dos.
    Message::withoutWorkspaceScope()->whereIn('id', $returned->pluck('id'))->update(['deferred_until' => null]);
    $this->inWs(fn () => app(HoldCampaign::class)->byTemplate($this->ws, $returned[0]->refresh(), '132015'));
    $this->actingAs($this->owner)->postJson($this->api("/$id/coupon-need/waiting"), ['do' => 'coupon'])->assertOk();
    $this->minutes(2);
    $who = $returned->pluck('contact_id')->all();
    expect(plainStates($campaign))->toBe(['coupon:sent' => 6, 'plain:sent' => 6])
        ->and($this->issuer->gave)->toHaveCount(6)
        ->and(Message::withoutWorkspaceScope()->where('campaign_id', $campaign->id)->whereIn('contact_id', $who)->where('status', 'skipped')->count())->toBe(2)
        ->and(Message::withoutWorkspaceScope()->where('campaign_id', $campaign->id)->whereIn('contact_id', $who)->where('status', 'delivered')->pluck('template_id')->unique()->all())->toBe([$campaign->template_id]);
});

it('con prueba A/B, los que pasan al grupo del cupón esperan a la ganadora y su control pasa con ellos', function () {
    $group = $this->crowd(200);
    $this->bought(array_slice($this->peopleOf($group), 0, 100));
    $variants = [['key' => 'A', 'template_id' => $this->couponMessage('whatsapp', 'Uno'), 'weight' => 1], ['key' => 'B', 'template_id' => $this->couponMessage('whatsapp', 'Dos'), 'weight' => 1]];
    $campaign = $this->plainOn($this->couponDraft($group, ['variants' => $variants, 'ab_config' => ['sample_pct' => 30, 'metric' => 'clicks', 'wait_hours' => 2], 'holdout_pct' => 10], 'whatsapp'));
    $this->plainInMeta($campaign, 'PENDING');
    $campaign = plainApprove($this, $campaign);
    $before = plainStates($campaign);
    $this->actingAs($this->owner)->postJson($this->api("/{$campaign->publicId()}/coupon-need/waiting"), ['do' => 'coupon'])->assertOk();
    $after = plainStates($campaign);
    expect($after)->not->toHaveKey('plain:held:plain_waiting')->not->toHaveKey('plain:control')
        ->and($after['coupon:held'])->toBe($before['coupon:held'] + $before['plain:held:plain_waiting'])
        ->and($after['coupon:control'])->toBe($before['coupon:control'] + $before['plain:control']);
    $this->travel(5)->hours();
    $this->minutes(3);
    expect($campaign->refresh()->winner_variant)->not->toBeNull()->and(array_unique(plainGot($this)))->toHaveCount(count(plainGot($this)))
        ->and(count(plainGot($this)))->toBe(200 - $after['coupon:control']);
});

it('usa la plantilla que Meta ya aprobó con ese mismo texto, sin esperar otra vez', function () {
    $campaign = plainCampaign($this);
    $message = fn (Campaign $c) => $this->inWs(fn () => Template::query()->findOrFail(CouponNeed::templateId($c->refresh())));
    expect($message($campaign)->wa_template_id)->toBeNull();
    // La aprobó Meta el mes pasado, con ese texto.
    $built = $this->inWs(fn () => app(SubmitWhatsAppTemplate::class)->compiled($message($campaign)));
    $account = DB::table('channel_accounts')->where('workspace_id', $this->ws->id)->where('channel', 'whatsapp')->first()->id;
    $wa = $this->inWs(fn () => WaTemplate::query()->create(['workspace_id' => $this->ws->id, 'channel_account_id' => $account, 'name' => 'sin_cupon', 'language' => 'es_CO', 'category' => 'MARKETING',
        'status' => 'APPROVED', 'components' => $built['components']]));
    $other = plainCampaign($this);
    expect($message($other)->wa_template_id)->toBe($wa->id);
    plainApprove($this, $other, later: false);
    expect(plainStates($other))->toBe(['coupon:sent' => 4, 'plain:sent' => 8]);
});

it('por tandas y con prueba A/B, la hora que se dijo cuenta a los del mensaje sin cupón', function () {
    $group = $this->crowd(200);
    $this->bought(array_slice($this->peopleOf($group), 0, 100));
    $variants = [['key' => 'A', 'template_id' => $this->couponMessage('whatsapp', 'Uno'), 'weight' => 1], ['key' => 'B', 'template_id' => $this->couponMessage('whatsapp', 'Dos'), 'weight' => 1]];
    $campaign = $this->plainOn($this->couponDraft($group, ['variants' => $variants, 'ab_config' => ['sample_pct' => 30, 'metric' => 'clicks', 'wait_hours' => 2],
        'pace' => ['size' => 20, 'every' => 10, 'hours' => 'legal']], 'whatsapp'));
    $this->plainInMeta($campaign, 'APPROVED');
    $this->reviewSplit($campaign);
    $said = $this->paceOf($campaign->refresh())['status']['forecast'];
    $campaign = plainApprove($this, $campaign, later: false);
    $guard = 0;
    while ($campaign->refresh()->status === Campaign::SENDING && $guard++ < 600) {
        $this->minutes(1);
    }
    expect(plainStates($campaign))->toBe(['coupon:sent' => 100, 'plain:sent' => 100])->and(array_unique(plainGot($this)))->toHaveCount(200)
        ->and(abs($campaign->finished_at->diffInMinutes(CarbonImmutable::parse($said['ends_at']))))->toBeLessThanOrEqual(30)
        ->and(DB::table('messages')->where('campaign_id', $campaign->id)->groupBy('created_at')->selectRaw('COUNT(*) AS n')->pluck('n')->max())->toBe(20);
});

it('mientras esperan a Meta, el avance lo dice y la cuenta del ritmo no los incluye', function () {
    $group = $this->crowd(18);
    $this->bought(array_slice($this->peopleOf($group), 0, 8));
    $campaign = $this->plainOn($this->couponDraft($group, ['pace' => ['size' => 5, 'every' => 10, 'hours' => 'legal']], 'whatsapp'));
    $this->plainInMeta($campaign, 'PENDING');
    $campaign = plainApprove($this, $campaign);
    expect($this->paceOf($campaign)['status']['forecast']['people'])->toBe(5);
    $this->minutes(11);
    expect($this->actingAs($this->owner)->getJson($this->api("/{$campaign->publicId()}/report"))->assertOk()->json('report.progress'))->toMatchArray(['sent' => 10, 'total' => 18, 'reason' => 'plain', 'next_at' => null]);
    expect($this->paceOf($campaign)['status'])->toMatchArray(['state' => 'plain', 'next_at' => null, 'left_out' => 0]);
    // En el informe van aparte: no esperan la versión ganadora de una prueba A/B.
    $report = $this->inWs(fn () => app(CampaignReport::class)->handle($this->ws, $campaign->refresh()));
    expect($report['recipients']['by_status'])->toMatchArray(['plain' => 8])->not->toHaveKey('held');
});
