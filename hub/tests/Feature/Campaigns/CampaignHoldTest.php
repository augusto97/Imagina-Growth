<?php

use App\Domain\Billing\Usage\BillingStatus;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Campaigns\Models\CampaignRecipient;
use App\Domain\Campaigns\Support\WaRateCard;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Messaging\Support\ChannelFault;
use App\Domain\Messaging\Support\ChannelHealth;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Templates\Contracts\TemplateRenderer;
use App\Domain\Templates\Data\RenderContext;
use App\Domain\Templates\Data\RenderedMessage;
use App\Support\Pii\BlindIndex;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Campaigns\CampaignFixtures;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * Una campaña que no puede salir por el canal, la plantilla o el plan (0.77.0, modulos.md M10): queda en pausa con el motivo, los
 * que faltan siguen pendientes, sigue sola cuando se arregla y nadie la recibe dos veces. Antes todos quedaban «no permitido»
 * y la campaña, «Enviada».
 */
uses(MessagingFixtures::class, CampaignFixtures::class);

beforeEach(function () {
    $this->setUpMessaging();
    WaRateCard::seed();
    app()->instance(TemplateRenderer::class, new class implements TemplateRenderer
    {
        public function render(string $templateId, RenderContext $context): RenderedMessage
        {
            return new RenderedMessage(waTemplateName: 'oferta', waLanguage: 'es', waComponents: []);
        }
    });
    $this->travelTo(CarbonImmutable::parse('2026-11-17 10:00:00', 'America/Bogota'));
    Mail::fake();
    $this->fails = []; // teléfono => código de Meta; '*' para todos
    $this->failAfter = null; // la clave deja de servir después de tantos envíos buenos
    $this->got = [];
    Http::fake(['graph.test/*' => function (HttpRequest $r) {
        if (preg_match('#/(messages|marketing_messages)$#', (string) parse_url($r->url(), PHP_URL_PATH)) !== 1) {
            return Http::response(['success' => true, 'data' => []]);
        }
        $to = (string) $r['to'];
        $code = $this->fails[$to] ?? $this->fails['*'] ?? ($this->failAfter !== null && count($this->got) >= $this->failAfter ? 190 : null);
        if ($code !== null) {
            return Http::response(['error' => ['code' => $code, 'message' => 'Error de prueba']], $code === 190 ? 401 : 400);
        }
        $this->got[] = $to;

        return Http::response(['messages' => [['id' => 'wamid.C'.count($this->got)]]]);
    }]);
    $this->people = array_map(fn (int $i) => $this->contact('Persona '.$i, ['whatsapp'], ['phone' => '+57310555120'.$i, 'phone_bidx' => BlindIndex::phone($this->ws->id, '+57310555120'.$i)]), range(1, 4));
    Queue::fake([DeliverTeamNotice::class]);
});

/** Una campaña programada para dentro de una hora; `$before` pasa justo antes de que salga. */
function holdCampaign(object $test, ?callable $before = null): Campaign
{
    $campaign = $test->readyCampaign([$test->segmentOf('Todos', $test->people)], ['send_mode' => 'scheduled', 'send_at' => now()->addHour()->toIso8601String()]);
    $test->actingAs($test->owner)->postJson($test->api("/{$campaign->publicId()}/schedule"))->assertOk();
    $test->travel(61)->minutes();
    $before !== null && $before();
    holdTick($test);

    return $campaign->refresh();
}

function holdTick(object $test): void
{
    $test->artisan('igr:messages:requeue')->assertSuccessful();
    $test->artisan('igr:campaigns:tick', ['--sync' => true])->assertSuccessful();
}

/** @return array<string, int> */
function holdRecipients(object $test, Campaign $campaign): array
{
    return $test->inWs(fn () => CampaignRecipient::query()->where('campaign_id', $campaign->id)->pluck('status')->countBy()->sortKeys()->all());
}

function holdNotices(string $kind): int
{
    return Queue::pushed(DeliverTeamNotice::class, fn (DeliverTeamNotice $j) => $j->notice['kind'] === $kind)->count();
}

it('con el canal desconectado queda en pausa con el motivo y nadie pierde su turno; al volver sigue sola', function () {
    $campaign = holdCampaign($this, fn () => $this->wa->forceFill(['status' => 'error'])->save());
    expect($campaign->status)->toBe(Campaign::PAUSED)->and(holdRecipients($this, $campaign))->toBe(['pending' => 4])->and(holdNotices('campaign.held'))->toBe(1);
    $hold = $this->actingAs($this->owner)->getJson($this->api("/{$campaign->publicId()}"))->assertOk()->json('hold');
    expect($hold)->toMatchArray(['reason' => 'channel_unavailable', 'auto' => true, 'ready' => false])->and($hold['message'])->toContain('Conexiones');
    expect(DB::table('audit_logs')->where('action', 'campaign.held')->where('subject_id', $campaign->id)->count())->toBe(1);

    // Mientras siga caído, ni se mueve ni vuelve a avisar.
    $this->travel(5)->minutes();
    holdTick($this);
    expect($campaign->refresh()->status)->toBe(Campaign::PAUSED)->and(holdNotices('campaign.held'))->toBe(1);

    $this->wa->forceFill(['status' => 'active'])->save();
    holdTick($this);
    holdTick($this);
    expect($campaign->refresh()->status)->toBe(Campaign::SENT)->and($campaign->stats['hold'] ?? null)->toBeNull()
        ->and($this->got)->toHaveCount(4)->and(array_unique($this->got))->toHaveCount(4);
    expect(DB::table('audit_logs')->where('action', 'campaign.hold_released')->where('subject_id', $campaign->id)->count())->toBe(1);
});

it('si la clave deja de servir a mitad, los que faltan esperan y nadie la recibe dos veces', function () {
    $this->failAfter = 2;
    $campaign = holdCampaign($this);
    expect($campaign->status)->toBe(Campaign::PAUSED)->and($campaign->stats['hold']['reason'])->toBe('channel_problem')->and($this->wa->refresh()->problem)->toBe(ChannelFault::AUTH);
    expect($this->got)->toHaveCount(2)
        ->and($this->inWs(fn () => Message::query()->where('campaign_id', $campaign->id)->where('status', 'failed')->count()))->toBe(0);

    // Con la campaña detenida, cada hora sale uno de los que esperan para saber si la cuenta ya volvió.
    $this->travel(61)->minutes();
    holdTick($this);
    holdTick($this);
    expect($this->wa->refresh()->problem)->toBe(ChannelFault::AUTH)->and($campaign->refresh()->status)->toBe(Campaign::PAUSED);

    $this->failAfter = null;
    $this->travel(61)->minutes();
    foreach (range(1, 4) as $_) {
        holdTick($this);
        $this->travel(1)->minutes();
    }
    expect($this->wa->refresh()->problem)->toBeNull()->and($campaign->refresh()->status)->toBe(Campaign::SENT)
        ->and($this->got)->toHaveCount(4)->and(array_unique($this->got))->toHaveCount(4);
});

it('si se arregla más de un día después no sigue sola: avisa una vez que ya se puede reanudar', function () {
    $campaign = holdCampaign($this, fn () => $this->wa->forceFill(['status' => 'error'])->save());
    $this->travel(25)->hours();
    $this->wa->forceFill(['status' => 'active'])->save();
    holdTick($this);
    holdTick($this);
    expect($campaign->refresh()->status)->toBe(Campaign::PAUSED)->and(holdNotices('campaign.ready'))->toBe(1)->and($this->got)->toBe([]);
    $this->actingAs($this->owner)->getJson($this->api("/{$campaign->publicId()}"))->assertJsonPath('hold.ready', true)->assertJsonPath('hold.auto', false);

    $this->actingAs($this->owner)->postJson($this->api("/{$campaign->publicId()}/resume"))->assertOk()->assertJsonPath('hold', null);
    holdTick($this);
    expect(array_unique($this->got))->toHaveCount(4);
});

it('una plantilla que Meta pausa detiene la campaña; con la plantilla aprobada otra vez, sigue', function () {
    $campaign = holdCampaign($this, fn () => $this->inWs(fn () => WaTemplate::query()->sole()->forceFill(['status' => 'PAUSED'])->save()));
    expect($campaign->status)->toBe(Campaign::PAUSED)->and($campaign->stats['hold']['reason'])->toBe('template')->and(holdRecipients($this, $campaign))->toBe(['pending' => 4]);

    $this->inWs(fn () => WaTemplate::query()->sole()->forceFill(['status' => 'APPROVED'])->save());
    holdTick($this);
    holdTick($this);
    expect($campaign->refresh()->status)->toBe(Campaign::SENT)->and(array_unique($this->got))->toHaveCount(4);
});

it('si Meta dice al enviar que la plantilla está desactivada, espera a que alguien la revise y la reanude', function () {
    $this->fails = ['*' => 132016];
    $campaign = holdCampaign($this);
    expect($campaign->status)->toBe(Campaign::PAUSED)->and($campaign->stats['hold'])->toMatchArray(['reason' => 'template', 'manual' => true])->and($this->wa->refresh()->problem)->toBeNull()
        ->and($this->inWs(fn () => Message::query()->where('campaign_id', $campaign->id)->where('status', 'failed')->count()))->toBe(0);
    $this->fails = [];
    holdTick($this);
    expect($campaign->refresh()->status)->toBe(Campaign::PAUSED);
    $this->actingAs($this->owner)->postJson($this->api("/{$campaign->publicId()}/resume"))->assertOk();
    foreach (range(1, 3) as $_) {
        holdTick($this);
    }
    expect($campaign->refresh()->status)->toBe(Campaign::SENT)->and($this->got)->toHaveCount(4)->and(array_unique($this->got))->toHaveCount(4);
});

it('lo que es de una persona no detiene la campaña', function () {
    $phones = array_map(fn ($c) => ltrim((string) $c->phone, '+'), $this->people);
    $this->fails = [$phones[0] => 131026, $phones[1] => 132012];
    $campaign = holdCampaign($this);
    holdTick($this);
    expect($campaign->refresh()->status)->toBe(Campaign::SENT)->and($this->got)->toHaveCount(2)->and($campaign->stats['hold'] ?? null)->toBeNull();
});

it('con la cuenta suspendida por pago, los que faltan quedan pendientes y no «no permitido»', function () {
    $campaign = holdCampaign($this, function () {
        DB::table('accounts')->where('id', $this->ws->account_id)->update(['billing_status' => BillingStatus::SUSPENDED]);

    });
    expect($campaign->status)->toBe(Campaign::PAUSED)->and($campaign->stats['hold']['reason'])->toBe('billing_suspended')->and(holdRecipients($this, $campaign))->toBe(['pending' => 4]);
});

it('la cancelada mientras esperaba no se reanuda', function () {
    $campaign = holdCampaign($this, fn () => $this->wa->forceFill(['status' => 'error'])->save());
    $this->actingAs($this->owner)->postJson($this->api("/{$campaign->publicId()}/cancel"))->assertOk();
    $this->wa->forceFill(['status' => 'active'])->save();
    app(ChannelHealth::class)->recovered($this->wa->refresh());
    holdTick($this);
    expect($campaign->refresh()->status)->toBe(Campaign::CANCELLED)->and($this->got)->toBe([]);
});
