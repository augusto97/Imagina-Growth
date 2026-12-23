<?php

use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Campaigns\Models\CampaignRecipient;
use App\Domain\Campaigns\Support\WaRateCard;
use App\Domain\Consent\Policy\PolicyDecision;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Jobs\SendMessageJob;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\SendCaps;
use App\Domain\Templates\Contracts\TemplateRenderer;
use App\Domain\Templates\Data\RenderContext;
use App\Domain\Templates\Data\RenderedMessage;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Tests\Feature\Campaigns\CampaignFixtures;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * Una promoción al día por persona, contada el día en que **sale** (0.84.0, cumplimiento.md §4.2). Lo que se preparó un día
 * y salió otro —por la noche, el tope de un dominio nuevo o del número, o una campaña en pausa que se reanudó— seguía
 * contando el día en que se preparó: el día en que llegaba, la persona podía recibir otra.
 */
uses(MessagingFixtures::class, CampaignFixtures::class);

beforeEach(function () {
    $this->setUpMessaging();
    WaRateCard::seed();
    // Martes 17 de noviembre de 2026, 10:00 en Bogotá.
    $this->travelTo(CarbonImmutable::parse('2026-11-17 10:00:00', 'America/Bogota'));
    Http::fake(['graph.test/*' => fn () => $this->meta ?? Http::response(['messages' => [['id' => 'wamid.'.uniqid()]]])]);
    $this->meta = null;
    app()->instance(TemplateRenderer::class, new class implements TemplateRenderer
    {
        public function render(string $templateId, RenderContext $context): RenderedMessage
        {
            return $templateId === 'tpl_wa' ? new RenderedMessage(waTemplateName: 'oferta', waLanguage: 'es', waComponents: [])
                : new RenderedMessage(subject: 'Oferta', html: '<html><body><p>Hola</p></body></html>', text: 'Hola');
        }
    });
});

/** Prepara una promoción (queda en la fila sin que nadie la atienda) y la devuelve; null si la política la aplazó. */
function promo($test, ?Contact $to = null, Channel $channel = Channel::WhatsApp): ?Message
{
    Queue::fake([SendMessageJob::class]);
    $result = $test->inWs(fn () => app(MessageDispatcher::class)->dispatch(new OutboundMessage(
        $test->ws->id, ($to ?? $test->contact)->id, $channel, MessageKind::Marketing, 'flow', sourceId: 'fl_01', templateId: $channel === Channel::Email ? 'tpl_email' : 'tpl_wa',
    )), $test->ws->fresh());

    return $result->status === DispatchResult::QUEUED ? $test->inWs(fn () => Message::query()->findOrFail($result->messageId)) : null;
}

/** El proceso de la cola toma el mensaje a esa hora de Bogotá (antes, el comando de cada minuto lo devuelve a la fila). */
function promoWork($test, Message $message, string $at): Message
{
    $test->travelTo(CarbonImmutable::parse($at, 'America/Bogota'));
    Queue::fake([SendMessageJob::class]);
    $test->artisan('igr:messages:requeue')->assertSuccessful();
    $test->inWs(fn () => app()->call([new SendMessageJob($test->ws->id, $message->id), 'handle']), $test->ws->fresh());

    return $message->refresh();
}

/** El cupo gastado de la persona: día (Ymd) o semana (oW) → cuántos. */
function promoCount($test, string $kind, string $period, ?Contact $of = null): int
{
    return (int) Redis::connection()->get('ws:'.$test->ws->id.':freq:'.($of ?? $test->contact)->id.":{$kind}:{$period}");
}

/** Cuántas promociones recibió en un mismo día (de Bogotá) quien más recibió. */
function busiestDay($test): int
{
    return (int) $test->inWs(fn () => Message::query()->whereNotNull('sent_at')->where('kind', 'marketing')->get()
        ->countBy(fn (Message $m) => $m->contact_id.'|'.CarbonImmutable::instance($m->sent_at)->setTimezone('America/Bogota')->toDateString())->max());
}

/** Una campaña de correo aprobada a esa hora, con la vuelta de cada minuto. */
function promoCampaign($test, array $people, string $at): Campaign
{
    promoMinute($test, $at);
    $campaign = $test->readyCampaign([$test->segmentOf('Todos', $people)], ['template_id' => $test->template('email')], 'email');
    $test->actingAs($test->owner)->postJson($test->api("/{$campaign->publicId()}/schedule"))->assertOk();
    promoMinute($test, $at);

    return $campaign->refresh();
}

function promoMinute($test, string $at): void
{
    $test->travelTo(CarbonImmutable::parse($at, 'America/Bogota'));
    $test->artisan('igr:messages:requeue')->assertSuccessful();
    $test->artisan('igr:campaigns:tick', ['--sync' => true])->assertSuccessful();
}

function promoStatuses($test, Campaign $campaign): array
{
    return $test->inWs(fn () => Message::query()->where('campaign_id', $campaign->id)->pluck('status')->countBy()->sortKeys()->all());
}

it('dominio nuevo: a quien la campaña del martes le llega el miércoles no le llega otra ese mismo día', function () {
    config(['igr-messaging.warmup' => [1, 100, 100]]);
    $this->email->forceFill(['warmup_started_at' => now()])->save();
    $people = array_map(fn (int $i) => $this->contact('Persona '.$i, ['email']), range(1, 4));

    $first = promoCampaign($this, $people, '2026-11-17 10:00:00');
    expect(promoStatuses($this, $first))->toBe(['deferred' => 3, 'sent' => 1]);
    promoMinute($this, '2026-11-17 19:01:00');
    promoMinute($this, '2026-11-18 07:01:00');
    expect(promoStatuses($this, $first))->toBe(['sent' => 4]);

    // La segunda, el miércoles a las 9:00: solo a quien le llegó la primera el martes. Las otras tres esperan al jueves.
    $second = promoCampaign($this, $people, '2026-11-18 09:00:00');
    $waiting = $this->inWs(fn () => CampaignRecipient::query()->where('campaign_id', $second->id)->where('status', 'deferred')->get());
    expect(promoStatuses($this, $second))->toBe(['sent' => 1])->and($waiting)->toHaveCount(3)
        ->and($waiting->pluck('reason')->unique()->all())->toBe(['frequency_day'])->and(busiestDay($this))->toBe(1);

    // Nadie se queda sin ella.
    promoMinute($this, '2026-11-19 07:01:00');
    promoMinute($this, '2026-11-19 07:02:00');
    expect(promoStatuses($this, $second))->toBe(['sent' => 4])->and(busiestDay($this))->toBe(1)->and($second->refresh()->status)->toBe('sent');
});

it('una campaña en pausa que se reanuda espera al otro día con quien ya recibió otra promoción, sin perder a nadie', function () {
    config(['igr-messaging.warmup' => [1, 100, 100]]);
    $this->email->forceFill(['warmup_started_at' => now()])->save();
    $people = array_map(fn (int $i) => $this->contact('Persona '.$i, ['email']), range(1, 4));
    $first = promoCampaign($this, $people, '2026-11-17 10:00:00');
    $act = fn (string $action) => $this->actingAs($this->owner)->postJson($this->api("/{$first->publicId()}/{$action}"))->assertOk();
    $act('pause');

    $second = promoCampaign($this, $people, '2026-11-18 09:00:00');
    expect(promoStatuses($this, $second))->toBe(['sent' => 4]);
    $spent = SendCaps::warmup($this->email->refresh())['sent_today'];
    $act('resume');
    promoMinute($this, '2026-11-18 09:05:00');

    $waiting = $this->inWs(fn () => Message::query()->where('campaign_id', $first->id)->where('status', 'deferred')->get());
    expect($waiting)->toHaveCount(3)->and($waiting->pluck('policy_reason')->unique()->all())->toBe([PolicyDecision::FREQUENCY_DAY])
        ->and(CarbonImmutable::instance($waiting[0]->deferred_until)->setTimezone('America/Bogota')->format('Y-m-d H:i'))->toBe('2026-11-19 07:00')
        ->and(busiestDay($this))->toBe(1)
        ->and(SendCaps::warmup($this->email->refresh())['sent_today'])->toBe($spent); // lo que no salió no gasta el tope del dominio
    // La pantalla dice cuántas van y desde cuándo siguen las que faltan.
    $progress = $this->actingAs($this->owner)->getJson($this->api("/{$first->publicId()}/report"))->assertOk()->json('report.progress');
    expect($progress)->toMatchArray(['sent' => 1, 'total' => 4, 'waiting' => 3, 'reason' => 'frequency_day'])
        ->and(CarbonImmutable::parse($progress['next_at'])->setTimezone('America/Bogota')->format('Y-m-d H:i'))->toBe('2026-11-19 07:00');

    promoMinute($this, '2026-11-19 07:01:00');
    promoMinute($this, '2026-11-19 07:02:00');
    expect(promoStatuses($this, $first))->toBe(['sent' => 4])->and(busiestDay($this))->toBe(1)->and($first->refresh()->status)->toBe('sent');
});

it('lo que la noche dejó para mañana cuenta mañana: ese día no sale otra', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-17 18:59:50', 'America/Bogota'));
    $message = promo($this);
    expect(promoWork($this, $message, '2026-11-17 19:00:20')->status)->toBe('deferred');
    expect(promoWork($this, $message, '2026-11-18 07:00:30')->status)->toBe('sent');

    expect(promoCount($this, 'd', '20261117'))->toBe(0)->and(promoCount($this, 'd', '20261118'))->toBe(1)
        ->and(promoCount($this, 'w', '202647'))->toBe(1);   // en la misma semana no se cuenta dos veces
    $this->travelTo(CarbonImmutable::parse('2026-11-18 09:00:00', 'America/Bogota'));
    expect(promo($this))->toBeNull();
});

it('quien sale el mismo día en que se preparó gasta su cupo una sola vez', function () {
    $message = promo($this);
    expect(promoWork($this, $message, '2026-11-17 15:30:00')->status)->toBe('sent')->and($message->quota_at)->toBeNull()
        ->and(promoCount($this, 'd', '20261117'))->toBe(1)->and(promoCount($this, 'w', '202647'))->toBe(1)->and(promoCount($this, 'm', '202611'))->toBe(1);
});

it('al cambiar de semana y de mes el cupo se muda completo, y el semanal nuevo se respeta', function () {
    $this->ws->forceFill(['settings' => ['frequency' => ['marketing_per_week' => 1]] + (array) $this->ws->settings])->save();
    // Sábado 28 de noviembre a las 2:59 p. m.: la cola se demora y ese día ya cerró; el domingo no sale nada.
    $this->travelTo(CarbonImmutable::parse('2026-11-28 14:59:50', 'America/Bogota'));
    $message = promo($this);
    expect(promoWork($this, $message, '2026-11-28 15:00:20')->status)->toBe('deferred');
    expect(promoWork($this, $message, '2026-11-30 07:01:00')->status)->toBe('sent');
    expect(promoCount($this, 'w', '202648'))->toBe(0)->and(promoCount($this, 'w', '202649'))->toBe(1)->and(promoCount($this, 'm', '202611'))->toBe(1);

    // Una más esa semana ya no cabe, ni preparada hoy ni una que venía de la otra.
    $this->travelTo(CarbonImmutable::parse('2026-12-01 09:00:00', 'America/Bogota'));
    expect(promo($this))->toBeNull();
});

it('si la semana en que saldría ya está llena, espera a la siguiente en vez de perderse', function () {
    $this->ws->forceFill(['settings' => ['frequency' => ['marketing_per_week' => 1]] + (array) $this->ws->settings])->save();
    $this->travelTo(CarbonImmutable::parse('2026-11-21 14:59:50', 'America/Bogota'));   // sábado, semana 47
    $late = promo($this);
    expect(promoWork($this, $late, '2026-11-21 15:00:20')->status)->toBe('deferred');

    // Otra promoción le llega el lunes antes que la que esperaba.
    $this->travelTo(CarbonImmutable::parse('2026-11-23 07:00:00', 'America/Bogota'));
    expect(promoWork($this, promo($this), '2026-11-23 07:00:10')->status)->toBe('sent');
    promoWork($this, $late, '2026-11-23 07:01:00');
    expect($late->status)->toBe('deferred')->and($late->policy_reason)->toBe(PolicyDecision::FREQUENCY_DAY);
    promoWork($this, $late, '2026-11-24 07:01:00');
    expect($late->status)->toBe('deferred')->and($late->policy_reason)->toBe(PolicyDecision::FREQUENCY_WEEK)
        ->and(CarbonImmutable::instance($late->deferred_until)->setTimezone('America/Bogota')->format('Y-m-d H:i'))->toBe('2026-11-30 07:00');
    expect(promoWork($this, $late, '2026-11-30 07:01:00')->status)->toBe('sent')->and(busiestDay($this))->toBe(1);
});

it('«Un canal por semana» se revisa en la semana en que sale', function () {
    $this->ws->forceFill(['settings' => ['frequency' => ['one_channel_per_week' => true]] + (array) $this->ws->settings])->save();
    $this->travelTo(CarbonImmutable::parse('2026-11-21 14:59:50', 'America/Bogota'));
    $late = promo($this);
    promoWork($this, $late, '2026-11-21 15:00:20');
    // El lunes le llega un correo; el WhatsApp que esperaba ya no cabe en esa semana.
    $this->travelTo(CarbonImmutable::parse('2026-11-23 07:00:00', 'America/Bogota'));
    expect(promoWork($this, promo($this, channel: Channel::Email), '2026-11-23 07:00:10')->status)->toBe('sent');
    promoWork($this, $late, '2026-11-24 07:01:00');
    expect($late->status)->toBe('deferred')->and($late->policy_reason)->toBe(PolicyDecision::FREQUENCY_CHANNEL_WEEK);
});

it('si falla al salir otro día, vuelve el cupo de ese día y no el del día en que se preparó', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-17 18:59:50', 'America/Bogota'));
    $message = promo($this);
    promoWork($this, $message, '2026-11-17 19:00:20');
    $this->meta = Http::response(['error' => ['code' => 131026, 'message' => 'Message undeliverable']], 400);
    expect(promoWork($this, $message, '2026-11-18 07:00:30')->status)->toBe('failed')
        ->and(promoCount($this, 'd', '20261118'))->toBe(0)->and(promoCount($this, 'w', '202647'))->toBe(0);

    // Hoy no recibió nada: otra promoción sí le puede llegar.
    $this->meta = null;
    $this->travelTo(CarbonImmutable::parse('2026-11-18 09:00:00', 'America/Bogota'));
    expect(promoWork($this, promo($this), '2026-11-18 09:00:10')->status)->toBe('sent');
});

it('si Meta avisa después que no llegó, también vuelve el cupo del día en que salió', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-17 18:59:50', 'America/Bogota'));
    $message = promo($this);
    promoWork($this, $message, '2026-11-17 19:00:20');
    promoWork($this, $message, '2026-11-18 07:00:30');
    expect($message->status)->toBe('sent')->and(promoCount($this, 'd', '20261118'))->toBe(1);

    $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [['field' => 'messages', 'value' => [
        'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '1111'],
        'statuses' => [['id' => $message->provider_message_id, 'status' => 'failed', 'timestamp' => (string) now()->getTimestamp(), 'recipient_id' => '573001234567',
            'errors' => [['code' => 131026, 'title' => 'Message undeliverable']]]],
    ]]]]]]);
    $this->call('POST', '/webhooks/meta', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'meta-app-secret')], $body)->assertOk();
    expect($message->refresh()->status)->toBe('failed')->and(promoCount($this, 'd', '20261118'))->toBe(0);
});

it('dos procesos con el mismo mensaje no lo cuentan ni lo mandan dos veces', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-17 18:59:50', 'America/Bogota'));
    $message = promo($this);
    promoWork($this, $message, '2026-11-17 19:00:20');
    promoWork($this, $message, '2026-11-18 07:00:30');
    promoWork($this, $message, '2026-11-18 07:00:31');
    expect($message->status)->toBe('sent')->and(promoCount($this, 'd', '20261118'))->toBe(1)
        ->and(Http::recorded(fn ($r) => str_contains($r->url(), 'graph.test'))->count())->toBe(1);
});

it('lo que no es promoción sale el día que sea, sin mirar ni gastar el cupo', function () {
    promoWork($this, promo($this), '2026-11-17 10:00:10');
    Queue::fake([SendMessageJob::class]);
    $result = $this->inWs(fn () => app(MessageDispatcher::class)->dispatch(new OutboundMessage(
        $this->ws->id, $this->contact->id, Channel::WhatsApp, MessageKind::Transactional, 'flow', sourceId: 'fl_01', templateId: 'tpl_wa',
    )));
    $notice = $this->inWs(fn () => Message::query()->findOrFail($result->messageId));
    DB::table('messages')->where('id', $notice->id)->update(['queued_at' => now()->subDay()]);
    expect(promoWork($this, $notice, '2026-11-17 20:00:00')->status)->toBe('sent')->and(promoCount($this, 'd', '20261117'))->toBe(1);
});
