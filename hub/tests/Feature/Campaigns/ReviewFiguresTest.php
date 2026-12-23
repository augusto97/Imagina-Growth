<?php

use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Campaigns\Models\CampaignRecipient;
use App\Domain\Consent\Policy\PolicyDecision;
use App\Domain\Consent\Policy\PolicyRequest;
use App\Domain\Consent\Policy\SendPolicy;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Tests\Feature\Campaigns\CampaignFixtures;

/*
 * Las cifras de «Revisar» (0.84.0, auditoría de diciembre: M19, M20, M23 y U28): quienes la reciben, quienes quedan fuera y el
 * grupo de control suman a quienes se eligió; cada motivo se lee en palabras; cada país sale una vez; y el avance cuenta solo a
 * quienes la pueden recibir.
 */
uses(CampaignFixtures::class);

beforeEach(function () {
    $this->campaignWorkspace();
    $this->fake = FakeMessageDispatcher::install();
    $this->travelTo(CarbonImmutable::parse('2026-11-23 10:00:00', 'America/Bogota'));   // lunes
});

function reviewFigures($test, Campaign $campaign): array
{
    return $test->actingAs($test->owner)->postJson($test->api("/{$campaign->publicId()}/review"))->assertOk()->json();
}

it('la recibirán, quedan fuera y grupo de control suman a quienes se eligió, y al enviar son los mismos', function () {
    $allowed = array_map(fn (int $i) => $this->contact('Con permiso '.$i), range(1, 20));
    $noConsent = array_map(fn (int $i) => $this->contact('Sin permiso '.$i, ['email']), range(1, 10));
    foreach (array_slice($allowed, 0, 6) as $busy) {   // ya recibieron una promoción hoy: a estos les sale más tarde
        $this->inWs(fn () => app(SendPolicy::class)->checkAndReserve(new PolicyRequest($this->ws, $busy->fresh(), Channel::WhatsApp, MessageKind::Marketing, 'flow')));
    }
    $campaign = $this->readyCampaign([$this->segmentOf('Todos', [...$allowed, ...$noConsent])], ['holdout_pct' => 30]);

    ['compliance' => $c, 'cost' => $cost] = reviewFigures($this, $campaign);
    expect($c['audience'])->toBe(30)
        ->and($c['will_receive'] + $c['excluded_total'] + $c['holdout'])->toBe(30)
        ->and($c['will_send'] + $c['deferred_total'])->toBe($c['will_receive'])
        ->and($c['holdout'])->toBeGreaterThan(0)->and($c['deferred_total'])->toBeGreaterThan(0)
        ->and(array_sum(array_column($c['excluded'], 'count')))->toBe($c['excluded_total'])
        ->and(array_sum(array_column($c['deferred'], 'count')))->toBe($c['deferred_total'])
        ->and($cost['recipients'])->toBe($c['will_receive']);

    $this->actingAs($this->owner)->postJson($this->api("/{$campaign->publicId()}/schedule"))->assertOk();
    $this->artisan('igr:campaigns:tick', ['--sync' => true])->assertSuccessful();
    expect($this->inWs(fn () => CampaignRecipient::query()->where('campaign_id', $campaign->id)->where('is_holdout', true)->count()))->toBe($c['holdout']);
    // Y la ficha dice por qué cada persona quedó por fuera, también las del grupo de control.
    $out = collect($this->actingAs($this->owner)->getJson($this->api("/{$campaign->publicId()}/report"))->assertOk()->json('report.recipients.reasons'));
    expect($out->firstWhere('reason', 'holdout'))->toMatchArray(['status' => 'skipped', 'count' => $c['holdout']]);
});

it('la ficha y la lista dicen cuántas la recibirán, también las que salen más tarde', function () {
    $people = array_map(fn (int $i) => $this->contact('Persona '.$i), range(1, 4));
    $this->inWs(fn () => app(SendPolicy::class)->checkAndReserve(new PolicyRequest($this->ws, $people[0]->fresh(), Channel::WhatsApp, MessageKind::Marketing, 'flow')));
    $campaign = $this->readyCampaign([$this->segmentOf('Todos', $people)]);

    expect(reviewFigures($this, $campaign)['compliance'])->toMatchArray(['will_send' => 3, 'deferred_total' => 1, 'will_receive' => 4]);
    $this->actingAs($this->owner)->getJson($this->api("/{$campaign->publicId()}"))->assertOk()->assertJsonPath('recipients_estimate', 4);
});

it('el costo muestra cada país una sola vez, también a quien no tiene país', function () {
    $people = [
        $this->contact('Ana'), $this->contact('Sin país', attrs: ['country' => null]), $this->contact('Lupita', attrs: ['country' => 'MX']),
        // Sin permiso: no se cobra, ni en su país.
        $this->contact('Sin permiso', ['email'], ['country' => 'MX']),
    ];
    $cost = reviewFigures($this, $this->readyCampaign([$this->segmentOf('Todos', $people)]))['cost'];

    expect(array_column($cost['by_country'], 'recipients', 'country'))->toBe(['CO' => 2, 'MX' => 1])
        ->and($cost['recipients'])->toBe(3)
        ->and($cost['total_usd'])->toEqualWithDelta(2 * 0.0125 + 0.0397, 0.00001);
});

it('cada motivo se lee en palabras en la revisión y en el reporte, nunca con su código', function () {
    $reasons = collect((new ReflectionClass(PolicyDecision::class))->getConstants())->except(['ALLOW', 'DEFER', 'DENY']);
    $panel = json_decode((string) file_get_contents(resource_path('js/locales/es-CO/campaigns.json')), true)['campaigns']['reasons'];
    $code = $reasons->filter(fn (string $r) => PolicyDecision::label($r) === $r || Str::contains(PolicyDecision::label($r), '_'));

    expect($reasons)->not->toBeEmpty()
        ->and($code->values()->all())->toBe([])
        ->and($reasons->reject(fn (string $r) => isset($panel[$r]))->values()->all())->toBe([]);
});

it('mientras se envía, «Van 0 de 3» cuenta solo a quienes la pueden recibir', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-22 20:00:00', 'America/Bogota'));   // domingo: nada sale hasta mañana
    $people = [...array_map(fn (int $i) => $this->contact('Con permiso '.$i), range(1, 3)), ...array_map(fn (int $i) => $this->contact('Sin permiso '.$i, ['email']), range(1, 9))];
    $campaign = $this->readyCampaign([$this->segmentOf('Todos', $people)]);
    $this->actingAs($this->owner)->postJson($this->api("/{$campaign->publicId()}/schedule"))->assertOk();
    $this->artisan('igr:campaigns:tick', ['--sync' => true])->assertSuccessful();

    $this->actingAs($this->owner)->getJson($this->api("/{$campaign->publicId()}/report"))->assertOk()
        ->assertJsonPath('report.progress.sent', 0)->assertJsonPath('report.progress.total', 3)
        // Y dice cuándo salen: el lunes a las 7:00, no «Enviando».
        ->assertJsonPath('report.progress.next_at', CarbonImmutable::parse('2026-11-23 07:00:00', 'America/Bogota')->utc()->toIso8601String())
        ->assertJsonPath('report.progress.reason', 'scheduled');
});
