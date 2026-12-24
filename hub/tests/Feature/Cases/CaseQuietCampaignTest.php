<?php

use App\Domain\Campaigns\Actions\ReviewCampaign;
use App\Domain\Campaigns\Models\CampaignRecipient;
use App\Domain\Messaging\Jobs\SendMessageJob;
use App\Domain\Messaging\Models\Message;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Campaigns\CampaignFixtures;

require_once __DIR__.'/CaseFixtures.php';

uses(CampaignFixtures::class);

/*
 * Una campaña y quien reclama (0.91.0, docs/diseno/casos-pqr-ayuda.md §2.6): la revisión dice cuántas personas quedan por fuera, a ellas no les
 * llega y saberlo no cuesta una consulta por persona.
 */

beforeEach(function () {
    Storage::fake('local');
    Queue::fake([SendMessageJob::class]);
    $this->campaignWorkspace();
    $this->connectedSite($this->ws, 'tienda.test');
    // Martes 5 de enero de 2027, 10:00 en Bogotá.
    $this->travelTo(CarbonImmutable::parse('2027-01-05 10:00', 'America/Bogota'));
    $this->people = array_map(fn (int $i) => $this->contact('Persona '.$i, ['email']), range(1, 6));
    $this->contact = $this->people[0];
});

it('la revisión dice cuántas personas quedan por fuera porque reclaman, y a ellas no les llega', function () {
    foreach ([['claim', 0], ['return', 1], ['suggestion', 2]] as [$kind, $i]) {
        casOpen($this, ['kind' => $kind, 'contact' => $this->people[$i], 'tell' => false]);
    }
    $campaign = $this->readyCampaign([$this->segmentOf('Todos', $this->people)], [], 'email');
    $review = $this->actingAs($this->owner)->postJson($this->api("/{$campaign->publicId()}/review"))->assertOk()->json('compliance');
    expect($review)->toMatchArray(['audience' => 6, 'will_receive' => 4, 'excluded' => [['reason' => 'open_case', 'label' => 'Tiene un reclamo abierto: no recibe promociones hasta que se resuelva', 'count' => 2]]]);

    $this->postJson($this->api("/{$campaign->publicId()}/schedule"))->assertOk();
    $this->artisan('igr:campaigns:tick', ['--sync' => true])->assertSuccessful();
    $rows = $this->inWs(fn () => CampaignRecipient::query()->where('campaign_id', $campaign->id)->get()->keyBy('contact_id'));
    expect($rows[$this->people[0]->id])->status->toBe('denied')->reason->toBe('open_case')
        ->and($rows[$this->people[1]->id]->reason)->toBe('open_case')
        ->and($this->inWs(fn () => Message::query()->where('campaign_id', $campaign->id)->pluck('contact_id')->all()))->toEqualCanonicalizing(array_map(fn ($c) => $c->id, array_slice($this->people, 2)));

    // El informe lo cuenta con ese motivo.
    $report = $this->getJson($this->api("/{$campaign->publicId()}/report"))->assertOk()->json('report');
    expect(json_encode($report))->toContain('open_case');
});

it('mirarlo no hace una consulta por persona: una campaña con más gente no pregunta más por los casos', function () {
    casOpen($this, ['tell' => false]);
    $campaign = $this->readyCampaign([$this->segmentOf('Todos', $this->people)], [], 'email');
    DB::enableQueryLog();
    $this->inWs(fn () => app(ReviewCampaign::class)->handle($this->ws->fresh(), $campaign));
    $queries = implode("\n", array_column(DB::getQueryLog(), 'query'));
    DB::disableQueryLog();
    expect($queries)->not->toContain('support_cases')->not->toContain('`case_open` from');
});
