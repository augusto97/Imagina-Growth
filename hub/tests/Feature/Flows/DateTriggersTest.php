<?php

use App\Domain\Flows\Actions\ChangeFlowStatus;
use App\Domain\Flows\Actions\PublishFlow;
use App\Domain\Flows\Actions\SaveFlow;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\Feature\Flows\Support\FlowFixtures;

/*
 * Las automatizaciones por fecha y por umbral (`igr:flows:date-triggers`, cada hora): el día es el del negocio, no el de
 * Londres, y una que falla no deja sin correr a las de los demás (0.84.0).
 */

uses(FlowFixtures::class);

beforeEach(function () {
    $this->flowWorld();
    FakeMessageDispatcher::install();
});

/** Una automatización activa por fecha, con una sola espera (basta para saber quién entró). */
function dateTriggerFlow(Workspace $ws, array $trigger): Flow
{
    return app(CurrentWorkspace::class)->run($ws, function () use ($trigger) {
        $flow = app(SaveFlow::class)->handle(null, ['name' => 'Por fecha', 'trigger' => $trigger, 'reentry_policy' => ['mode' => 'always'], 'graph' => [
            'nodes' => [['id' => 'trigger', 'type' => 'trigger', 'config' => []], ['id' => 'w', 'type' => 'wait', 'config' => ['duration' => ['value' => 30, 'unit' => 'days']]]],
            'edges' => [['from' => 'trigger', 'to' => 'w']],
        ]])['flow'];
        app(PublishFlow::class)->handle($flow);
        app(ChangeFlowStatus::class)->handle($flow->refresh(), Flow::ACTIVE);

        return $flow->refresh();
    });
}

/** Corre la tarea a esa hora de Bogotá y devuelve los contactos que han entrado a la automatización. */
function dateTriggerRun($test, Flow $flow, string $bogota): array
{
    $test->artisan('igr:flows:date-triggers', ['--now' => CarbonImmutable::parse($bogota, 'America/Bogota')->toIso8601String()])->assertSuccessful();

    return FlowRun::withoutWorkspaceScope()->where('flow_id', $flow->id)->orderBy('contact_id')->pluck('contact_id')->all();
}

/** Guarda una fecha del contacto como llega de la tienda: la hora de Bogotá, en UTC. */
function dateTriggerContact($test, array $dates): void
{
    DB::table('contacts')->where('id', $test->contact->id)
        ->update(array_map(fn ($v) => is_string($v) ? CarbonImmutable::parse($v, 'America/Bogota')->utc()->toDateTimeString() : $v, $dates));
}

it('«Segunda compra» cuenta los días del negocio: quien compró a las 8:30 p. m. no recibe el mensaje un día después', function () {
    $flow = dateTriggerFlow($this->ws, ['type' => 'date', 'attribute' => 'second_purchase_due', 'offset_days' => 0, 'hour' => 9]);
    dateTriggerContact($this, ['orders_count' => 1, 'first_order_at' => '2026-10-03 20:30']);

    expect(dateTriggerRun($this, $flow, '2026-11-16 10:05'))->toBe([])
        ->and(dateTriggerRun($this, $flow, '2026-11-17 10:05'))->toBe([$this->contact->id])
        ->and(dateTriggerRun($this, $flow, '2026-11-18 10:05'))->toBe([$this->contact->id]);
    expect(FlowRun::withoutWorkspaceScope()->where('flow_id', $flow->id)->count())->toBe(1);
});

it('«Aniversario» va el día del negocio en que compró por primera vez, también de noche', function () {
    $flow = dateTriggerFlow($this->ws, ['type' => 'date', 'attribute' => 'first_order_anniversary', 'offset_days' => 0, 'hour' => 9]);
    dateTriggerContact($this, ['first_order_at' => '2023-11-17 21:00']);

    expect(dateTriggerRun($this, $flow, '2026-11-16 10:05'))->toBe([])
        ->and(dateTriggerRun($this, $flow, '2026-11-17 10:05'))->toBe([$this->contact->id])
        ->and(dateTriggerRun($this, $flow, '2026-11-18 10:05'))->toBe([$this->contact->id]);
    expect(FlowRun::withoutWorkspaceScope()->where('flow_id', $flow->id)->count())->toBe(1);
});

it('el aniversario de quien compró un 29 de febrero se celebra el 28 en los años que no lo tienen, y una sola vez', function () {
    $flow = dateTriggerFlow($this->ws, ['type' => 'date', 'attribute' => 'first_order_anniversary', 'offset_days' => 0, 'hour' => 9]);
    dateTriggerContact($this, ['first_order_at' => '2024-02-29 22:15']);
    $count = fn () => FlowRun::withoutWorkspaceScope()->where('flow_id', $flow->id)->count();

    dateTriggerRun($this, $flow, '2027-02-27 10:05');
    expect($count())->toBe(0);
    dateTriggerRun($this, $flow, '2027-02-28 10:05');
    expect($count())->toBe(1);
    dateTriggerRun($this, $flow, '2027-03-01 10:05');
    expect($count())->toBe(1);
    // Termina ese recorrido: nadie va dos veces a la vez por la misma automatización.
    DB::table('flow_runs')->where('flow_id', $flow->id)->update(['status' => 'completed', 'ended_at' => now()]);
    // En bisiesto, su día es el 29: ni el 28 ni los dos.
    dateTriggerRun($this, $flow, '2028-02-28 10:05');
    expect($count())->toBe(1);
    dateTriggerRun($this, $flow, '2028-02-29 10:05');
    expect($count())->toBe(2);
});

it('quien compró por primera vez hoy no cumple aniversario', function () {
    $flow = dateTriggerFlow($this->ws, ['type' => 'date', 'attribute' => 'first_order_anniversary', 'offset_days' => 0, 'hour' => 9]);
    dateTriggerContact($this, ['first_order_at' => '2026-11-17 08:00']);

    expect(dateTriggerRun($this, $flow, '2026-11-17 10:05'))->toBe([]);
});

it('«Próxima compra» también usa el día del negocio, con los días de antelación', function () {
    $flow = dateTriggerFlow($this->ws, ['type' => 'date', 'attribute' => 'expected_next_order_at', 'offset_days' => -5, 'hour' => 10]);
    dateTriggerContact($this, ['expected_next_order_at' => '2026-11-22 19:40']);

    expect(dateTriggerRun($this, $flow, '2026-11-16 10:05'))->toBe([])
        ->and(dateTriggerRun($this, $flow, '2026-11-17 10:05'))->toBe([$this->contact->id]);
});

it('una automatización que falla no deja sin correr a las de los demás negocios, y queda anotada sin datos personales', function () {
    $broken = dateTriggerFlow($this->ws, ['type' => 'date', 'attribute' => 'birthday', 'offset_days' => 0, 'hour' => 9]);
    $other = $this->workspaceFor($this->userWith2fa());
    $other->forceFill(['country' => 'CO', 'timezone' => 'America/Bogota'])->save();
    $contact = app(CurrentWorkspace::class)->run($other, function () use ($other) {
        DB::table('contacts')->insert(['id' => $id = strtoupper((string) Str::ulid()), 'workspace_id' => $other->id, 'birthday' => '1990-11-17', 'country' => 'CO', 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    });
    $flow = dateTriggerFlow($other, ['type' => 'date', 'attribute' => 'birthday', 'offset_days' => 0, 'hour' => 9]);
    // Una zona horaria que no existe hace fallar a la primera (y va antes: se creó primero).
    DB::table('workspaces')->where('id', $this->ws->id)->update(['timezone' => 'Marte/Olimpo']);
    Log::spy();

    expect(dateTriggerRun($this, $flow, '2026-11-17 10:05'))->toBe([$contact]);
    Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context = []) => $message === 'igr.task.item_failed'
        && $context['task'] === 'flows.date_triggers' && $context['flow'] === $broken->id && $context['workspace'] === $this->ws->id
        && ! str_contains(json_encode($context), 'Ana'))->once();
});
