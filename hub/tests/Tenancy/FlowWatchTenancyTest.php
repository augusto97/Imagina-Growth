<?php

use App\Domain\Flows\Actions\ChangeFlowStatus;
use App\Domain\Flows\Actions\PublishFlow;
use App\Domain\Flows\Actions\SaveFlow;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Flows\Watches\WatchedMoments;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Tests\Feature\Flows\Support\WaitingThings;

/*
 * «Cuando algo no pasa» (0.93.0) entre espacios de trabajo: la automatización de A solo mira lo que espera en A, y no puede elegir
 * un canal, un equipo, un servicio o una etapa de B. Prefijo: «fwt».
 */

/** @return array{things: array<string, string>, channel: string, team: string, service: string, stage: string} */
function fwtBusiness($test, Workspace $ws): array
{
    [$site] = $test->connectedSite($ws);

    return app(CurrentWorkspace::class)->run($ws, fn () => WaitingThings::in($ws, $site));
}

/** @return list<array{0: string, 1: int, 2: string}> cada momento con un tiempo que lo de `WaitingThings` ya cumplió */
function fwtMoments(): array
{
    return [
        ['chat_unanswered', 30, 'minutes'], ['customer_silent', 2, 'hours'], ['chat_pending', 2, 'hours'], ['appointment_unconfirmed', 24, 'hours'], ['lead_in_stage', 3, 'days'], ['payment_link_unpaid', 2, 'days'],
        ['quote_unanswered', 2, 'days'], ['case_due_soon', 1, 'days'], ['order_not_shipped', 2, 'days'], ['subscription_renews', 5, 'days'],
    ];
}

/** @return array<string, mixed> */
function fwtTrigger(string $moment, int $value, string $unit, array $settings = []): array
{
    return ['type' => 'watch', 'moment' => $moment, 'for' => ['value' => $value, 'unit' => $unit], 'business_hours' => false, 'settings' => $settings];
}

beforeEach(fn () => $this->travelTo(CarbonImmutable::parse('2026-11-18 10:00:00', 'America/Bogota')));

it('la automatización de A solo mete lo que espera en A', function (string $moment, int $value, string $unit) {
    $a = $this->workspaceFor($this->userWith2fa());
    $b = $this->workspaceFor($this->userWith2fa(), 'Otro negocio');
    [$inA, $inB] = [fwtBusiness($this, $a)['things'], fwtBusiness($this, $b)['things']];
    $graph = ['nodes' => [['id' => 'trigger', 'type' => 'trigger', 'config' => []], ['id' => 'w', 'type' => 'wait', 'config' => ['mode' => 'duration', 'duration' => ['value' => 9, 'unit' => 'days']]]],
        'edges' => [['from' => 'trigger', 'to' => 'w']]];
    app(CurrentWorkspace::class)->run($a, function () use ($moment, $value, $unit, $graph) {
        $flow = app(SaveFlow::class)->handle(null, ['name' => 'De A', 'trigger' => fwtTrigger($moment, $value, $unit), 'graph' => $graph])['flow'];
        app(PublishFlow::class)->handle($flow);
        app(ChangeFlowStatus::class)->handle($flow->refresh(), Flow::ACTIVE, onlyNew: false);
    });

    $this->artisan('igr:flows:watch')->assertSuccessful();

    $run = FlowRun::withoutWorkspaceScope()->sole();
    expect($run->workspace_id)->toBe($a->id)->and($run->context['watch']['thing'])->toBe($inA[$moment])->not->toBe($inB[$moment]);
})->with(fwtMoments());

it('ningún momento se queda sin esta prueba', function () {
    $tested = array_keys(fwtBusiness($this, $this->workspaceFor($this->userWith2fa()))['things']);

    expect(array_keys(app(WatchedMoments::class)->all()))->toEqualCanonicalizing($tested);
});

it('A no elige un canal, un equipo, un servicio ni una etapa de B, y cuenta solo lo suyo', function () {
    $owner = $this->userWith2fa();
    $a = $this->workspaceFor($owner);
    $b = $this->workspaceFor($this->userWith2fa(), 'Otro negocio');
    fwtBusiness($this, $a);
    $theirs = fwtBusiness($this, $b);
    $api = "/api/w/{$a->publicId()}/flows";
    $this->actingAs($owner);
    $path = $api.'/'.$this->postJson($api, ['name' => 'De A'])->assertCreated()->json('id');

    $this->patchJson($path, ['trigger' => fwtTrigger('chat_unanswered', 30, 'minutes', ['channels' => [$theirs['channel']], 'teams' => [$theirs['team']]])])
        ->assertUnprocessable()->assertJsonValidationErrors(['trigger.settings.channels', 'trigger.settings.teams']);
    $this->patchJson($path, ['trigger' => fwtTrigger('appointment_unconfirmed', 24, 'hours', ['services' => [$theirs['service']]])])
        ->assertUnprocessable()->assertJsonValidationErrors('trigger.settings.services');
    $this->patchJson($path, ['trigger' => fwtTrigger('lead_in_stage', 3, 'days', ['stages' => [$theirs['stage']]])])->assertUnprocessable()->assertJsonValidationErrors('trigger.settings.stages');
    $this->patchJson($path, ['trigger' => fwtTrigger('chat_unanswered', 30, 'minutes')])->assertOk();
    expect($this->getJson($path.'/entry')->assertOk()->json('watch.already'))->toBe(1);
    // La lista de los que ya están así (0.93.0): solo el suyo, y la automatización de otro negocio no existe.
    expect($this->getJson($path.'/already')->assertOk()->json('meta.total'))->toBe(1);
    $other = app(CurrentWorkspace::class)->run($b, fn () => app(SaveFlow::class)->handle(null, ['name' => 'De B', 'trigger' => fwtTrigger('chat_unanswered', 30, 'minutes'), 'graph' => SaveFlow::emptyGraph()])['flow']);
    $this->getJson("{$api}/{$other->publicId()}/already")->assertNotFound();
});

it('lo que ya está así, en cada momento, es solo de A', function (string $moment, int $value, string $unit) {
    $a = $this->workspaceFor($owner = $this->userWith2fa());
    fwtBusiness($this, $a);
    fwtBusiness($this, $this->workspaceFor($this->userWith2fa(), 'Otro negocio'));
    $api = "/api/w/{$a->publicId()}/flows";
    $this->actingAs($owner);
    $path = $api.'/'.$this->postJson($api, ['name' => 'De A'])->assertCreated()->json('id');
    $this->patchJson($path, ['trigger' => fwtTrigger($moment, $value, $unit)])->assertOk();

    $list = $this->getJson($path.'/already')->assertOk()->json();

    expect($list['meta']['total'])->toBe(1)->and($list['data'])->toHaveCount(1)->and($list['data'][0]['path'])->not->toBeNull()->and($list['data'][0]['contact']['id'])->toStartWith('ct_');
})->with(fwtMoments());
