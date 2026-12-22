<?php

use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Campaigns\Models\CampaignRecipient;
use App\Domain\Campaigns\Support\WaRateCard;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Templates\Contracts\TemplateRenderer;
use App\Domain\Templates\Data\RenderContext;
use App\Domain\Templates\Data\RenderedMessage;
use App\Support\Pii\BlindIndex;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Campaigns\CampaignFixtures;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * Lo que pasa después de aprobar una campaña (0.78.0): la prueba A/B se mide cuando la muestra salió, «no enviar después de…»,
 * repartirla en días por el límite de Meta, el mensaje incompleto que no se aprueba y el destinatario que se reintenta.
 */
uses(MessagingFixtures::class, CampaignFixtures::class);

function limitsBogota(string $at): CarbonImmutable
{
    return CarbonImmutable::parse($at, 'America/Bogota');
}

function limitsTick($test, ?string $at = null): void
{
    if ($at !== null) {
        $test->travelTo(limitsBogota($at));
        $test->artisan('igr:messages:requeue')->assertSuccessful();
    }
    $test->artisan('igr:campaigns:tick', ['--sync' => true])->assertSuccessful();
}

/** @return array<string, int> destinatarios por estado y motivo */
function limitsRecipients($test, Campaign $campaign): array
{
    return $test->inWs(fn () => CampaignRecipient::query()->where('campaign_id', $campaign->id)->get()
        ->countBy(fn (CampaignRecipient $r) => $r->status.($r->reason !== null ? ':'.$r->reason : ''))->sortKeys()->all());
}

/** Una campaña A/B programada con `$n` personas y la muestra a la mitad. */
function limitsAb($test, int $n, array $patch = []): Campaign
{
    $people = array_map(fn (int $i) => $test->contact('C'.$i), range(1, $n));
    [$a, $b] = [$test->template('whatsapp', 'A'), $test->template('whatsapp', 'B')];

    return $test->readyCampaign([$test->segmentOf('Todos', $people)], $patch + [
        'variants' => [['key' => 'A', 'template_id' => $a], ['key' => 'B', 'template_id' => $b]],
        'ab_config' => ['sample_pct' => 50, 'metric' => 'clicks', 'wait_hours' => 4],
    ]);
}

describe('con el despachador de prueba', function () {
    beforeEach(function () {
        $this->campaignWorkspace();
        $this->fake = FakeMessageDispatcher::install();
        $this->approve = fn (Campaign $c) => $this->actingAs($this->owner)->postJson($this->api("/{$c->publicId()}/schedule"));
    });

    it('la prueba A/B no elige ganadora mientras la muestra no haya salido', function () {
        $this->travelTo(limitsBogota('2026-11-24 09:00:00'));   // martes; se prepara 26 horas antes de la hora elegida
        $campaign = limitsAb($this, 40, ['send_mode' => 'contact_timezone', 'send_at' => limitsBogota('2026-11-25 10:00:00')->toIso8601String()]);
        ($this->approve)($campaign)->assertOk();
        limitsTick($this);
        expect($campaign->refresh()->status)->toBe('sending');

        limitsTick($this, '2026-11-24 14:00:00');   // pasaron las 4 horas de espera y nadie ha recibido nada
        expect($campaign->refresh()->winner_variant)->toBeNull()->and($this->fake->dispatched)->toBeEmpty();

        limitsTick($this, '2026-11-25 10:00:30');
        $sample = count($this->fake->dispatched);
        expect($sample)->toBeGreaterThan(5)->toBeLessThan(35)->and($campaign->refresh()->winner_variant)->toBeNull();
        limitsTick($this, '2026-11-25 13:50:00');
        expect($campaign->refresh()->winner_variant)->toBeNull();
        limitsTick($this, '2026-11-25 14:01:00');
        // Nadie tocó ninguna: es un empate y el resto recibe la primera.
        expect($campaign->refresh()->winner_variant)->toBe('A')->and($campaign->stats['ab'])->toMatchArray(['outcome' => 'tie', 'tied' => ['A', 'B']])
            ->and($this->fake->dispatched)->toHaveCount(40);
        $report = $this->actingAs($this->owner)->getJson($this->api("/{$campaign->publicId()}/report"))->assertOk()->json('report');
        expect($report)->toMatchArray(['ab_outcome' => 'tie', 'ab_tied' => ['A', 'B']]);
    });

    it('si parte de la muestra queda aplazada varios días, el resto no espera más de un día', function () {
        $this->travelTo(limitsBogota('2026-11-24 09:00:00'));
        $campaign = limitsAb($this, 40);
        $n = 0;
        $this->fake->respondWith(function (OutboundMessage $m) use (&$n) {
            return $n++ % 2 === 0 ? DispatchResult::deferred(limitsBogota('2026-11-30 07:00:00')->utc(), 'frequency_week') : null;
        });
        ($this->approve)($campaign)->assertOk();
        limitsTick($this);
        limitsTick($this, '2026-11-24 14:00:00');
        expect($campaign->refresh()->winner_variant)->toBeNull();
        $this->fake->respondWith(null);
        limitsTick($this, '2026-11-25 13:01:00');
        expect($campaign->refresh()->winner_variant)->not->toBeNull();
    });

    it('si a nadie de la muestra se le puede escribir, el resto no se queda esperando', function () {
        $this->travelTo(limitsBogota('2026-11-24 09:00:00'));
        $campaign = limitsAb($this, 20);
        $this->fake->respondWith(fn () => DispatchResult::denied('no_consent'));
        ($this->approve)($campaign)->assertOk();
        limitsTick($this);
        limitsTick($this);
        expect($campaign->refresh()->stats['ab']['outcome'])->toBe('no_data')->and($campaign->status)->toBe('sent');
    });

    it('«no enviar después de…»: a quien no alcanza se le omite con ese motivo y la revisión lo dice', function () {
        $this->travelTo(limitsBogota('2026-11-20 16:00:00'));   // viernes
        [$ana, $luis] = [$this->contact('Ana'), $this->contact('Luis')];
        $campaign = $this->readyCampaign([$this->segmentOf('Todos', [$ana, $luis])], ['send_until' => limitsBogota('2026-11-20 18:30:00')->toIso8601String()]);
        $this->fake->respondWith(fn (OutboundMessage $m) => $m->contactId === $luis->id ? DispatchResult::deferred(limitsBogota('2026-11-23 07:00:00')->utc(), 'frequency_day') : null);
        ($this->approve)($campaign)->assertOk()->assertJsonPath('send_until', limitsBogota('2026-11-20 18:30:00')->utc()->toIso8601String());
        limitsTick($this);
        expect(limitsRecipients($this, $campaign))->toBe(['sent' => 1, 'skipped:too_late' => 1])->and($campaign->refresh()->status)->toBe('sent');
        expect($this->actingAs($this->owner)->getJson($this->api("/{$campaign->publicId()}/report"))->json('report.recipients.reasons'))
            ->toBe([['status' => 'skipped', 'reason' => 'too_late', 'count' => 1]]);
    });

    it('la revisión cuenta como «no alcanza» a quien solo podría recibirla después, y no aprueba una hora límite pasada', function () {
        $this->travelTo(limitsBogota('2026-11-20 20:00:00'));   // viernes en la noche: ya cerró el horario
        $campaign = $this->readyCampaign([$this->segmentOf('Todos', [$this->contact('Ana')])], ['send_until' => limitsBogota('2026-11-20 23:00:00')->toIso8601String()]);
        $review = $this->actingAs($this->owner)->postJson($this->api("/{$campaign->publicId()}/review"))->assertOk()->json('compliance');
        expect($review['will_send'])->toBe(0)->and($review['excluded'][0])->toMatchArray(['reason' => 'too_late', 'count' => 1]);
        $this->travelTo(limitsBogota('2026-11-21 08:00:00'));
        ($this->approve)($campaign)->assertUnprocessable()->assertJsonValidationErrors('send_until');
    });

    it('un correo sin asunto o en blanco y un SMS sin cómo darse de baja no se aprueban', function () {
        $this->travelTo(limitsBogota('2026-11-24 09:00:00'));
        $group = $this->segmentOf('Todos', [$this->contact('Ana', ['email', 'sms'])]);
        $this->inWs(fn () => DB::table('channel_accounts')->insert(['id' => '01J0000000000000000000SMS1', 'workspace_id' => $this->ws->id, 'channel' => 'sms', 'provider' => 'twilio', 'display_name' => 'SMS', 'status' => 'active', 'is_default' => true, 'created_at' => now(), 'updated_at' => now()]));
        foreach ([['email', ['subject' => ' '], 'subject_missing', 'Falta el asunto'], ['email', ['body_html' => null], 'body_missing', 'vacío'], ['sms', ['body_text' => 'Hoy 50 % en todo'], 'sms_optout_missing', 'darse de baja']] as [$channel, $broken, $code, $words]) {
            $campaign = $this->readyCampaign([$group], [], $channel);
            DB::table('templates')->where('id', $campaign->template_id)->update($broken);
            $issues = $this->actingAs($this->owner)->postJson($this->api("/{$campaign->publicId()}/review"))->assertOk()->json('compliance.message_issues');
            expect($issues[0])->toMatchArray(['variant' => 'A', 'code' => $code]);
            $error = ($this->approve)($campaign)->assertUnprocessable()->json('errors.template_id.0');
            expect($error)->toContain($words)->and($campaign->refresh()->status)->toBe('draft');
        }
    });

    it('avisa cuando pasa del límite diario de Meta y propone repartirla', function () {
        $this->travelTo(limitsBogota('2026-11-24 09:00:00'));
        DB::table('channel_accounts')->where('workspace_id', $this->ws->id)->where('channel', 'whatsapp')->update(['messaging_limit_tier' => 'TIER_10']);
        $campaign = $this->readyCampaign([$this->segmentOf('Todos', array_map(fn (int $i) => $this->contact('C'.$i), range(1, 25)))]);
        $review = fn () => $this->actingAs($this->owner)->postJson($this->api("/{$campaign->publicId()}/review"))->assertOk()->json('compliance.meta_limit');
        expect($review())->toBe(['limit' => 10, 'recipients' => 25, 'per_day' => 9, 'days' => 3, 'spread' => false]);
        $this->actingAs($this->owner)->patchJson($this->api("/{$campaign->publicId()}"), ['daily_cap' => 9])->assertOk()->assertJsonPath('daily_cap', 9);
        expect($review()['spread'])->toBeTrue();
        DB::table('channel_accounts')->where('workspace_id', $this->ws->id)->update(['messaging_limit_tier' => 'TIER_1K']);
        $this->actingAs($this->owner)->patchJson($this->api("/{$campaign->publicId()}"), ['daily_cap' => null])->assertOk();
        expect($review())->toBeNull();
    });

    it('si algo inesperado falla con una persona, se intenta dos veces más antes de darla por fallida', function () {
        $this->travelTo(limitsBogota('2026-11-24 09:00:00'));
        $campaign = $this->readyCampaign([$this->segmentOf('Todos', [$this->contact('Ana'), $this->contact('Luis')])]);
        $first = null;
        $this->fake->respondWith(function (OutboundMessage $m) use (&$first) {
            $first ??= $m->contactId;

            return $m->contactId === $first ? throw new RuntimeException('se cayó la base') : null;
        });
        ($this->approve)($campaign)->assertOk();
        limitsTick($this);
        expect(limitsRecipients($this, $campaign))->toBe(['deferred:dispatch_error' => 1, 'sent' => 1])->and($campaign->refresh()->status)->toBe('sending');
        limitsTick($this, '2026-11-24 09:06:00');
        expect(limitsRecipients($this, $campaign))->toBe(['deferred:dispatch_error' => 1, 'sent' => 1]);
        limitsTick($this, '2026-11-24 09:17:00');
        expect(limitsRecipients($this, $campaign))->toBe(['failed:dispatch_error' => 1, 'sent' => 1])->and($campaign->refresh()->status)->toBe('sent');
    });
});

describe('con los mensajes de verdad', function () {
    beforeEach(function () {
        $this->setUpMessaging();
        WaRateCard::seed();
        app()->instance(TemplateRenderer::class, new class implements TemplateRenderer
        {
            public function render(string $templateId, RenderContext $context): RenderedMessage
            {
                return new RenderedMessage(subject: 'Oferta', html: '<html><body><p>Hola</p></body></html>', text: 'Hola', waTemplateName: 'oferta', waLanguage: 'es_CO');
            }
        });
        Http::fake(['graph.test/*' => fn () => Http::response(['messages' => [['id' => 'wamid.'.uniqid()]]])]);
        $this->travelTo(limitsBogota('2026-11-17 10:00:00'));   // martes
        $this->byStatus = fn (Campaign $c) => $this->inWs(fn () => Message::query()->where('campaign_id', $c->id)->pluck('status')->countBy()->sortKeys()->all());
    });

    it('lo que esperaba en la fila tampoco sale después de la hora límite', function () {
        config(['igr-messaging.warmup' => [2, 100]]);
        $this->email->forceFill(['warmup_started_at' => now()])->save();
        $people = array_map(fn (int $i) => $this->contact('P'.$i, ['email']), range(1, 5));
        $campaign = $this->readyCampaign([$this->segmentOf('Todos', $people)], ['send_until' => limitsBogota('2026-11-17 18:00:00')->toIso8601String()], 'email');
        $this->actingAs($this->owner)->postJson($this->api("/{$campaign->publicId()}/schedule"))->assertOk();
        limitsTick($this);
        expect(($this->byStatus)($campaign))->toBe(['deferred' => 3, 'sent' => 2]);

        limitsTick($this, '2026-11-18 07:01:00');
        limitsTick($this);
        expect(($this->byStatus)($campaign))->toBe(['sent' => 2, 'skipped' => 3])
            ->and(limitsRecipients($this, $campaign))->toBe(['sent' => 2, 'skipped:too_late' => 3])->and($campaign->refresh()->status)->toBe('sent');
    });

    it('repartida en días, cada 24 horas salen como mucho las elegidas', function () {
        $people = array_map(fn (int $i) => $this->contact('P'.$i, ['whatsapp'], ['phone' => '+57300123450'.$i, 'phone_bidx' => BlindIndex::phone($this->ws->id, '+57300123450'.$i)]), range(1, 5));
        $campaign = $this->readyCampaign([$this->segmentOf('Todos', $people)], ['daily_cap' => 2]);
        $this->actingAs($this->owner)->postJson($this->api("/{$campaign->publicId()}/schedule"))->assertOk();
        limitsTick($this);
        limitsTick($this, '2026-11-17 15:00:00');
        expect(array_sum(($this->byStatus)($campaign)))->toBe(2)->and($campaign->refresh()->status)->toBe('sending');
        limitsTick($this, '2026-11-18 10:01:00');
        expect(array_sum(($this->byStatus)($campaign)))->toBe(4);
        limitsTick($this, '2026-11-19 10:02:00');
        limitsTick($this, '2026-11-19 10:03:00');
        expect(array_sum(($this->byStatus)($campaign)))->toBe(5);
    });
});
