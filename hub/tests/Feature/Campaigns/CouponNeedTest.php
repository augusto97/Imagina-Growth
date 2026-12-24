<?php

use App\Domain\Campaigns\Actions\CampaignSender;
use App\Domain\Campaigns\Jobs\SendCampaignBatch;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Campaigns\Models\CampaignRecipient;
use App\Domain\Campaigns\WithoutCoupon\CouponNeed;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Templates\Models\Template;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Campaigns\CampaignFixtures;
use Tests\Feature\Campaigns\CouponNeedFixtures;
use Tests\Feature\Campaigns\PaceFixtures;

/*
 * El cupón de una campaña, solo para quien lo necesita (0.94.0, docs/diseno/reglas-y-ritmo.md §6): la revisión dice cuántas personas compran
 * sin descuento y cuánto se deja de regalar, a ellas les va el mensaje sin cupón y a cada quien le toca lo que ahí se dijo.
 */

uses(CampaignFixtures::class, PaceFixtures::class, CouponNeedFixtures::class);

/** Manda todo lo que ya le toca. */
function needSend(object $test, Campaign $campaign): void
{
    do {
        $sent = $test->inWs(fn () => app(CampaignSender::class)->sendDue($test->ws, $campaign->refresh()));
    } while ($sent > 0);
}

/** @return array<string, int> grupo y estado → cuántas personas */
function needGroups(Campaign $campaign): array
{
    return DB::table('campaign_recipients')->where('campaign_id', $campaign->id)
        ->selectRaw("CONCAT(COALESCE(coupon_group, '-'), IF(is_holdout, ':control', ''), ':', status, IF(reason IS NULL OR is_holdout, '', CONCAT(':', reason))) AS g, COUNT(*) AS n")
        ->groupBy('g')->orderBy('g')->pluck('n', 'g')->map(fn ($n) => (int) $n)->all();
}

beforeEach(function () {
    $this->at('2026-11-23 09:00');
    $this->campaignWorkspace();
    $this->ws->forceFill(['currency' => 'COP'])->save();
    $this->fakeIssuer();
    $this->fake = FakeMessageDispatcher::install();
    Bus::fake([SendCampaignBatch::class]);
});

it('la revisión dice cuántas personas compran sin descuento y cuánto se deja de regalar, sin nadie de más ni de menos', function () {
    $group = $this->crowd(60, channel: 'email');
    $people = $this->peopleOf($group);
    $this->bought(array_slice($people, 0, 20), amount: 100000); // compran sin descuento
    $this->bought(array_slice($people, 20, 15), coupon: true);  // siempre con cupón
    $this->bought(array_slice($people, 35, 10), [300, 340]);    // se están yendo
    $campaign = $this->couponDraft($group);

    $split = $this->reviewSplit($campaign);
    expect($split)->toMatchArray(['plain' => 20, 'coupon' => 40, 'offer' => true, 'on' => false, 'currency' => 'COP', 'estimated' => false, 'still_talks' => false])
        ->and($split['reasons'])->toBe(['never' => 15, 'leaving' => 10, 'discount' => 15, 'unknown' => 0])
        ->and($split['rule'])->toBe(['share' => 50, 'min_orders' => 2, 'days' => 180])
        // 20 personas × $100.000 × 10 %: «hasta $200.000». El envío no se descuenta.
        ->and($split['saving'])->toEqual(200000)
        // Lo que solo sirve para la cuenta no sale a la pantalla.
        ->and(array_keys($split))->not->toContain('cells')->not->toContain('as_of');

    // Con otra regla se ve al instante, sin guardar nada.
    $preview = fn (array $rule) => $this->actingAs($this->owner)->postJson($this->api("/{$campaign->publicId()}/coupon-need/preview"), $rule)->assertOk()->json('split');
    expect($preview(['share' => 50, 'min_orders' => 2, 'days' => 365]))->toMatchArray(['plain' => 30, 'coupon' => 30])->saving->toEqual(300000)
        ->and($preview(['share' => 100, 'min_orders' => 3, 'days' => 30]))->toMatchArray(['plain' => 0, 'coupon' => 60, 'offer' => false, 'saving' => null])
        ->and($campaign->refresh()->coupon_need)->toBeNull();

    // Nadie eligió nada: a todos les va el cupón, como siempre.
    $this->actingAs($this->owner)->postJson($this->api("/{$campaign->publicId()}/schedule"))->assertOk();
    needSend($this, $campaign);
    expect(needGroups($campaign))->toBe(['-:sent' => 60])->and($this->issuer->gave)->toHaveCount(60);
});

it('a cada quien le toca lo que dijo la revisión, aunque compre mientras la campaña sale', function () {
    [$ana, $beto, $caro, $dana] = array_map(fn (string $n) => $this->contact($n), ['Ana', 'Beto', 'Caro', 'Dana']);
    $this->bought([$ana, $beto]);
    $this->bought([$caro], coupon: true);
    $campaign = $this->plainOn($this->couponDraft($this->segmentOf('Clientes', [$ana, $beto, $caro, $dana])));

    $plain = $this->inWs(fn () => Template::query()->findOrFail(CouponNeed::templateId($campaign)));
    expect($plain->campaign_id)->toBe($campaign->id)
        ->and($plain->name)->toBe('Black Friday VIP · sin cupón')
        ->and($plain->subject.$plain->body_html)->not->toContain('cupon')->not->toContain('descuento')
        ->and($plain->body_html)->toContain('llegó la colección nueva')->toContain('enlace_baja');
    // Está con los demás mensajes de la campaña, para revisarlo y cambiarlo.
    $messages = $this->actingAs($this->owner)->getJson($this->api("/{$campaign->publicId()}"))->assertOk()
        ->assertJsonPath('coupon_need', ['share' => 50, 'min_orders' => 2, 'days' => 180, 'later' => false, 'waiting' => null])->json('messages');
    expect(array_column($messages, 'variant'))->toBe(['A', 'plain'])->and($messages[1]['id'])->toBe('tpl_'.$plain->id);

    $split = $this->reviewSplit($campaign);
    expect($split)->toMatchArray(['plain' => 2, 'coupon' => 2, 'on' => true, 'saving' => null]); // con dos personas no hay cifra
    $this->actingAs($this->owner)->postJson($this->api("/{$campaign->publicId()}/schedule"))->assertOk();

    // Después de aprobarla compran: Caro, dos veces sin cupón; Dana, su primera vez. Les toca lo que se dijo.
    $this->bought([$caro, $dana], [0, 0, 0]);
    needSend($this, $campaign);
    $got = collect($this->fake->dispatched)->mapWithKeys(fn ($m) => [$m->contactId => $m->templateId])->all();
    expect($got)->toHaveCount(4)
        ->and($got[$ana->id])->toBe($plain->id)->and($got[$beto->id])->toBe($plain->id)
        ->and($got[$caro->id])->toBe($campaign->template_id)->and($got[$dana->id])->toBe($campaign->template_id)
        ->and($this->issuer->gave)->toEqualCanonicalizing([$caro->id, $dana->id])
        ->and(collect($this->fake->to($ana->id))->first()->context)->not->toHaveKey('cupon');
    expect(needGroups($campaign))->toBe(['coupon:sent' => 2, 'plain:sent' => 2]);
});

it('en un negocio sin compras o con todo en promoción no propone nada', function () {
    $group = $this->crowd(30, channel: 'email');
    expect($this->reviewSplit($this->couponDraft($group)))->toMatchArray(['plain' => 0, 'coupon' => 30, 'offer' => false, 'saving' => null])
        ->reasons->toBe(['never' => 30, 'leaving' => 0, 'discount' => 0, 'unknown' => 0]);

    $this->bought($this->peopleOf($group), coupon: true);
    expect($this->reviewSplit($this->couponDraft($group)))->toMatchArray(['plain' => 0, 'coupon' => 30, 'offer' => false, 'saving' => null])
        ->reasons->toBe(['never' => 0, 'leaving' => 0, 'discount' => 30, 'unknown' => 0]);
    // Sin cupón en la campaña no hay nada que decir.
    expect($this->reviewSplit($this->readyCampaign([$group], [], 'email')))->toBeNull();
});

it('convive con la prueba A/B y con el grupo de control: ninguno le quita gente al otro', function () {
    $group = $this->crowd(400, channel: 'email');
    $people = $this->peopleOf($group);
    $this->bought(array_slice($people, 0, 200));
    $variants = [['key' => 'A', 'template_id' => $this->couponMessage(name: 'Uno'), 'weight' => 1], ['key' => 'B', 'template_id' => $this->couponMessage(name: 'Dos'), 'weight' => 1]];
    $campaign = $this->plainOn($this->couponDraft($group, ['variants' => $variants, 'ab_config' => ['sample_pct' => 20, 'metric' => 'clicks', 'wait_hours' => 4], 'holdout_pct' => 20]));
    $split = $this->reviewSplit($campaign);
    $this->actingAs($this->owner)->postJson($this->api("/{$campaign->publicId()}/schedule"))->assertOk();

    $rows = collect($this->recipientsOf($campaign));
    $by = fn (string $g, bool $control) => $rows->filter(fn (CampaignRecipient $r) => $r->coupon_group === $g && $r->is_holdout === $control);
    // El control sale de los dos grupos y la revisión contó a los mismos.
    expect($by('plain', false)->count())->toBe($split['plain'])->and($by('coupon', false)->count())->toBe($split['coupon'])
        ->and($by('plain', true)->count())->toBeGreaterThan(20)->and($by('coupon', true)->count())->toBeGreaterThan(20)
        ->and($rows)->toHaveCount(400);
    // La prueba A/B solo la hacen los del cupón; a los demás les va el suyo de una vez.
    expect($by('plain', false)->pluck('variant')->unique()->all())->toBe([null])
        ->and($by('plain', false)->pluck('status')->unique()->all())->toBe(['pending'])
        ->and($by('coupon', false)->whereNotNull('variant')->count())->toBeLessThan(60)
        ->and($by('coupon', false)->whereNull('variant')->pluck('status')->unique()->all())->toBe(['held']);

    needSend($this, $campaign);
    $plainId = CouponNeed::templateId($campaign);
    expect(collect($this->fake->dispatched)->where('templateId', $plainId)->count())->toBe($split['plain']);
    // Pasa la espera, gana una y salen los demás: los del mensaje sin cupón no cambian de grupo ni reciben otro.
    $this->travel(30)->hours();
    $this->artisan('igr:campaigns:tick')->assertSuccessful();
    needSend($this, $campaign);
    expect($campaign->refresh()->winner_variant)->not->toBeNull()
        ->and(collect($this->fake->dispatched)->pluck('contactId')->unique())->toHaveCount(count($this->fake->dispatched))
        ->and(count($this->fake->dispatched))->toBe($split['plain'] + $split['coupon'])
        ->and(collect($this->fake->dispatched)->where('templateId', $plainId)->count())->toBe($split['plain'])
        ->and(count($this->issuer->gave))->toBe($split['coupon']);
});

it('si la tienda no responde, los del mensaje sin cupón siguen saliendo', function () {
    [$ana, $beto, $caro] = array_map(fn (string $n) => $this->contact($n), ['Ana', 'Beto', 'Caro']);
    $this->bought([$ana, $beto]);
    $campaign = $this->plainOn($this->couponDraft($this->segmentOf('Clientes', [$ana, $beto, $caro])));
    $this->actingAs($this->owner)->postJson($this->api("/{$campaign->publicId()}/review"))->assertOk();
    $this->actingAs($this->owner)->postJson($this->api("/{$campaign->publicId()}/schedule"))->assertOk();
    $this->issuer->fail = true;
    foreach (range(1, 3) as $_) {
        $this->inWs(fn () => app(CampaignSender::class)->sendDue($this->ws, $campaign->refresh()));
    }
    expect(needGroups($campaign))->toBe(['coupon:deferred:coupon_failed' => 1, 'plain:sent' => 2]);
    // La tienda vuelve: a Caro le sale el suyo, una sola vez.
    $this->issuer->fail = false;
    $this->travel(6)->minutes();
    needSend($this, $campaign);
    expect(needGroups($campaign))->toBe(['coupon:sent' => 1, 'plain:sent' => 2])->and($this->fake->dispatched)->toHaveCount(3);
});

it('no se manda un mensaje sin cupón que todavía muestra el código, y avisa si habla del descuento', function () {
    $group = $this->segmentOf('Clientes', [$ana = $this->contact('Ana'), $this->contact('Beto')]);
    $this->bought([$ana]);
    $campaign = $this->plainOn($this->couponDraft($group));
    $plain = fn () => $this->inWs(fn () => Template::query()->findOrFail(CouponNeed::templateId($campaign->refresh())));

    $plain()->forceFill(['body_html' => '<p>Hola, tu código es {{ cupon.codigo }}</p><p><a href="{{ enlace_baja }}">Baja</a></p>'])->save();
    $review = $this->actingAs($this->owner)->postJson($this->api("/{$campaign->publicId()}/review"))->assertOk();
    expect($review->json('compliance.message_issues'))->toHaveCount(1)
        ->and($review->json('compliance.message_issues.0'))->toMatchArray(['variant' => 'plain'])
        ->and($review->json('compliance.message_issues.0.message'))->toContain('todavía muestra datos del cupón');
    $this->actingAs($this->owner)->postJson($this->api("/{$campaign->publicId()}/schedule"))->assertUnprocessable();

    // «20 % de descuento» sin el código no impide mandarla, pero se dice.
    $plain()->forceFill(['body_html' => '<p>Hola, tienes 20 % de descuento en todo</p><p><a href="{{ enlace_baja }}">Baja</a></p>'])->save();
    expect($this->reviewSplit($campaign))->still_talks->toBeTrue();
    // «Proponerlo de nuevo» lo vuelve a escribir desde el que lleva cupón.
    $before = $plain()->id;
    $this->plainOn($campaign, ['again' => true]);
    expect($plain()->id)->not->toBe($before)->and($this->reviewSplit($campaign))->still_talks->toBeFalse()
        ->and($this->inWs(fn () => Template::query()->whereKey($before)->exists()))->toBeFalse();
    $this->actingAs($this->owner)->postJson($this->api("/{$campaign->publicId()}/schedule"))->assertOk();
});

it('la regla se cambia, se apaga, y sin cupón o en otro canal se olvida con su mensaje', function () {
    $group = $this->segmentOf('Clientes', [$ana = $this->contact('Ana'), $this->contact('Beto')]);
    $this->bought([$ana]);
    $draft = $this->readyCampaign([$group], [], 'email');
    $this->actingAs($this->owner)->putJson($this->api("/{$draft->publicId()}/coupon-need"))->assertUnprocessable()->assertJsonValidationErrors('coupon');

    $campaign = $this->plainOn($this->couponDraft($group), ['share' => 80]);
    expect(CouponNeed::rule($campaign)->toArray())->toBe(['share' => 80, 'min_orders' => 2, 'days' => 180]);
    $template = CouponNeed::templateId($campaign);
    // Cambiar solo una cosa deja las demás y conserva el mensaje.
    $this->plainOn($campaign, ['days' => 90]);
    expect(CouponNeed::rule($campaign)->toArray())->toBe(['share' => 80, 'min_orders' => 2, 'days' => 90])->and(CouponNeed::templateId($campaign))->toBe($template);
    $this->actingAs($this->owner)->putJson($this->api("/{$campaign->publicId()}/coupon-need"), ['share' => 33])->assertUnprocessable();

    // La copia lleva la regla y su propio mensaje.
    $copy = $this->actingAs($this->owner)->postJson($this->api("/{$campaign->publicId()}/duplicate"))->assertCreated()->json();
    $copied = $this->inWs(fn () => Campaign::findByPublicId($copy['id']));
    expect(CouponNeed::rule($copied)->days)->toBe(90)->and(CouponNeed::templateId($copied))->not->toBe($template)->not->toBeNull();

    // Apagarlo: el cupón vuelve a ir para todos y el mensaje se borra.
    $this->actingAs($this->owner)->deleteJson($this->api("/{$campaign->publicId()}/coupon-need"))->assertOk()->assertJsonPath('coupon_need', null);
    expect($this->inWs(fn () => Template::query()->whereKey($template)->exists()))->toBeFalse()->and($campaign->refresh()->coupon_need)->toBeNull();

    // Quitar el cupón también lo olvida.
    $this->actingAs($this->owner)->patchJson($this->api("/{$copied->publicId()}"), ['coupon' => null])->assertOk()->assertJsonPath('coupon_need', null);
    expect($copied->refresh()->coupon_need)->toBeNull();
    expect(DB::table('audit_logs')->where('workspace_id', $this->ws->id)->whereIn('action', ['campaign.coupon_need_on', 'campaign.coupon_need_off'])->count())->toBe(3);

    // Una campaña que ya salió no se toca.
    $sent = $this->plainOn($this->couponDraft($group));
    $this->actingAs($this->owner)->postJson($this->api("/{$sent->publicId()}/schedule"))->assertOk();
    $this->actingAs($this->owner)->putJson($this->api("/{$sent->publicId()}/coupon-need"), ['days' => 30])->assertUnprocessable()->assertJsonValidationErrors('status');
    $this->actingAs($this->owner)->deleteJson($this->api("/{$sent->publicId()}/coupon-need"))->assertUnprocessable()->assertJsonValidationErrors('status');
});

it('cambiar el mensaje sin cupón obliga a revisar otra vez', function () {
    $group = $this->segmentOf('Clientes', [$ana = $this->contact('Ana'), $this->contact('Beto')]);
    $this->bought([$ana]);
    $campaign = $this->plainOn($this->couponDraft($group));
    $this->reviewSplit($campaign);
    expect($campaign->refresh()->compliance_check)->not->toBeNull();
    // Empezarlo de cero desde el editor: la misma ruta que las demás versiones.
    $this->actingAs($this->owner)->postJson($this->api("/{$campaign->publicId()}/message"), ['variant' => 'plain', 'from' => 'blank'])->assertSuccessful();
    expect($campaign->refresh()->compliance_check)->toBeNull();
    // En una campaña sin reparto, esa versión no existe.
    $other = $this->couponDraft($group);
    $this->actingAs($this->owner)->postJson($this->api("/{$other->publicId()}/message"), ['variant' => 'plain', 'from' => 'blank'])->assertUnprocessable()->assertJsonValidationErrors('variant');
});
