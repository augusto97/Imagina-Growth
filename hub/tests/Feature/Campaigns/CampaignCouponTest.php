<?php

use App\Domain\Campaigns\Actions\CampaignSender;
use App\Domain\Campaigns\Jobs\SendCampaignBatch;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Campaigns\Models\CampaignRecipient;
use App\Domain\Campaigns\Queries\CampaignReport;
use App\Domain\Commerce\Contracts\CouponIssuer;
use App\Domain\Commerce\Data\CouponSpec;
use App\Domain\Commerce\Exceptions\CouponIssueException;
use App\Domain\Commerce\Models\CouponIssued;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Sites\Models\Site;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Campaigns\CampaignFixtures;

/*
 * Cupón único por persona en las campañas (0.34.0, revisión de módulos M13): las reglas en la campaña, un cupón por
 * destinatario al enviarse (con `CouponIssuer`), reintentos si la tienda falla y nunca dos cupones para la misma persona.
 */

uses(CampaignFixtures::class);

/** CouponIssuer de prueba: crea el cupón como si la tienda respondiera; con `$fail` lanza como si la tienda no respondiera. */
function couponIssuerFake(): object
{
    $issuer = new class implements CouponIssuer
    {
        public bool $fail = false;

        /** @var list<CouponSpec> */
        public array $specs = [];

        public function issue(CouponSpec $spec): CouponIssued
        {
            $this->specs[] = $spec;
            if ($this->fail) {
                throw new CouponIssueException('El sitio no pudo crear el cupón: tiempo de espera agotado');
            }
            $site = Site::query()->firstOrFail();

            return CouponIssued::query()->create([
                'workspace_id' => $site->workspace_id, 'site_id' => $site->id, 'code' => $spec->prefix.'-'.strtoupper(substr(md5((string) count($this->specs).$spec->contactId), 0, 8)),
                'contact_id' => $spec->contactId, 'source_type' => $spec->sourceType, 'source_id' => $spec->sourceId,
                'kind' => $spec->kind, 'amount' => $spec->amount, 'status' => 'active', 'expires_at' => now()->addDays($spec->expiresInDays)->endOfDay(),
            ]);
        }
    };
    app()->instance(CouponIssuer::class, $issuer);

    return $issuer;
}

/** Plantilla de correo que muestra el código del cupón; devuelve el ID público. */
function couponEmailTemplate($test, bool $showsCode = true): string
{
    $id = strtoupper((string) Str::ulid());
    DB::table('templates')->insert([
        'id' => $id, 'workspace_id' => $test->ws->id, 'channel' => 'email', 'name' => 'Oferta con cupón', 'category' => 'marketing', 'status' => 'ready',
        'subject' => 'Un regalo para ti', 'body_mjml' => $showsCode ? '<mjml><mj-body><mj-text>{{ cupon.codigo }} · {{ cupon.descuento }}</mj-text></mj-body></mjml>' : '<mjml><mj-body><mj-text>Hola</mj-text></mj-body></mjml>',
        'body_html' => $showsCode ? '<p>{{ cupon.codigo }}</p>' : '<p>Hola</p>', 'created_at' => now(), 'updated_at' => now(),
    ]);

    return 'tpl_'.$id;
}

/** Una campaña de correo con cupón, aprobada para «ahora» y con sus destinatarios listos. */
function couponCampaign($test, array $contacts, array $coupon = ['kind' => 'percent', 'amount' => 15, 'expires_in_days' => 5], int $holdout = 0): Campaign
{
    $id = $test->actingAs($test->owner)->postJson($test->api(), ['name' => 'Regreso a clases', 'channel' => 'email'])->assertCreated()->json('id');
    $test->actingAs($test->owner)->patchJson($test->api("/$id"), [
        'audience' => ['segments_include' => [$test->segmentOf('Clientes', $contacts)->publicId()]],
        'template_id' => couponEmailTemplate($test),
        'send_mode' => 'now',
        'holdout_pct' => $holdout,
        'coupon' => $coupon,
    ])->assertOk();
    $test->actingAs($test->owner)->postJson($test->api("/$id/schedule"))->assertOk();

    return $test->inWs(fn () => Campaign::findByPublicId($id));
}

function couponSend($test, Campaign $campaign): int
{
    return $test->inWs(fn () => app(CampaignSender::class)->sendDue($test->ws, $campaign->refresh()));
}

/** @return array<string, CampaignRecipient> por contact_id */
function couponRecipients($test, Campaign $campaign): array
{
    return $test->inWs(fn () => CampaignRecipient::query()->where('campaign_id', $campaign->id)->get()->keyBy('contact_id')->all());
}

beforeEach(function () {
    // Lunes 23 de noviembre de 2026, 9:00 en Bogotá: dentro del horario legal.
    $this->travelTo(CarbonImmutable::parse('2026-11-23 09:00:00', 'America/Bogota'));
    $this->campaignWorkspace();
    $this->ws->forceFill(['currency' => 'COP'])->save();
    $this->fake = FakeMessageDispatcher::install();
    // Los lotes los corre cada prueba con `couponSend`, a su hora (la cola de las pruebas es síncrona).
    Bus::fake([SendCampaignBatch::class]);
});

it('guarda las reglas del cupón validadas y limpias, y null lo quita', function () {
    $id = $this->actingAs($this->owner)->postJson($this->api(), ['name' => 'Con cupón', 'channel' => 'email'])->assertCreated()->json('id');
    $this->actingAs($this->owner)->patchJson($this->api("/$id"), ['coupon' => ['kind' => 'percent', 'amount' => 150]])->assertUnprocessable()->assertJsonValidationErrors('coupon.amount');
    $this->actingAs($this->owner)->patchJson($this->api("/$id"), ['coupon' => ['kind' => 'fixed_cart', 'amount' => 0]])->assertUnprocessable()->assertJsonValidationErrors('coupon.amount');
    $this->actingAs($this->owner)->patchJson($this->api("/$id"), ['coupon' => ['kind' => 'percent', 'amount' => 10, 'prefix' => 'BLACK-FRI']])->assertUnprocessable()->assertJsonValidationErrors('coupon.prefix');
    $this->actingAs($this->owner)->patchJson($this->api("/$id"), ['coupon' => ['kind' => 'regalo', 'amount' => 10]])->assertUnprocessable()->assertJsonValidationErrors('coupon.kind');
    $this->actingAs($this->owner)->patchJson($this->api("/$id"), ['coupon' => ['kind' => 'percent', 'amount' => 10, 'expires_in_days' => 91]])->assertUnprocessable()->assertJsonValidationErrors('coupon.expires_in_days');

    $this->actingAs($this->owner)->patchJson($this->api("/$id"), ['coupon' => ['kind' => 'fixed_cart', 'amount' => 20000, 'minimum_amount' => 80000, 'prefix' => 'vuelve']])->assertOk()
        ->assertJsonPath('coupon', ['kind' => 'fixed_cart', 'amount' => '20000.00', 'expires_in_days' => 7, 'minimum_amount' => '80000.00', 'prefix' => 'VUELVE']);
    $this->actingAs($this->owner)->patchJson($this->api("/$id"), ['coupon' => ['kind' => 'free_shipping']])->assertOk()
        ->assertJsonPath('coupon.kind', 'free_shipping')->assertJsonPath('coupon.amount', '0.00')->assertJsonPath('coupon.prefix', 'CMP');
    $this->actingAs($this->owner)->patchJson($this->api("/$id"), ['coupon' => null])->assertOk()->assertJsonPath('coupon', null);

    // El asistente sabe si hay una tienda que cree los cupones y qué mensajes ya muestran el código.
    $with = couponEmailTemplate($this);
    $without = couponEmailTemplate($this, false);
    $options = $this->actingAs($this->owner)->getJson($this->api('/options'))->assertOk()->assertJsonPath('coupons.available', false)->assertJsonPath('coupons.max_days', 90);
    $shows = collect($options->json('templates'))->pluck('shows_coupon', 'id');
    expect($shows[$with])->toBeTrue()->and($shows[$without])->toBeFalse();
    $this->connectedSite($this->ws);
    $this->actingAs($this->owner)->getJson($this->api('/options'))->assertOk()->assertJsonPath('coupons.available', true);
});

it('la revisión no aprueba con cupón sin tienda conectada o con un mensaje que no muestra el código', function () {
    $ana = $this->contact('Ana');
    $id = $this->actingAs($this->owner)->postJson($this->api(), ['name' => 'Con cupón', 'channel' => 'email'])->assertCreated()->json('id');
    $this->actingAs($this->owner)->patchJson($this->api("/$id"), [
        'audience' => ['segments_include' => [$this->segmentOf('Clientes', [$ana])->publicId()]],
        'template_id' => couponEmailTemplate($this, false), 'send_mode' => 'now', 'coupon' => ['kind' => 'percent', 'amount' => 10],
    ])->assertOk();

    $review = $this->actingAs($this->owner)->postJson($this->api("/$id/review"))->assertOk();
    expect(array_column($review->json('compliance.coupon_issues'), 'code'))->toBe(['no_site', 'no_code']);
    $this->actingAs($this->owner)->postJson($this->api("/$id/schedule"))->assertUnprocessable()->assertJsonValidationErrors('coupon');

    $this->connectedSite($this->ws);
    $this->actingAs($this->owner)->patchJson($this->api("/$id"), ['template_id' => couponEmailTemplate($this)])->assertOk();
    expect($this->actingAs($this->owner)->postJson($this->api("/$id/review"))->json('compliance.coupon_issues'))->toBe([]);
    $this->actingAs($this->owner)->postJson($this->api("/$id/schedule"))->assertOk();

    // Sin cupón no hay nada que revisar.
    $plain = $this->readyCampaign([$this->segmentOf('Otros', [$ana])]);
    expect($this->actingAs($this->owner)->postJson($this->api("/{$plain->publicId()}/review"))->json('compliance.coupon_issues'))->toBe([]);
});

it('cada destinatario recibe su propio cupón en el mensaje; el grupo de control y quien no recibirá no gastan cupón', function () {
    $this->connectedSite($this->ws);
    $issuer = couponIssuerFake();
    $ana = $this->contact('Ana');
    $luis = $this->contact('Luis');
    $sin = $this->contact('Sin permiso', ['whatsapp']);   // sin consentimiento de correo
    $campaign = couponCampaign($this, [$ana, $luis, $sin]);

    expect(couponSend($this, $campaign))->toBe(3);
    $recipients = couponRecipients($this, $campaign);
    expect($recipients[$ana->id]->status)->toBe('sent')->and($recipients[$luis->id]->status)->toBe('sent')
        ->and($recipients[$sin->id]->status)->toBe('denied')->and($recipients[$sin->id]->coupon_id)->toBeNull();
    // Dos cupones (no tres), cada uno con la persona, la campaña y las reglas.
    expect($issuer->specs)->toHaveCount(2)
        ->and(collect($issuer->specs)->pluck('contactId')->all())->toEqualCanonicalizing([$ana->id, $luis->id])
        ->and($issuer->specs[0])->toMatchArray(['kind' => 'percent', 'amount' => '15.00', 'sourceType' => 'campaign', 'sourceId' => $campaign->id, 'expiresInDays' => 5, 'prefix' => 'CMP', 'restrictToContact' => true]);

    $byContact = collect($this->fake->dispatched)->keyBy('contactId');
    $coupon = $this->inWs(fn () => CouponIssued::query()->findOrFail($recipients[$ana->id]->coupon_id));
    expect($byContact[$ana->id]->context['cupon'])->toBe(['codigo' => $coupon->code, 'descuento' => '15%', 'vence' => '2026-11-28'])
        ->and($byContact[$ana->id]->context['campana']['nombre'])->toBe('Regreso a clases')
        ->and($byContact[$luis->id]->context['cupon']['codigo'])->not->toBe($coupon->code);

    // El informe dice cuántos cupones se crearon y cuántos se usaron.
    $this->inWs(fn () => CouponIssued::query()->whereKey($coupon->id)->update(['status' => 'redeemed', 'redeemed_at' => now()]));
    $report = $this->inWs(fn () => app(CampaignReport::class)->handle($this->ws, $campaign->refresh()));
    expect($report['coupons'])->toBe(['issued' => 2, 'redeemed' => 1]);
});

it('el grupo de control nunca recibe cupón', function () {
    $this->connectedSite($this->ws);
    $issuer = couponIssuerFake();
    $contacts = [];
    foreach (range(1, 12) as $i) {
        $contacts[] = $this->contact('Persona '.$i);
    }
    $campaign = couponCampaign($this, $contacts, holdout: 50);
    couponSend($this, $campaign);
    $holdout = collect(couponRecipients($this, $campaign))->filter(fn (CampaignRecipient $r) => $r->is_holdout);
    expect($holdout)->not->toBeEmpty()
        ->and($holdout->every(fn (CampaignRecipient $r) => $r->coupon_id === null && $r->status === 'skipped'))->toBeTrue()
        ->and(count($issuer->specs))->toBe(12 - $holdout->count());
});

it('un envío aplazado o repetido reutiliza el mismo cupón: nadie recibe dos', function () {
    $this->connectedSite($this->ws);
    $issuer = couponIssuerFake();
    $ana = $this->contact('Ana');
    $campaign = couponCampaign($this, [$ana]);

    // El despachador lo aplaza (p. ej. el tope de la cuenta): el cupón ya creado queda con la persona.
    $this->fake->respondWith(fn (OutboundMessage $m) => DispatchResult::deferred(now()->addHour()->toImmutable(), 'frequency_day'));
    couponSend($this, $campaign);
    $first = couponRecipients($this, $campaign)[$ana->id];
    expect($first->status)->toBe('deferred')->and($first->coupon_id)->not->toBeNull();

    $this->travel(61)->minutes();
    $this->fake->respondWith(null);
    couponSend($this, $campaign);
    $again = couponRecipients($this, $campaign)[$ana->id];
    expect($again->status)->toBe('sent')->and($again->coupon_id)->toBe($first->coupon_id)
        ->and($issuer->specs)->toHaveCount(1);

    // Un proceso que murió después de crear el cupón y antes de guardarlo: se encuentra por campaña y persona.
    $luis = $this->contact('Luis');
    $other = couponCampaign($this, [$luis]);
    $orphan = $this->inWs(fn () => CouponIssued::query()->create([
        'workspace_id' => $this->ws->id, 'site_id' => Site::query()->value('id'), 'code' => 'CMP-HUERFANO', 'contact_id' => $luis->id,
        'source_type' => 'campaign', 'source_id' => $other->id, 'kind' => 'percent', 'amount' => '15.00', 'status' => 'active', 'expires_at' => now()->addDays(5),
    ]));
    couponSend($this, $other);
    expect(couponRecipients($this, $other)[$luis->id]->coupon_id)->toBe($orphan->id)
        ->and($issuer->specs)->toHaveCount(1)
        ->and(collect($this->fake->dispatched)->last()->context['cupon']['codigo'])->toBe('CMP-HUERFANO');
});

it('si la tienda falla: aplaza a la persona, corta el lote, espera y con fallas seguidas pausa la campaña', function () {
    $this->connectedSite($this->ws);
    $issuer = couponIssuerFake();
    $issuer->fail = true;
    $ana = $this->contact('Ana');
    $luis = $this->contact('Luis');
    $campaign = couponCampaign($this, [$ana, $luis]);

    expect(couponSend($this, $campaign))->toBe(1);   // corta el lote al primer error
    $recipients = collect(couponRecipients($this, $campaign));
    $failed = $recipients->first(fn (CampaignRecipient $r) => $r->status === 'deferred');
    expect($failed->reason)->toBe('coupon_failed')->and($failed->coupon_attempts)->toBe(1)
        ->and(now()->diffInMinutes($failed->scheduled_for))->toEqual(5.0)
        ->and($recipients->where('status', 'pending'))->toHaveCount(1)
        ->and($this->fake->dispatched)->toBeEmpty();
    $campaign->refresh();
    expect($campaign->stats['coupon']['failures'])->toBe(1)
        ->and(CampaignSender::couponPausedUntil($campaign))->not->toBeNull();
    // Mientras espera no le pide más cupones a la tienda.
    expect(couponSend($this, $campaign))->toBe(0)->and($issuer->specs)->toHaveCount(1);

    // La tienda vuelve: sale y se olvidan las fallas.
    $this->travel(6)->minutes();
    $issuer->fail = false;
    couponSend($this, $campaign);
    expect($campaign->refresh()->stats['coupon'] ?? null)->toBeNull()
        ->and(collect(couponRecipients($this, $campaign))->where('status', 'sent'))->toHaveCount(2);
});

it('una persona sin cupón tras los intentos queda fallida y cinco fallas seguidas pausan la campaña con aviso en el registro', function () {
    $this->connectedSite($this->ws);
    $issuer = couponIssuerFake();
    $issuer->fail = true;
    $ana = $this->contact('Ana');
    $campaign = couponCampaign($this, [$ana]);

    foreach ([5, 15, 60, 60] as $minutes) {
        couponSend($this, $campaign);
        $this->travel($minutes + 1)->minutes();
    }
    $r = couponRecipients($this, $campaign)[$ana->id];
    expect($r->status)->toBe('failed')->and($r->reason)->toBe('coupon_failed')->and($r->coupon_attempts)->toBe(CampaignSender::COUPON_ATTEMPTS);
    expect($campaign->refresh()->status)->toBe(Campaign::SENDING)->and($campaign->stats['coupon']['failures'])->toBe(4);

    // Otra persona falla una vez más: cinco seguidas y la campaña queda pausada.
    $luis = $this->contact('Luis');
    $this->inWs(fn () => CampaignRecipient::query()->create(['workspace_id' => $this->ws->id, 'campaign_id' => $campaign->id, 'contact_id' => $luis->id, 'status' => 'pending', 'scheduled_for' => now()]));
    couponSend($this, $campaign);
    $campaign->refresh();
    expect($campaign->status)->toBe(Campaign::PAUSED)
        ->and($campaign->stats['coupon']['paused_at'])->not->toBeNull()
        ->and(DB::table('audit_logs')->where('workspace_id', $this->ws->id)->where('action', 'campaign.coupon_paused')->count())->toBe(1);
    $this->actingAs($this->owner)->getJson($this->api("/{$campaign->publicId()}"))->assertOk()->assertJsonPath('coupon_state.failures', 5);

    // Reanudar olvida las fallas y vuelve a intentar.
    $issuer->fail = false;
    $this->actingAs($this->owner)->postJson($this->api("/{$campaign->publicId()}/resume"))->assertOk()
        ->assertJsonPath('status', 'sending')->assertJsonPath('coupon_state', null);
    $this->travel(61)->minutes();
    couponSend($this, $campaign);
    expect(couponRecipients($this, $campaign)[$luis->id]->status)->toBe('sent');
    // El informe dice por qué no le llegó a Ana.
    $report = $this->inWs(fn () => app(CampaignReport::class)->handle($this->ws, $campaign->refresh()));
    expect(collect($report['recipients']['reasons'])->firstWhere('reason', 'coupon_failed'))->toMatchArray(['status' => 'failed', 'count' => 1]);
});

it('un cupón de monto fijo se dice en la moneda del negocio y los lotes con cupón son más chicos', function () {
    $this->connectedSite($this->ws);
    couponIssuerFake();
    $ana = $this->contact('Ana');
    $campaign = couponCampaign($this, [$ana], ['kind' => 'fixed_cart', 'amount' => 20000, 'expires_in_days' => 3]);
    couponSend($this, $campaign);
    expect($this->fake->dispatched[0]->context['cupon']['descuento'])->toBe('$20.000')
        ->and(CampaignSender::batchFor($campaign))->toBe(CampaignSender::COUPON_BATCH)
        ->and(CampaignSender::batchFor($this->readyCampaign([$this->segmentOf('Otros', [$ana])])))->toBe(CampaignSender::BATCH);
});
