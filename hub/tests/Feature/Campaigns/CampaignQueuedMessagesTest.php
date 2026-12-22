<?php

use App\Domain\Campaigns\Actions\CampaignSender;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Campaigns\Models\CampaignRecipient;
use App\Domain\Campaigns\Support\WaRateCard;
use App\Domain\Messaging\Jobs\SendMessageJob;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Sending\UnsubscribeService;
use App\Domain\Messaging\Support\SendCaps;
use App\Domain\Templates\Contracts\TemplateRenderer;
use App\Domain\Templates\Data\RenderContext;
use App\Domain\Templates\Data\RenderedMessage;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Campaigns\CampaignFixtures;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * Una campaña por un dominio de correo nuevo tarda días (0.75.0): no dice «Enviada» con casi todo en la fila, pausar y
 * cancelar detienen lo que espera, la revisión dice cuántos días tomará y la lista muestra cuánto lleva.
 */
uses(MessagingFixtures::class, CampaignFixtures::class);

beforeEach(function () {
    $this->setUpMessaging();
    WaRateCard::seed();
    app()->instance(TemplateRenderer::class, new class implements TemplateRenderer
    {
        public function render(string $templateId, RenderContext $context): RenderedMessage
        {
            return new RenderedMessage(subject: 'Oferta', html: '<html><body><p>Hola</p></body></html>', text: 'Hola');
        }
    });
    // Martes 17 de noviembre de 2026, 10:00 en Bogotá. El domingo 22 no sale marketing.
    $this->travelTo(CarbonImmutable::parse('2026-11-17 10:00:00', 'America/Bogota'));
    config(['igr-messaging.warmup' => [2, 3, 100]]);
    $this->email->forceFill(['warmup_started_at' => now()])->save();
    $this->people = array_map(fn (int $i) => $this->contact('Persona '.$i, ['email']), range(1, 7));
});

function warmupCampaign($test): Campaign
{
    $campaign = $test->readyCampaign([$test->segmentOf('Todos', $test->people)], [], 'email');
    $test->actingAs($test->owner)->postJson($test->api("/{$campaign->publicId()}/schedule"))->assertOk();
    $test->artisan('igr:campaigns:tick', ['--sync' => true])->assertSuccessful();

    return $campaign->refresh();
}

/** @return array<string, int> mensajes de la campaña por estado */
function campaignMessagesByStatus($test, Campaign $campaign): array
{
    return $test->inWs(fn () => Message::query()->where('campaign_id', $campaign->id)->pluck('status')->countBy()->sortKeys()->all());
}

/** Pasa el tiempo hasta esa hora de Bogotá, con los comandos de cada minuto. */
function campaignMinute($test, string $at): void
{
    $test->travelTo(CarbonImmutable::parse($at, 'America/Bogota'));
    $test->artisan('igr:messages:requeue')->assertSuccessful();
    $test->artisan('igr:campaigns:tick', ['--sync' => true])->assertSuccessful();
}

function campaignAction($test, Campaign $campaign, string $action): TestResponse
{
    return $test->actingAs($test->owner)->postJson($test->api("/{$campaign->publicId()}/{$action}"));
}

it('sigue «enviándose» mientras tenga mensajes esperando y se cierra cuando sale el último', function () {
    $campaign = warmupCampaign($this);
    expect(campaignMessagesByStatus($this, $campaign))->toBe(['deferred' => 5, 'sent' => 2])->and($campaign->status)->toBe('sending');

    $list = $this->actingAs($this->owner)->getJson($this->api())->assertOk()->json('data.0');
    expect($list['progress'])->toMatchArray(['sent' => 2, 'total' => 7, 'waiting' => 5, 'reason' => 'account_cap'])->and($list['progress']['next_at'])->not->toBeNull();
    $report = $this->actingAs($this->owner)->getJson($this->api("/{$campaign->publicId()}/report"))->assertOk()->json('report');
    expect($report['recipients']['by_status'])->toMatchArray(['sent' => 2, 'queued' => 5])->and($report['progress']['total'])->toBe(7);

    // El segundo día salen tres más y el tercero, el resto.
    campaignMinute($this, '2026-11-17 19:01:00');   // el tope se renueva a medianoche UTC, ya de noche en Bogotá
    campaignMinute($this, '2026-11-18 07:01:00');
    expect(campaignMessagesByStatus($this, $campaign))->toBe(['deferred' => 2, 'sent' => 5])->and($campaign->refresh()->status)->toBe('sending');
    campaignMinute($this, '2026-11-18 19:01:00');
    campaignMinute($this, '2026-11-19 07:01:00');
    campaignMinute($this, '2026-11-19 07:02:00');
    expect(campaignMessagesByStatus($this, $campaign))->toBe(['sent' => 7])->and($campaign->refresh()->status)->toBe('sent')->and($campaign->finished_at)->not->toBeNull();
    expect($this->actingAs($this->owner)->getJson($this->api())->json('data.0.progress'))->toBeNull();
});

it('en pausa no sale nada de lo que esperaba, y al reanudar sigue', function () {
    $campaign = warmupCampaign($this);
    campaignAction($this, $campaign, 'pause')->assertOk();

    campaignMinute($this, '2026-11-18 07:01:00');
    campaignMinute($this, '2026-11-18 09:00:00');
    expect(campaignMessagesByStatus($this, $campaign))->toBe(['deferred' => 5, 'sent' => 2])->and($campaign->refresh()->status)->toBe('paused');
    expect($this->inWs(fn () => Message::query()->where('campaign_id', $campaign->id)->where('status', 'deferred')->pluck('policy_reason')->unique()->all()))->toBe(['campaign_paused']);

    campaignAction($this, $campaign, 'resume')->assertOk();
    campaignMinute($this, '2026-11-18 09:01:00');
    expect(campaignMessagesByStatus($this, $campaign))->toBe(['deferred' => 2, 'sent' => 5]);
});

it('cancelar cierra lo que esperaba con su motivo y le devuelve el cupo del día a cada persona', function () {
    $campaign = warmupCampaign($this);
    campaignAction($this, $campaign, 'cancel')->assertOk();

    expect(campaignMessagesByStatus($this, $campaign))->toBe(['sent' => 2, 'skipped' => 5])->and($campaign->refresh()->status)->toBe('cancelled');
    $recipients = $this->inWs(fn () => CampaignRecipient::query()->where('campaign_id', $campaign->id)->get());
    expect($recipients->where('status', 'skipped')->pluck('reason')->unique()->values()->all())->toBe(['cancelled'])->and($recipients->where('status', 'skipped'))->toHaveCount(5);

    campaignMinute($this, '2026-11-18 07:01:00');
    expect(campaignMessagesByStatus($this, $campaign))->toBe(['sent' => 2, 'skipped' => 5]);

    // La corregida les puede salir el mismo día: el cupo de la cancelada no quedó gastado.
    $this->travelTo(CarbonImmutable::parse('2026-11-17 11:00:00', 'America/Bogota'));
    config(['igr-messaging.warmup' => [100]]);
    expect(campaignMessagesByStatus($this, warmupCampaign($this)))->toBe(['sent' => 5]);
});

it('un trabajo que ya estaba en la cola tampoco sale si la campaña se canceló en ese instante', function () {
    Queue::fake([SendMessageJob::class]);
    $campaign = warmupCampaign($this);
    $message = $this->inWs(fn () => Message::query()->where('campaign_id', $campaign->id)->where('status', 'queued')->firstOrFail());
    $campaign->forceFill(['status' => Campaign::CANCELLED])->save();

    $this->inWs(fn () => app()->call([new SendMessageJob($this->ws->id, $message->id), 'handle']));
    expect($message->refresh()->status)->toBe('skipped')->and($message->policy_reason)->toBe('cancelled');
});

it('quien se da de baja a mitad de la campaña queda «se dio de baja» en los destinatarios y no la deja abierta', function () {
    $campaign = warmupCampaign($this);
    $waiting = $this->inWs(fn () => Message::query()->where('campaign_id', $campaign->id)->where('status', 'deferred')->pluck('contact_id')->all());
    $this->inWs(function () use ($waiting) {
        foreach ($waiting as $id) {
            app(UnsubscribeService::class)->unsubscribe($this->ws, $id, 'email', 'channel', 'link');
        }
    });

    campaignMinute($this, '2026-11-18 07:01:00');
    campaignMinute($this, '2026-11-18 07:02:00');
    expect(campaignMessagesByStatus($this, $campaign))->toBe(['denied' => 5, 'sent' => 2])->and($campaign->refresh()->status)->toBe('sent');
    $reasons = $this->actingAs($this->owner)->getJson($this->api("/{$campaign->publicId()}/report"))->json('report.recipients.reasons');
    expect($reasons)->toBe([['status' => 'denied', 'reason' => 'unsubscribed', 'count' => 5]]);
});

it('un mensaje perdido en la fila no deja la campaña abierta para siempre', function () {
    Queue::fake([SendMessageJob::class]);
    $campaign = warmupCampaign($this);
    expect($campaign->status)->toBe('sending');
    DB::table('messages')->where('campaign_id', $campaign->id)->update(['queued_at' => now()->subHours(30), 'updated_at' => now()->subHours(30)]);

    $this->artisan('igr:messages:stuck')->assertSuccessful();
    $this->artisan('igr:campaigns:tick', ['--sync' => true])->assertSuccessful();
    expect(campaignMessagesByStatus($this, $campaign))->toBe(['failed' => 7])->and($campaign->refresh()->status)->toBe('sent');
});

it('la revisión dice cuántos días tomará con el tope real del dominio', function () {
    $campaign = $this->readyCampaign([$this->segmentOf('Todos', $this->people)], [], 'email');
    $review = fn () => $this->actingAs($this->owner)->postJson($this->api("/{$campaign->publicId()}/review"))->assertOk()->json('compliance.warmup');

    // 2 el martes, 3 el miércoles y los otros 2 el jueves.
    expect($review())->toBe(['days' => 3, 'first_day' => 2, 'finish_on' => '2026-11-19']);
    // Con el dominio ya calentado sale el mismo día: no hay nada que avisar.
    config(['igr-messaging.warmup' => [100]]);
    expect($review())->toBeNull();
    $this->email->forceFill(['warmup_started_at' => null])->save();
    expect($review())->toBeNull();
});

it('el plan del calentamiento se salta el domingo y cuenta lo que ya gastó o espera hoy', function () {
    config(['igr-messaging.warmup' => [10, 10, 10, 10]]);
    $this->travelTo(CarbonImmutable::parse('2026-11-21 09:00:00', 'America/Bogota'));   // sábado
    $this->email->forceFill(['warmup_started_at' => now()])->save();
    $this->inWs(function () {
        $account = ChannelAccount::query()->findOrFail($this->email->id);
        SendCaps::reserve($account);
        // Sábado 9, domingo nada, lunes 10 y martes 6.
        expect(SendCaps::warmupPlan($account, 25, CarbonImmutable::now(), 'CO', 'America/Bogota'))->toBe(['days' => 4, 'first_day' => 9, 'finish_on' => '2026-11-24']);
    });
});

it('la revisión del estado a mitad del lote detiene los que faltaban', function () {
    config(['igr-messaging.warmup' => []]);
    $this->people = array_map(fn (int $i) => $this->contact('Otra '.$i, ['email']), range(1, 40));
    $campaign = $this->readyCampaign([$this->segmentOf('Cuarenta', $this->people)], [], 'email');
    $campaign->forceFill(['status' => Campaign::SENDING, 'started_at' => now()])->save();
    $this->inWs(function () use ($campaign) {
        app(CampaignSender::class)->materialize($this->ws, $campaign);
        $done = 0;
        Message::created(function () use (&$done, $campaign) {
            if (++$done === 10) {
                Campaign::query()->whereKey($campaign->id)->update(['status' => Campaign::PAUSED]);
            }
        });
        app(CampaignSender::class)->sendDue($this->ws, $campaign);
        expect(Message::query()->where('campaign_id', $campaign->id)->count())->toBe(25);
    });
});
