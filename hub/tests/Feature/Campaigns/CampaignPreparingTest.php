<?php

use App\Domain\Campaigns\Actions\CampaignSender;
use App\Domain\Campaigns\Actions\PrepareCampaignGroups;
use App\Domain\Campaigns\Jobs\PrepareCampaignJob;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Campaigns\Models\CampaignRecipient;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Campaigns\CampaignFixtures;

/*
 * Mientras se arma la lista de una campaña («Preparando…», 0.84.0) manda lo que haga la persona: si la cancela, la pausa o la
 * edita, no sale nada. Antes la respuesta decía «cancelada» y al terminar la lista volvía sola a «Enviando».
 */
uses(CampaignFixtures::class);

beforeEach(function () {
    $this->campaignWorkspace();
    $this->fake = FakeMessageDispatcher::install();
    $this->travelTo(CarbonImmutable::parse('2026-11-24 09:00:00', 'America/Bogota'));   // martes
    $this->people = [$this->contact('Ana'), $this->contact('Luis'), $this->contact('Marta')];
});

/** Corre `$do` una sola vez, justo después de la primera inserción de la lista. */
function duringPreparation(callable $do): void
{
    $done = false;
    DB::listen(function ($query) use (&$done, $do): void {
        if (! $done && str_contains($query->sql, 'insert') && str_contains($query->sql, 'campaign_recipients')) {
            $done = true;
            $do();
        }
    });
}

function preparingRecipients($test, Campaign $campaign): int
{
    return $test->inWs(fn () => CampaignRecipient::query()->where('campaign_id', $campaign->id)->count());
}

function preparingAct($test, Campaign $campaign, string $action): string
{
    $test->actingAs($test->owner);

    return $action === 'edit'
        ? (string) $test->patchJson($test->api("/{$campaign->publicId()}"), ['name' => 'Corregida'])->assertOk()->json('status')
        : (string) $test->postJson($test->api("/{$campaign->publicId()}/{$action}"))->assertOk()->json('status');
}

/** Una campaña de «ahora» aprobada, con su tarea esperando en la cola. */
function preparingNow($test): Campaign
{
    Queue::fake([PrepareCampaignJob::class]);
    $campaign = $test->readyCampaign([$test->segmentOf('VIP', $test->people)]);
    $test->actingAs($test->owner)->postJson($test->api("/{$campaign->publicId()}/schedule"))->assertOk()->assertJsonPath('status', 'preparing');

    return $campaign;
}

/** Corre la tarea de «Preparando…», como lo haría la cola. */
function runPreparation($test, Campaign $campaign): void
{
    $test->inWs(fn () => app()->call([new PrepareCampaignJob($test->ws->id, $campaign->id), 'handle']));
}

it('cancelar, pausar o editar mientras se arma la lista de una programada la detiene de verdad', function (string $action, string $status) {
    $campaign = $this->readyCampaign([$this->segmentOf('VIP', $this->people)], ['send_mode' => 'scheduled', 'send_at' => now()->addHour()->toIso8601String()]);
    $this->actingAs($this->owner)->postJson($this->api("/{$campaign->publicId()}/schedule"))->assertOk()->assertJsonPath('status', 'scheduled');

    $this->travelTo(now()->addHour()->addSeconds(10));
    $seen = null;
    duringPreparation(function () use (&$seen, $campaign, $action) {
        $seen = preparingAct($this, $campaign, $action);
    });
    $this->artisan('igr:campaigns:tick', ['--sync' => true])->assertSuccessful();
    $this->artisan('igr:campaigns:tick', ['--sync' => true])->assertSuccessful();

    expect($seen)->toBe($status)
        ->and($campaign->refresh()->status)->toBe($status)
        ->and($campaign->started_at)->toBeNull()
        ->and($this->fake->dispatched)->toBeEmpty()
        ->and(preparingRecipients($this, $campaign))->toBe(0);
})->with(['cancelar' => ['cancel', 'cancelled'], 'pausar' => ['pause', 'paused'], 'editar' => ['edit', 'draft']]);

it('aprobar «ahora» responde al instante con «Preparando…», sin repetir la revisión ni armar la lista', function () {
    Queue::fake([PrepareCampaignJob::class]);
    $campaign = $this->readyCampaign([$this->segmentOf('VIP', $this->people)]);
    $review = $this->actingAs($this->owner)->postJson($this->api("/{$campaign->publicId()}/review"))->assertOk()->json('compliance');
    $this->travelTo(now()->addMinutes(2));

    $res = $this->actingAs($this->owner)->postJson($this->api("/{$campaign->publicId()}/schedule"))->assertOk();
    expect($res->json('status'))->toBe('preparing')
        ->and($res->json('editable'))->toBeTrue()
        ->and($res->json('compliance_check.checked_at'))->toBe($review['checked_at'])
        ->and(preparingRecipients($this, $campaign))->toBe(0);
    Queue::assertPushed(PrepareCampaignJob::class, fn (PrepareCampaignJob $job) => $job->campaignId === $campaign->id && ! $job->review);
    $audit = json_decode((string) DB::table('audit_logs')->where('action', 'campaign.approved')->where('subject_id', $campaign->id)->value('changes'), true);
    expect($audit['will_send'])->toBe($review['will_send']);
});

it('una revisión de hace rato se rehace en segundo plano, también en una programada', function () {
    $campaign = $this->readyCampaign([$this->segmentOf('VIP', $this->people)], ['send_mode' => 'scheduled', 'send_at' => now()->addDay()->toIso8601String()]);
    $this->actingAs($this->owner)->postJson($this->api("/{$campaign->publicId()}/review"))->assertOk();
    $before = $campaign->refresh()->compliance_check['checked_at'];
    $this->travelTo(now()->addMinutes(25));

    $this->actingAs($this->owner)->postJson($this->api("/{$campaign->publicId()}/schedule"))->assertOk()->assertJsonPath('status', 'scheduled');
    expect($campaign->refresh()->compliance_check['checked_at'])->not->toBe($before)
        ->and($campaign->status)->toBe('scheduled')
        ->and(preparingRecipients($this, $campaign))->toBe(0);
});

it('cancelar, pausar o editar una que se está preparando «ahora» también la detiene', function (string $action, string $status) {
    $campaign = preparingNow($this);
    duringPreparation(fn () => preparingAct($this, $campaign, $action));
    runPreparation($this, $campaign);

    expect($campaign->refresh()->status)->toBe($status)
        ->and($campaign->started_at)->toBeNull()
        ->and($this->fake->dispatched)->toBeEmpty()
        ->and(preparingRecipients($this, $campaign))->toBe(0);
})->with(['cancelar' => ['cancel', 'cancelled'], 'pausar' => ['pause', 'paused'], 'editar' => ['edit', 'draft']]);

it('pausada mientras se preparaba, al reanudar le llega a cada persona una sola vez', function () {
    $campaign = preparingNow($this);
    duringPreparation(fn () => preparingAct($this, $campaign, 'pause'));
    runPreparation($this, $campaign);
    $this->artisan('igr:campaigns:tick', ['--sync' => true])->assertSuccessful();
    expect($this->fake->dispatched)->toBeEmpty();

    expect(preparingAct($this, $campaign, 'resume'))->toBe('preparing');
    runPreparation($this, $campaign);
    $this->artisan('igr:campaigns:tick', ['--sync' => true])->assertSuccessful();
    expect($this->fake->dispatched)->toHaveCount(3)->and($campaign->refresh()->status)->toBe('sent');
});

it('editada y aprobada otra vez a mitad de la lista vieja, sale solo la nueva', function () {
    $campaign = preparingNow($this);
    $only = $this->segmentOf('Solo Marta', [$this->people[2]]);
    duringPreparation(function () use ($campaign, $only) {
        $this->actingAs($this->owner)->patchJson($this->api("/{$campaign->publicId()}"), ['audience' => ['segments_include' => [$only->publicId()]]])->assertOk();
        $this->actingAs($this->owner)->postJson($this->api("/{$campaign->publicId()}/schedule"))->assertOk()->assertJsonPath('status', 'preparing');
    });
    runPreparation($this, $campaign);
    // La tarea de la lista vieja se dio cuenta, la quitó y pidió la nueva.
    expect($this->fake->dispatched)->toBeEmpty()->and(preparingRecipients($this, $campaign))->toBe(0);
    runPreparation($this, $campaign);
    $this->artisan('igr:campaigns:tick', ['--sync' => true])->assertSuccessful();

    expect(array_map(fn ($m) => $m->contactId, $this->fake->dispatched))->toBe([$this->people[2]->id])
        ->and($campaign->refresh()->status)->toBe('sent');
});

it('si la tarea se pierde, el comando de cada minuto la retoma, y la lista a medias de antes no cuenta', function () {
    $campaign = preparingNow($this);
    $old = $this->contact('Ya no está en el grupo');
    DB::table('campaign_recipients')->insert(['workspace_id' => $this->ws->id, 'campaign_id' => $campaign->id, 'contact_id' => $old->id, 'variant' => 'A', 'status' => 'pending', 'scheduled_for' => now(), 'created_at' => now(), 'updated_at' => now()]);

    $this->artisan('igr:campaigns:tick')->assertSuccessful();
    Queue::assertPushed(PrepareCampaignJob::class, 1);   // la de aprobar: todavía puede estar en la cola
    $this->travelTo(now()->addMinutes(11));
    $this->artisan('igr:campaigns:tick')->assertSuccessful();
    Queue::assertPushed(PrepareCampaignJob::class, 2);

    runPreparation($this, $campaign);
    $this->artisan('igr:campaigns:tick', ['--sync' => true])->assertSuccessful();
    expect(collect($this->fake->dispatched)->pluck('contactId')->sort()->values()->all())->toBe(collect($this->people)->pluck('id')->sort()->values()->all())
        ->and($campaign->refresh()->status)->toBe('sent')->and($campaign->stats['prepare'] ?? null)->toBeNull();
});

it('si no se puede armar la lista, vuelve a borrador con un aviso en vez de quedarse «Preparando…»', function () {
    $campaign = preparingNow($this);
    app()->bind(PrepareCampaignGroups::class, fn () => throw new RuntimeException('sin base de datos'));
    for ($i = 0; $i < CampaignSender::PREPARE_ATTEMPTS; $i++) {
        expect(fn () => runPreparation($this, $campaign))->toThrow(RuntimeException::class);
    }
    expect($campaign->refresh()->status)->toBe('preparing');
    app()->offsetUnset(PrepareCampaignGroups::class);
    runPreparation($this, $campaign);

    expect($campaign->refresh()->status)->toBe('draft')
        ->and(DB::table('notices')->where('kind', 'campaign.not_prepared')->count())->toBeGreaterThan(0)
        ->and($this->fake->dispatched)->toBeEmpty();
    // Aprobarla otra vez empieza la cuenta de cero.
    $this->actingAs($this->owner)->postJson($this->api("/{$campaign->publicId()}/schedule"))->assertOk();
    runPreparation($this, $campaign);
    expect($campaign->refresh()->status)->toBe('sent');
});

it('no se edita una que empezó a enviarse mientras se guardaba', function () {
    $campaign = preparingNow($this);
    $locked = false;
    DB::listen(function ($query) use (&$locked, $campaign): void {
        // Entre leerla y bloquearla, la lista quedó lista.
        if (! $locked && str_contains($query->sql, 'select') && str_contains($query->sql, 'campaigns') && ! str_contains($query->sql, 'for update')) {
            $locked = true;
            runPreparation($this, $campaign);
        }
    });
    $this->actingAs($this->owner)->patchJson($this->api("/{$campaign->publicId()}"), ['name' => 'Tarde'])->assertStatus(422)->assertJsonValidationErrors('status');
    expect($campaign->refresh()->status)->toBe('sent')->and($campaign->name)->toBe('Black Friday VIP');
});

it('una campaña con un error no detiene a las que vienen detrás', function () {
    Log::spy();
    $bad = $this->readyCampaign([$this->segmentOf('VIP', $this->people)], ['send_mode' => 'scheduled', 'send_at' => now()->addHour()->toIso8601String()]);
    $good = $this->readyCampaign([$this->segmentOf('Solo Ana', [$this->people[0]])], ['send_mode' => 'scheduled', 'send_at' => now()->addHour()->toIso8601String()]);
    foreach ([$bad, $good] as $c) {
        $this->actingAs($this->owner)->postJson($this->api("/{$c->publicId()}/schedule"))->assertOk();
    }
    DB::table('campaigns')->where('id', $bad->id)->update(['channel' => 'fax']); // un dato dañado: falla al despachar

    $this->travelTo(now()->addHour()->addSeconds(10));
    $this->artisan('igr:campaigns:tick', ['--sync' => true])->assertSuccessful();
    expect($good->refresh()->status)->toBe('sent')->and($this->fake->dispatched)->toHaveCount(1);
    Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context) => $message === 'igr.task.item_failed' && $context['task'] === 'campaigns.tick' && $context['campaign'] === $bad->id);
});
