<?php

use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Campaigns\Models\CampaignRecipient;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Campaigns\CampaignFixtures;

/*
 * La versión ganadora de una prueba A/B le llega a todo el resto (0.84.0): si el proceso se corta mientras los suelta, la
 * vuelta siguiente sigue con los que faltan, y se sueltan por lotes, no de a uno.
 */
uses(CampaignFixtures::class);

beforeEach(function () {
    $this->campaignWorkspace();
    $this->fake = FakeMessageDispatcher::install();
    $this->travelTo(CarbonImmutable::parse('2026-11-24 09:00:00', 'America/Bogota'));   // martes
});

/**
 * Una campaña A/B con la muestra ya enviada y el resto en espera. La muestra es un sorteo por persona: con 20 personas y el 20 %, una de
 * cada 87 veces no le tocaba a nadie y la campaña terminaba en la primera vuelta.
 */
function winnerCampaign($test, int $people, array $patch = []): Campaign
{
    $contacts = array_map(fn (int $i) => $test->contact('C'.$i), range(1, $people));
    $campaign = $test->readyCampaign([$test->segmentOf('Todos', $contacts)]);
    $test->actingAs($test->owner)->patchJson($test->api("/{$campaign->publicId()}"), $patch + [
        'variants' => [['key' => 'A', 'template_id' => $test->template('whatsapp', 'A')], ['key' => 'B', 'template_id' => $test->template('whatsapp', 'B')]],
        'ab_config' => ['sample_pct' => 40, 'metric' => 'clicks', 'wait_hours' => 2],
    ])->assertOk();
    $test->actingAs($test->owner)->postJson($test->api("/{$campaign->publicId()}/schedule"))->assertOk();
    winnerTick($test);

    return $campaign->refresh();
}

function winnerTick($test): void
{
    $test->artisan('igr:campaigns:tick', ['--sync' => true])->assertSuccessful();
}

function winnerHeld($test, Campaign $campaign): int
{
    return $test->inWs(fn () => CampaignRecipient::query()->where('campaign_id', $campaign->id)->where('status', 'held')->count());
}

it('si el proceso se cortó después de elegir la ganadora, la vuelta siguiente le manda al resto', function () {
    $campaign = winnerCampaign($this, 30);
    $held = winnerHeld($this, $campaign);
    expect($held)->toBeGreaterThan(5);
    // Como queda un corte a mitad de camino: la ganadora está guardada y a cinco ya se les había dado hora.
    $campaign->forceFill(['winner_variant' => 'B'])->save();
    $this->inWs(fn () => CampaignRecipient::query()->where('campaign_id', $campaign->id)->where('status', 'held')->limit(5)
        ->update(['status' => 'pending', 'variant' => 'B', 'scheduled_for' => now()]));

    $this->travel(1)->minutes();
    winnerTick($this);
    winnerTick($this);
    $rest = collect($this->fake->dispatched)->slice(30 - $held);
    expect(winnerHeld($this, $campaign))->toBe(0)->and($this->fake->dispatched)->toHaveCount(30)
        ->and($rest->every(fn (OutboundMessage $m) => $m->templateId === $campaign->fresh()->templateFor('B')))->toBeTrue()
        ->and($campaign->fresh()->status)->toBe('sent');
});

it('suelta a los que esperaban por lotes: el número de escrituras no crece con las personas', function () {
    $campaign = winnerCampaign($this, 60);
    expect(winnerHeld($this, $campaign))->toBeGreaterThan(20);
    $this->travel(26)->hours();
    $updates = 0;
    DB::listen(function ($q) use (&$updates): void {
        if (str_starts_with($q->sql, 'update `campaign_recipients`') && str_contains($q->sql, '`variant`')) {
            $updates++;
        }
    });
    winnerTick($this);
    expect(winnerHeld($this, $campaign))->toBe(0)->and($campaign->fresh()->winner_variant)->not->toBeNull()->and($updates)->toBeLessThanOrEqual(2);
});

it('cada persona recibe la ganadora a su hora: la de su zona, dentro de la ventana de su país', function () {
    $mx = $this->contact('Lupe', attrs: ['country' => 'MX', 'timezone' => 'America/Tijuana']);
    $campaign = winnerCampaign($this, 20);
    $this->inWs(fn () => CampaignRecipient::query()->create(['workspace_id' => $this->ws->id, 'campaign_id' => $campaign->id, 'contact_id' => $mx->id, 'is_holdout' => false, 'status' => 'held']));
    $this->travelTo(CarbonImmutable::parse('2026-11-25 07:30:00', 'America/Bogota'));
    $campaign->forceFill(['winner_variant' => 'A'])->save();
    winnerTick($this);

    $row = $this->inWs(fn () => CampaignRecipient::query()->where('campaign_id', $campaign->id)->where('contact_id', $mx->id)->firstOrFail());
    // En Tijuana son las 4:30 de la madrugada: espera a que abra su horario, no el de Bogotá.
    expect($row->variant)->toBe('A')->and($row->status)->toBe('pending')
        ->and($row->scheduled_for->setTimezone('America/Tijuana')->format('Y-m-d H'))->toBe('2026-11-25 09');
});

it('si la cancelan mientras los suelta, nadie que esperaba vuelve a la fila', function () {
    $campaign = winnerCampaign($this, 30);
    $campaign->forceFill(['winner_variant' => 'A'])->save();
    $this->actingAs($this->owner)->postJson($this->api("/{$campaign->publicId()}/cancel"))->assertOk();
    winnerTick($this);
    expect($this->inWs(fn () => CampaignRecipient::query()->where('campaign_id', $campaign->id)->whereIn('status', ['held', 'pending'])->count()))->toBe(0)
        ->and($campaign->fresh()->status)->toBe('cancelled');
});
