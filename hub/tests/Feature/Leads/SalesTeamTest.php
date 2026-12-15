<?php

require_once __DIR__.'/LeadsHelpers.php';

use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadTask;
use App\Domain\Services\Leads\Queries\SalesTeamReport;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use Carbon\CarbonImmutable;

/*
 * Equipo de ventas (0.54.0, modulos.md M18): el informe por asesor de Leads → Equipo y «Tu ritmo» de Hoy.
 */

beforeEach(function () {
    // Mediodía del 15 de diciembre en Bogotá: el mes va del 1 al 15 y el mismo tramo del mes pasado, del 1 al 15 de noviembre.
    $this->travelTo(CarbonImmutable::parse('2026-12-15 12:00:00', 'America/Bogota'));
    leadsSetUp($this);
    FakeAiGateway::install()->enabled = false;
    $this->base = "/api/w/{$this->ws->publicId()}/leads";
    $this->seller = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->seller->forceFill(['name' => 'Camila Ríos'])->save();
    $this->viewer = $this->addMember($this->ws, WorkspaceRole::Viewer);
});

/** Una hora de Bogotá en UTC, como se guarda. */
function salesTeamAt(string $local): CarbonImmutable
{
    return CarbonImmutable::parse($local, 'America/Bogota')->utc();
}

/** Un lead a cargo de alguien con sus fechas. */
function salesTeamLead($test, ?string $owner, array $attrs = []): Lead
{
    return leadsRow($test, $attrs + ['owner_id' => $owner]);
}

function salesTeamTask($test, ?string $owner, array $attrs): LeadTask
{
    $lead = leadsRow($test, ['owner_id' => $owner]);

    return leadsRun($test, fn () => LeadTask::query()->create($attrs + [
        'workspace_id' => $test->ws->id, 'lead_id' => $lead->id, 'contact_id' => $lead->contact_id, 'owner_id' => $owner,
        'kind' => 'task', 'title' => 'Llamar', 'status' => 'open',
    ]));
}

it('arma el informe por asesor del mes: dinero ganado, cierre, nuevos, sin atender, tareas y primera respuesta', function () {
    $dec = fn (string $d) => salesTeamAt("2026-12-{$d}");
    $seller = $this->seller->id;
    // Camila: ganó dos (1.000.000 y 500.000) y perdió uno este mes; uno abierto sin atender y otro abierto atendido a los 10 min.
    salesTeamLead($this, $seller, ['stage' => 'won', 'won_at' => $dec('03 10:00'), 'value_ws' => '1000000', 'created_at' => $dec('01 09:00'), 'first_response_at' => $dec('01 09:05')]);
    salesTeamLead($this, $seller, ['stage' => 'won', 'won_at' => $dec('10 10:00'), 'value_ws' => '500000', 'created_at' => $dec('02 09:00'), 'first_response_at' => $dec('02 09:15')]);
    salesTeamLead($this, $seller, ['stage' => 'lost', 'lost_at' => $dec('11 10:00'), 'created_at' => $dec('05 09:00'), 'first_response_at' => $dec('05 09:10')]);
    salesTeamLead($this, $seller, ['created_at' => $dec('14 09:00')]);
    // La dueña ganó uno el mes pasado: no cuenta en este mes.
    salesTeamLead($this, $this->owner->id, ['stage' => 'won', 'won_at' => salesTeamAt('2026-11-20 10:00'), 'value_ws' => '700000', 'created_at' => salesTeamAt('2026-11-18 00:00')]);
    // Sin dueño: uno abierto sin atender.
    salesTeamLead($this, null, ['created_at' => $dec('13 09:00')]);
    salesTeamTask($this, $seller, ['due_at' => now()->subDay()]);
    salesTeamTask($this, $seller, ['due_at' => now()->addDay()]);
    salesTeamTask($this, $seller, ['due_at' => now()->subDays(3), 'status' => 'done', 'done_at' => now()->subDays(2), 'done_by' => $seller]);

    $r = $this->actingAs($this->owner)->getJson($this->base.'/team-report')->assertOk();
    $rows = collect($r->json('sellers'))->keyBy('id');
    $camila = $rows[$this->seller->publicId()];

    expect($r->json('period'))->toBe('month')->and($r->json('from'))->toBe('2026-12-01')->and($r->json('to'))->toBe('2026-12-15')
        ->and($r->json('sellers.0.id'))->toBe($this->seller->publicId())
        ->and($camila)->toMatchArray([
            'name' => 'Camila Ríos', 'member' => true, 'won' => 2, 'won_value' => '1500000.00', 'lost' => 1, 'close_rate' => 0.6667,
            'new_leads' => 7, 'open' => 4, 'unattended' => 4, 'overdue_tasks' => 1, 'tasks_done' => 1,
            'chat_sales' => ['orders' => 0, 'revenue' => '0.00'], 'connected_seconds' => 0,
        ])
        // La mediana de 5, 15 y 10 minutos.
        ->and($camila['first_response_median'])->toBe(600)
        ->and($rows[$this->owner->publicId()])->toMatchArray(['won' => 0, 'won_value' => '0.00', 'close_rate' => null])
        // Quien solo ve (sin leads) no aparece.
        ->and($rows->has($this->viewer->publicId()))->toBeFalse()
        ->and($r->json('unassigned'))->toMatchArray(['open' => 1, 'unattended' => 1, 'won' => 0])
        ->and($r->json('totals'))->toMatchArray(['won' => 2, 'won_value' => '1500000.00', 'close_rate' => 0.6667, 'unattended' => 5, 'overdue_tasks' => 1]);

    // El mes pasado: la venta de la dueña.
    $last = $this->actingAs($this->owner)->getJson($this->base.'/team-report?period=last_month')->assertOk();
    expect($last->json('from'))->toBe('2026-11-01')->and($last->json('to'))->toBe('2026-11-30')
        ->and(collect($last->json('sellers'))->firstWhere('id', $this->owner->publicId())['won_value'])->toBe('700000.00')
        ->and($last->json('totals.won_value'))->toBe('700000.00');
});

it('cuenta los leads de quien ya no está y los periodos de 30 y 90 días', function () {
    $gone = $this->addMember($this->ws, WorkspaceRole::Agent);
    $gone->forceFill(['name' => 'Andrés Gil'])->save();
    salesTeamLead($this, $gone->id, ['stage' => 'won', 'won_at' => now()->subDays(40), 'value_ws' => '300000', 'created_at' => now()->subDays(41)]);
    $this->ws->users()->detach($gone->id);

    $month = $this->actingAs($this->owner)->getJson($this->base.'/team-report')->assertOk();
    $ninety = $this->actingAs($this->owner)->getJson($this->base.'/team-report?period=90')->assertOk();
    $row = collect($ninety->json('sellers'))->firstWhere('id', $gone->publicId());

    // En el mes no tiene nada: no se muestra. En 90 días sí, marcado como que ya no está.
    expect(collect($month->json('sellers'))->firstWhere('id', $gone->publicId()))->toBeNull()
        ->and($row)->toMatchArray(['name' => 'Andrés Gil', 'member' => false, 'won' => 1, 'won_value' => '300000.00'])
        ->and($ninety->json('from'))->toBe('2026-09-17')->and($ninety->json('to'))->toBe('2026-12-15');
    $this->actingAs($this->owner)->getJson($this->base.'/team-report?period=7')->assertStatus(422);
});

it('«Tu ritmo»: el mes frente al mismo tramo del mes pasado, lo de ahora y el acumulado por día', function () {
    $seller = $this->seller->id;
    salesTeamLead($this, $seller, ['stage' => 'won', 'won_at' => salesTeamAt('2026-12-03 10:00'), 'value_ws' => '1000000', 'first_response_at' => salesTeamAt('2026-12-02 10:00')]);
    salesTeamLead($this, $seller, ['stage' => 'won', 'won_at' => salesTeamAt('2026-11-10 10:00'), 'value_ws' => '400000', 'first_response_at' => salesTeamAt('2026-11-09 10:00')]);
    // Después del mismo tramo del mes pasado: no cuenta en la comparación.
    salesTeamLead($this, $seller, ['stage' => 'won', 'won_at' => salesTeamAt('2026-11-25 10:00'), 'value_ws' => '900000']);
    salesTeamLead($this, $seller, ['stage' => 'lost', 'lost_at' => salesTeamAt('2026-12-05 10:00')]);
    salesTeamLead($this, $seller);
    salesTeamTask($this, $seller, ['due_at' => now()->subHours(2)]);
    salesTeamTask($this, $seller, ['due_at' => now()->subDays(4), 'status' => 'done', 'done_at' => now()->subDays(3), 'done_by' => $seller]);

    $p = $this->actingAs($this->seller)->getJson($this->base.'/pace')->assertOk();
    $days = collect($p->json('days'));

    expect($p->json('user'))->toBe($this->seller->publicId())
        ->and($p->json('from'))->toBe('2026-12-01')->and($p->json('to'))->toBe('2026-12-15')
        ->and($p->json('previous_from'))->toBe('2026-11-01')->and($p->json('previous_to'))->toBe('2026-11-15')
        ->and($p->json('current'))->toMatchArray(['won' => 1, 'won_value' => '1000000.00', 'lost' => 1, 'close_rate' => 0.5, 'attended' => 1, 'tasks_done' => 1])
        ->and($p->json('previous'))->toMatchArray(['won' => 1, 'won_value' => '400000.00', 'lost' => 0, 'close_rate' => 1, 'attended' => 1, 'tasks_done' => 0])
        // Abiertos: el de hoy y los dos de las tareas.
        ->and($p->json('now'))->toBe(['open' => 3, 'unattended' => 3, 'overdue_tasks' => 1])
        ->and($days)->toHaveCount(15)
        ->and($days[1])->toBe(['day' => 2, 'value' => '0.00', 'previous' => '0.00'])
        ->and($days[2])->toBe(['day' => 3, 'value' => '1000000.00', 'previous' => '0.00'])
        ->and($days[14])->toBe(['day' => 15, 'value' => '1000000.00', 'previous' => '400000.00']);
});

it('«Tu ritmo» de otra persona solo para quien ve todo, y el informe del equipo tampoco para un asesor', function () {
    salesTeamLead($this, $this->owner->id, ['stage' => 'won', 'won_at' => now()->subDay(), 'value_ws' => '250000']);

    $this->actingAs($this->seller)->getJson($this->base.'/team-report')->assertForbidden();
    $this->actingAs($this->seller)->getJson($this->base.'/pace?user=me')->assertOk();
    $this->actingAs($this->seller)->getJson($this->base.'/pace?user='.$this->seller->publicId())->assertOk();
    $this->actingAs($this->seller)->getJson($this->base.'/pace?user='.$this->owner->publicId())->assertForbidden();
    $this->actingAs($this->viewer)->getJson($this->base.'/pace')->assertForbidden();
    $this->actingAs($this->owner)->getJson($this->base.'/pace?user='.$this->owner->publicId())->assertOk()->assertJsonPath('current.won_value', '250000.00');
    $this->actingAs($this->owner)->getJson($this->base.'/pace?user=usr_no-existe')->assertNotFound();
});

it('el periodo «este mes» empieza el día 1 en la zona del negocio', function () {
    $range = SalesTeamReport::range('month', 'America/Bogota', CarbonImmutable::parse('2026-12-01 03:00:00', 'UTC'));
    // A las 3 de la mañana UTC del 1 de diciembre todavía es 30 de noviembre en Bogotá.
    expect($range['from']->toDateString())->toBe('2026-11-01')->and($range['to']->toDateString())->toBe('2026-12-01')
        ->and(SalesTeamReport::median([600, 300, 900]))->toBe(600)->and(SalesTeamReport::median([300, 900]))->toBe(600)
        ->and(SalesTeamReport::median([]))->toBeNull();
});
