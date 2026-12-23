<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Flows\Actions\ChangeFlowStatus;
use App\Domain\Flows\Actions\PublishFlow;
use App\Domain\Flows\Actions\SaveFlow;
use App\Domain\Flows\Models\Flow;
use App\Domain\Segments\Models\Segment;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Flows\Support\FlowFixtures;

uses(FlowFixtures::class);

/*
 * Cambiar las condiciones de un grupo que arranca una automatización (0.84.0, K27): quienes entran por ese cambio no la
 * arrancan, salvo que la persona lo pida al guardar. Antes, pasar de una ciudad a dos metía a 60 personas en ese momento y
 * les empezaban a salir mensajes sin avisar.
 */

beforeEach(function () {
    $this->flowWorld();
    $this->api = "/api/w/{$this->ws->publicId()}/segments";
    widenIn($this, function () {
        foreach (range(1, 12) as $i) {
            $mail = "persona{$i}@ejemplo.com";
            Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'P'.$i, 'email' => $mail, 'email_bidx' => BlindIndex::email($this->ws->id, $mail),
                'city' => $i <= 2 ? 'Manizales' : 'Pereira', 'country' => 'CO', 'lifecycle_stage' => 'customer']);
        }
    });
    $this->group = $this->actingAs($this->owner)->postJson($this->api, ['name' => 'De mi ciudad', 'definition' => widenCity('Manizales')])->assertCreated()->json('id');
});

function widenIn($test, Closure $fn): mixed
{
    return app(CurrentWorkspace::class)->run($test->ws, $fn);
}

function widenCity(string ...$cities): array
{
    return ['op' => 'and', 'conditions' => [['type' => 'attribute', 'field' => 'city', 'operator' => 'in', 'value' => $cities]]];
}

function widenFlow($test, string $group, string $name = 'Bienvenida del grupo', string $on = 'entered'): Flow
{
    return widenIn($test, function () use ($group, $name, $on) {
        $flow = app(SaveFlow::class)->handle(null, ['name' => $name, 'trigger' => ['type' => 'segment', 'segment_id' => $group, 'on' => $on], 'reentry_policy' => ['mode' => 'always'], 'graph' => ['nodes' => [
            ['id' => 'trigger', 'type' => 'trigger', 'config' => []], ['id' => 'w', 'type' => 'wait', 'config' => ['mode' => 'duration', 'duration' => ['value' => 2, 'unit' => 'hours']]], ['id' => 'fin', 'type' => 'exit', 'config' => []]],
            'edges' => [['from' => 'trigger', 'to' => 'w'], ['from' => 'w', 'to' => 'fin']]]])['flow'];
        app(PublishFlow::class)->handle($flow);
        app(ChangeFlowStatus::class)->handle($flow->refresh(), Flow::ACTIVE);

        return $flow->refresh();
    });
}

function widenSave($test, array $data): TestResponse
{
    return $test->actingAs($test->owner)->patchJson("{$test->api}/{$test->group}", $data)->assertOk();
}

/** @return array{int, int} personas del grupo y las que entraron a una automatización */
function widenState($test, ?string $group = null): array
{
    return [widenIn($test, fn () => Segment::findByPublicId($group ?? $test->group)->member_count), DB::table('flow_runs')->where('workspace_id', $test->ws->id)->count()];
}

it('ampliar el grupo no arranca la automatización de quienes ahora cumplen', function () {
    widenFlow($this, $this->group);
    expect(widenState($this))->toBe([2, 0]);

    widenSave($this, ['definition' => widenCity('Manizales', 'Pereira')]);
    expect(widenState($this))->toBe([12, 0]);

    // Quien entra después sí la arranca.
    widenIn($this, fn () => $this->contact->forceFill(['city' => 'Pereira'])->save());
    $this->artisan('igr:segments:recompute', ['--workspace' => [$this->ws->publicId()], '--sync' => true])->assertSuccessful();
    expect(widenState($this))->toBe([13, 1]);
});

it('si lo pide al guardar, sí entran los que ahora cumplen', function () {
    widenFlow($this, $this->group);
    widenSave($this, ['definition' => widenCity('Manizales', 'Pereira'), 'enter_now' => true]);
    expect(widenState($this))->toBe([12, 10]);
});

it('antes de guardar dice cuántos entran o salen y qué automatización arranca', function () {
    $flow = widenFlow($this, $this->group);
    $ask = fn (array $definition) => $this->actingAs($this->owner)->postJson("{$this->api}/{$this->group}/changes", ['definition' => $definition]);

    $ask(widenCity('Manizales', 'Pereira'))->assertOk()->assertExactJson(['entering' => 10, 'leaving' => 0, 'flows' => [['id' => $flow->publicId(), 'name' => 'Bienvenida del grupo', 'on' => 'entered']]]);
    // Nada se guardó por preguntar.
    expect(widenState($this))->toBe([2, 0]);
    $ask(widenCity('Pereira'))->assertOk()->assertJsonPath('entering', 10)->assertJsonPath('leaving', 2);
    $ask(['op' => 'and', 'conditions' => [['type' => 'inventada']]])->assertStatus(422);

    // Pausada no arranca con nadie: no hay nada que preguntar.
    widenIn($this, fn () => $flow->forceFill(['status' => 'paused'])->save());
    $ask(widenCity('Manizales', 'Pereira'))->assertOk()->assertExactJson(['entering' => 0, 'leaving' => 0, 'flows' => []]);
});

it('un grupo que depende de este queda al día, sin arrancar su automatización', function () {
    $other = $this->actingAs($this->owner)->postJson($this->api, ['name' => 'Los de mi ciudad con correo', 'definition' => ['op' => 'and', 'conditions' => [['type' => 'segment', 'segment_id' => $this->group, 'operator' => 'in']]]])
        ->assertCreated()->json('id');
    widenFlow($this, $other, 'Del otro grupo');
    expect(widenState($this, $other))->toBe([2, 0]);

    widenSave($this, ['definition' => widenCity('Manizales', 'Pereira'), 'enter_now' => true]);
    expect(widenState($this, $other))->toBe([12, 0]);
    $this->artisan('igr:segments:recompute', ['--workspace' => [$this->ws->publicId()], '--sync' => true])->assertSuccessful();
    expect(widenState($this, $other))->toBe([12, 0]);
});

it('cambiar solo el nombre no vuelve a calcular nada', function () {
    widenIn($this, fn () => Segment::findByPublicId($this->group)->forceFill(['last_computed_at' => '2026-01-01 00:00:00'])->save());
    widenSave($this, ['name' => 'Otro nombre', 'definition' => widenCity('Manizales')]);
    expect(widenIn($this, fn () => Segment::findByPublicId($this->group)->last_computed_at->toDateString()))->toBe('2026-01-01');
});

it('solo quien maneja los grupos puede preguntarlo', function () {
    $analyst = $this->addMember($this->ws, WorkspaceRole::Viewer, twoFactor: true);
    $this->actingAs($analyst)->postJson("{$this->api}/{$this->group}/changes", ['definition' => widenCity('Pereira')])->assertForbidden();
});
