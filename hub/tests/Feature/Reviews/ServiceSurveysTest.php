<?php

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Reviews\Support\ReviewToken;
use App\Domain\Services\Leads\Actions\ChangeLeadStage;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Support\Pipelines;
use App\Domain\Surveys\Actions\NpsSurvey;
use App\Domain\Surveys\Models\SurveyRequest;
use App\Domain\Surveys\Models\SurveyResponse;
use App\Domain\Workspaces\Support\NavTools;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;

require_once __DIR__.'/../Bookings/BookingFixtures.php';

/*
 * La encuesta de un negocio de servicios (0.78.0): sin pedidos, sale después de una cita cumplida o de ganar un lead.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner, 'Clínica Sonrisa');
    $this->ws->forceFill(['vertical' => 'health'])->save();
    $this->fake = FakeMessageDispatcher::install();
    $this->in = fn (Closure $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->api = "/api/w/{$this->ws->publicId()}";
    $this->contact = bookingContact($this->ws);
    $this->survey = fn (string $after, int $days = 0) => $this->actingAs($this->owner)->putJson($this->api.'/reviews/surveys/nps', [
        'status' => 'active', 'question' => '¿Nos recomendarías?', 'comment_label' => '¿Por qué?', 'thanks' => '¡Gracias!',
        'after' => $after, 'days' => $days, 'channels' => ['email'], 'alert_threshold' => 6, 'alert_emails' => [],
    ])->assertOk()->assertJsonPath('after', $after);
    $this->service = fn () => $this->svc ??= bookingService($this->ws, ['name' => 'Limpieza dental']);
    $this->visit = fn () => ($this->in)(fn () => Appointment::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'service_id' => ($this->service)()->id,
        'starts_at' => now()->subHours(2), 'ends_at' => now()->subHour(), 'status' => 'confirmed', 'channel' => 'manual']));
    $this->mark = function (Appointment $a, string $action) {
        $this->actingAs($this->owner)->postJson($this->api.'/bookings/appointments/'.$a->publicId().'/'.$action)->assertOk();
        $this->runWorker();
    };
    $this->tick = fn (string $in = '+1 minute') => $this->artisan('igr:reviews:send', ['--at' => CarbonImmutable::now()->modify($in)->toIso8601String()])->assertSuccessful();
    $this->requests = fn () => ($this->in)(fn () => SurveyRequest::query()->orderBy('created_at')->get());
});

it('sale después de una cita cumplida, y la respuesta y el aviso dicen de qué servicio fue', function () {
    ($this->survey)('appointment');
    $visit = ($this->visit)();
    ($this->mark)($visit, 'complete');
    ($this->tick)();
    $req = ($this->requests)()->sole();
    expect($req->status)->toBe('sent')->and($req->appointment_id)->toBe($visit->id)->and($req->order_id)->toBeNull()
        ->and($this->fake->dispatched)->toHaveCount(1)->and($this->fake->dispatched[0]->context['cita']['servicio'])->toBe('Limpieza dental');

    $path = '/r/nps/'.ReviewToken::forSurvey($req);
    $this->post($path, ['score' => 3, 'comment' => 'Me hicieron esperar.'])->assertOk();
    $this->post($path, ['score' => 5])->assertOk();
    $this->post($path, ['score' => 4])->assertOk();
    expect(($this->in)(fn () => SurveyResponse::query()->sole()->score))->toBe(4); // corregir la nota no crea otra respuesta
    $alert = collect($this->fake->dispatched)->first(fn ($m) => $m->to === $this->owner->email);
    expect($alert->context['aviso']['resumen'])->toContain('por el servicio «Limpieza dental»');
    $this->actingAs($this->owner)->getJson($this->api.'/reviews/surveys/nps/report')->assertOk()
        ->assertJsonPath('responses', 1)->assertJsonPath('recent.0.service', 'Limpieza dental')->assertJsonPath('recent.0.order', null);

    // Quien vuelve a los pocos días no recibe la misma pregunta en cada cita.
    ($this->mark)(($this->visit)(), 'complete');
    expect(($this->requests)())->toHaveCount(1);
    $this->travel(31)->days();
    ($this->mark)(($this->visit)(), 'complete');
    expect(($this->requests)())->toHaveCount(2);
});

it('si la cita se corrige a «no asistió» antes de que salga, no se le pregunta', function () {
    ($this->survey)('appointment', 2);
    $visit = ($this->visit)();
    ($this->mark)($visit, 'complete');
    ($this->mark)($visit, 'no-show');
    ($this->tick)('+3 days');
    expect(($this->requests)()->sole())->status->toBe('skipped')->skip_reason->toBe('appointment_not_completed')
        ->and($this->fake->dispatched)->toBe([]);
});

it('sale después de ganar un lead, no por una cita, y no si se reabre', function () {
    ($this->survey)('lead_won');
    ($this->mark)(($this->visit)(), 'complete');
    expect(($this->requests)())->toHaveCount(0);

    $won = function (string $service) {
        $lead = ($this->in)(function () use ($service) {
            $pipeline = Pipelines::default($this->ws->id);
            $lead = Lead::query()->create(['workspace_id' => $this->ws->id, 'pipeline_id' => $pipeline->id, 'contact_id' => bookingContact($this->ws, ['email' => $service.'@example.com', 'phone' => null])->id,
                'stage' => Pipelines::firstOpen($pipeline), 'stage_changed_at' => now(), 'service' => $service, 'source' => ['channel' => 'manual']]);
            app(ChangeLeadStage::class)->handle($this->ws, $lead, Pipelines::firstOfKind($pipeline, 'won'));

            return $lead->refresh();
        });
        $this->runWorker();

        return $lead;
    };
    $first = $won('pintura');
    ($this->tick)();
    expect(($this->requests)()->sole())->status->toBe('sent')->lead_id->toBe($first->id)
        ->and($this->fake->dispatched[0]->context['lead']['servicio'])->toBe('pintura');

    $second = $won('techos');
    ($this->in)(fn () => $second->forceFill(['won_at' => null])->save());
    ($this->tick)();
    expect(($this->requests)()->firstWhere('lead_id', $second->id)->skip_reason)->toBe('lead_not_won');
});

it('un negocio sin tienda empieza con la cita o el lead, y la encuesta activa sale en su menú', function () {
    $this->actingAs($this->owner)->getJson($this->api.'/reviews/surveys/nps')->assertOk()->assertJsonPath('after', 'lead_won');
    ($this->service)();
    $this->actingAs($this->owner)->getJson($this->api.'/reviews/surveys/csat')->assertOk()->assertJsonPath('after', 'appointment')->assertJsonPath('days', 1)
        ->assertJsonPath('question', '¿Qué tan satisfecho quedaste con nuestro servicio?');
    $tools = fn () => NavTools::inUse(collect([$this->ws->fresh()]))[$this->ws->id];
    expect($tools())->not->toContain('reviews');
    ($this->survey)('appointment');
    expect($tools())->toContain('reviews');

    $store = $this->workspaceFor($this->owner);
    $store->forceFill(['vertical' => 'store'])->save();
    app(CurrentWorkspace::class)->run($store, fn () => expect(NpsSurvey::trigger(app(NpsSurvey::class)->for($store, 'nps'))['after'])->toBe('completed'));
});
