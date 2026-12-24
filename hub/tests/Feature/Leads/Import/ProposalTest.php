<?php

use App\Domain\Services\Leads\Import\Choices;
use App\Domain\Services\Leads\Import\Findings;
use App\Domain\Services\Leads\Import\Mapping;
use App\Domain\Services\Leads\Import\Proposal;
use App\Domain\Services\Leads\Import\StagePlan;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadPipeline;
use App\Domain\Services\Leads\Support\Pipelines;
use App\Domain\Workspaces\Enums\WorkspaceRole;

require_once __DIR__.'/../LeadsHelpers.php';
require_once __DIR__.'/ImportFiles.php';

/* Lo que la app propone para traer un embudo (0.92.0): las etapas, los responsables, los estados y los motivos. */

beforeEach(fn () => leadsSetUp($this));

/** @param  list<string>  $columns  @param  list<list<string>>  $rows */
function importFindings(array $columns, array $rows): Findings
{
    return Findings::in(array_map(fn (array $row) => array_filter($row, fn (string $cell) => $cell !== ''), $rows), Mapping::from($columns), '2026-12-24');
}

function proposed($test, Findings $found, ?Choices $choices = null): Choices
{
    return leadsRun($test, fn () => app(Proposal::class)->fill($test->ws, $found, $choices ?? new Choices([], [], null, 'COP', 'CO')));
}

function stagePlan($test, Choices $choices): StagePlan
{
    return leadsRun($test, fn () => StagePlan::build($choices, Proposal::pipelines($test->ws)));
}

it('cuenta las etapas de cada embudo y cuáles tienen ventas abiertas', function () {
    $found = importFindings(['pipeline', 'stage', 'status', 'owner', 'lost_reason', 'currency', 'created', 'value'], [
        ['Ventas', 'Cotizado', 'Abierto', 'Paola', '', 'COP', '02/11/2026', '1.250.000,00'],
        ['Ventas', ' COTIZADO ', 'Perdido', 'paola', 'Muy caro', 'COP', '24/12/2025', '900.000,50'],
        ['Obras', 'Contrato', 'Ganado', 'Carlos', '', 'USD', '05/11/2026', ''],
    ]);

    expect($found->stages)->toBe([['pipeline' => 'Ventas', 'name' => 'Cotizado', 'rows' => 2, 'open' => 1], ['pipeline' => 'Obras', 'name' => 'Contrato', 'rows' => 1, 'open' => 0]])
        ->and($found->open())->toHaveCount(1)->and($found->pipelines())->toBe(['Ventas', 'Obras'])
        ->and($found->owners)->toBe([['name' => 'Paola', 'rows' => 2], ['name' => 'Carlos', 'rows' => 1]])->and($found->reasons)->toBe([['name' => 'Muy caro', 'rows' => 1]])
        ->and([$found->order, $found->decimal])->toBe(['dmy', ',']);
});

it('ordena el embudo más grande primero y sus etapas de la que empieza a la que cierra', function () {
    $found = importFindings(['pipeline', 'stage'], array_map(fn (array $r) => $r, [
        ['Obras', 'Closed - lost'], ['Obras', 'Visita'], ['Ventas', 'Closed - won'], ['Ventas', 'Presupuesto enviado'], ['Ventas', 'A la espera'], ['Ventas', 'Contacto inicial'], ['Ventas', 'Leads entrantes'], ['Ventas', ''], ['Ventas', 'Valoración hecha'],
    ]));

    expect(array_map(fn (array $s) => $s['pipeline'].' · '.$s['name'], $found->stages))->toBe([
        'Ventas · ', 'Ventas · Leads entrantes', 'Ventas · Contacto inicial', 'Ventas · Valoración hecha', 'Ventas · Presupuesto enviado', 'Ventas · A la espera', 'Ventas · Closed - won', 'Obras · Visita', 'Obras · Closed - lost',
    ])->and($found->pipelines())->toBe(['Ventas', 'Obras']);
});

it('las etapas con las que suele nacer cada programa quedan en su orden, vengan como vengan', function (array $stages) {
    $found = importFindings(['stage'], array_map(fn (string $s) => [$s], array_reverse($stages)));

    expect(array_column($found->stages, 'name'))->toBe($stages);
})->with([
    'HubSpot' => [['Appointment Scheduled', 'Qualified To Buy', 'Presentation Scheduled', 'Decision Maker Bought-In', 'Contract Sent', 'Closed Won', 'Closed Lost']],
    'Pipedrive' => [['Qualified', 'Contact Made', 'Demo Scheduled', 'Proposal Made', 'Negotiations Started']],
    'Zoho' => [['Qualification', 'Needs Analysis', 'Value Proposition', 'Identify Decision Makers', 'Proposal/Price Quote', 'Negotiation/Review', 'Closed Won', 'Closed Lost']],
    'Kommo' => [['Incoming leads', 'Initial contact', 'Discussions', 'Decision making', 'Contract discussion', 'Closed - won', 'Closed - lost']],
    'Kommo en español' => [['Leads entrantes', 'Contacto inicial', 'Discusiones', 'Toma de decisiones', 'Discusión de contrato', 'Logrado con éxito', 'Venta Perdido']],
    'una hoja' => [['Preguntó', 'Contactado', 'En proceso', 'Cotizado', 'Por pagar', 'Lista de espera', 'Ganado', 'Perdido']],
]);

it('si las fechas se pueden leer de las dos formas, pregunta con un ejemplo', function () {
    $found = importFindings(['created', 'stage'], [['02/11/2026', 'Nuevo'], ['03/10/2026', 'Nuevo']]);

    expect($found->order)->toBeNull()->and($found->example)->toBe('02/11/2026')->and(proposed($this, $found)->order)->toBeNull();
});

it('empareja las etapas por su nombre o por lo que dicen, y propone crear las demás', function () {
    $main = leadsRun($this, fn () => Pipelines::default($this->ws->id));
    $keys = collect($main->stages)->pluck('key', 'label');
    $found = importFindings(['stage'], array_map(fn (string $s) => [$s], ['nuevo', 'Contact made', 'Price Quote', 'Prueba de manejo', 'Logrado con éxito', 'Venta Perdido', '']));
    $choices = proposed($this, $found);

    expect(array_column($choices->stages, 'to', 'name'))->toBe([
        '' => $keys['Nuevo'], 'nuevo' => $keys['Nuevo'], 'Contact made' => 'contacted', 'Price Quote' => 'proposal', 'Prueba de manejo' => Choices::CREATE, 'Logrado con éxito' => 'won', 'Venta Perdido' => 'lost',
    ])->and($choices->pipelines)->toBe([['name' => '', 'to' => $main->publicId()]]);

    $plan = stagePlan($this, $choices);
    expect($plan->pipeline(''))->toBe($main->id)->and($plan->stage('', 'PRUEBA DE MANEJO'))->toBe('prueba_de_manejo')->and($plan->kind($main->id, 'prueba_de_manejo'))->toBe('open')
        ->and($plan->targets[$main->id]['created'])->toBe(['prueba_de_manejo'])->and($plan->full)->toBe([]);
    // La nueva va después de las abiertas y antes de ganado y perdido.
    $labels = array_column($plan->targets[$main->id]['stages'], 'label');
    expect(array_search('Prueba de manejo', $labels, true))->toBe(count($labels) - 3);
});

it('con varios embudos, propone el que se llama igual y crea los demás con sus etapas en orden', function () {
    $here = leadsRun($this, fn () => LeadPipeline::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Obras', 'is_default' => false, 'stages' => [
        ['key' => 'a', 'label' => 'Visita', 'kind' => 'open'], ['key' => 'won', 'label' => 'Ganado', 'kind' => 'won'], ['key' => 'lost', 'label' => 'Perdido', 'kind' => 'lost'],
    ]]));
    $found = importFindings(['pipeline', 'stage'], [['OBRAS', 'visita'], ['Cursos', 'Negociación'], ['Cursos', 'Interesado'], ['Cursos', 'Propuesta enviada'], ['Cursos', 'Valoración hecha'], ['Cursos', 'Ganado'], ['Cursos', '24 horas']]);
    $choices = proposed($this, $found);

    expect($choices->pipelines)->toBe([['name' => 'Cursos', 'to' => Choices::NEW], ['name' => 'OBRAS', 'to' => $here->publicId()]])
        ->and(array_column($choices->stages, 'to', 'name'))->toBe(['Interesado' => Choices::CREATE, 'Valoración hecha' => Choices::CREATE, 'Propuesta enviada' => Choices::CREATE, 'Negociación' => Choices::CREATE, '24 horas' => Choices::CREATE, 'Ganado' => 'won', 'visita' => 'a']);
    $plan = stagePlan($this, $choices);
    expect($plan->targets[$plan->pipeline('cursos')]['stages'])->toBe([
        ['key' => 'interesado', 'label' => 'Interesado', 'kind' => 'open'], ['key' => 'valoracion_hecha', 'label' => 'Valoración hecha', 'kind' => 'open'], ['key' => 'propuesta_enviada', 'label' => 'Propuesta enviada', 'kind' => 'open'], ['key' => 'negociacion', 'label' => 'Negociación', 'kind' => 'open'],
        ['key' => 'e_24_horas', 'label' => '24 horas', 'kind' => 'open'], ['key' => 'won', 'label' => 'Ganado', 'kind' => 'won'], ['key' => 'lost', 'label' => 'Perdido', 'kind' => 'lost'],
    ])->and($plan->targets[$plan->pipeline('cursos')]['id'])->toBeNull();
});

it('no propone más etapas de las que caben y dice en cuál embudo no caben', function () {
    $main = leadsRun($this, fn () => Pipelines::default($this->ws->id));
    $names = array_map(fn (int $i) => "Paso {$i}", range(1, 12));
    $choices = proposed($this, importFindings(['stage'], array_map(fn (string $s) => [$s], $names)));
    $room = 12 - count($main->stages);

    expect(array_count_values(array_column($choices->stages, 'to'))[Choices::CREATE])->toBe($room)->and(stagePlan($this, $choices)->full)->toBe([]);
    $choices->stages = array_map(fn (array $s) => ['to' => Choices::CREATE] + $s, $choices->stages);
    expect(stagePlan($this, $choices)->full)->toBe([$main->name]);
});

it('lo que la persona eligió se queda, salvo que esa etapa ya no exista', function () {
    $found = importFindings(['stage'], [['Cotizado'], ['Revisión']]);
    $choices = proposed($this, $found);
    $choices->stages = [['pipeline' => '', 'name' => 'Cotizado', 'to' => 'contacted'], ['pipeline' => '', 'name' => 'Revisión', 'to' => 'ya_no_esta']];

    expect(array_column(proposed($this, $found, $choices)->stages, 'to', 'name'))->toBe(['Cotizado' => 'contacted', 'Revisión' => Choices::CREATE]);
});

it('reconoce a los responsables por su correo, su nombre o su primer nombre, y deja sin nadie al que no está', function () {
    $paola = $this->addMember($this->ws, WorkspaceRole::Marketing);
    $paola->forceFill(['name' => 'Paola Mejía', 'email' => 'paola@negocio.co'])->save();
    foreach (['Carlos Peña', 'Carlos Ríos'] as $name) {
        $this->addMember($this->ws, WorkspaceRole::Marketing)->forceFill(['name' => $name])->save();
    }
    $reader = $this->addMember($this->ws, WorkspaceRole::Viewer);
    $reader->forceFill(['name' => 'Rosa Gil'])->save();
    $owners = array_column(proposed($this, importFindings(['owner'], [['Paola'], ['PAOLA MEJIA'], ['paola@negocio.co'], ['Paola Andrea Mejía'], ['Carlos'], ['Rosa Gil'], ['Marta León']]))->owners, 'to', 'name');

    expect($owners)->toBe(['Paola' => $paola->id, 'PAOLA MEJIA' => $paola->id, 'paola@negocio.co' => $paola->id, 'Paola Andrea Mejía' => $paola->id, 'Carlos' => null, 'Rosa Gil' => null, 'Marta León' => null]);
});

it('entiende los estados y usa el motivo que ya existe aquí', function () {
    leadsRun($this, function () {
        $lead = new Lead(['workspace_id' => $this->ws->id, 'contact_id' => leadsContact($this)->id, 'pipeline_id' => Pipelines::default($this->ws->id)->id, 'stage' => 'lost', 'origin' => 'manual', 'lost_reason' => 'Muy caro']);
        $lead->forceFill(['lost_at' => now()])->save();
    });
    $choices = proposed($this, importFindings(['status', 'lost_reason'], [['Open', ''], ['won', ''], ['Perdido', 'MUY CARO'], ['Deleted', ''], ['En pausa', 'Se mudó']]));

    expect(array_column($choices->statuses, 'to', 'name'))->toBe(['Open' => 'open', 'won' => 'won', 'Perdido' => 'lost', 'Deleted' => Choices::SKIP, 'En pausa' => 'open'])
        ->and($choices->reasons)->toBe([['name' => 'MUY CARO', 'to' => 'Muy caro'], ['name' => 'Se mudó', 'to' => null]]);
});
