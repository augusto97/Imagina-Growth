<?php

use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Services\Leads\Actions\ChangeLeadStage;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Support\Pipelines;
use App\Domain\Workspaces\Enums\AccountType;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

require_once dirname(__DIR__).'/LeadsHelpers.php';
require_once __DIR__.'/ImportFigures.php';

/*
 * Las ventas que vinieron en un archivo de otro programa (0.92.0) quedan en la historia y no suman en ninguna cifra: ni «Ventas»,
 * ni «Dinero generado», ni los leads nuevos o ganados del mes, ni los informes, ni los hallazgos. Lo que pasa aquí después, sí.
 */

beforeEach(function () {
    leadsSetUp($this);
    FakeAiGateway::install();
    // Miércoles 18 de noviembre de 2026: lo de esta semana, lo de este mes y lo del pasado caen en periodos distintos.
    $this->travelTo(CarbonImmutable::parse('2026-11-18 10:30', 'America/Bogota'));
    $this->ws->forceFill(['country' => 'CO', 'timezone' => 'America/Bogota'])->save();
    $this->ws->account->forceFill(['type' => AccountType::Agency])->save();
    DB::table('account_user')->updateOrInsert(['account_id' => $this->ws->account_id, 'user_id' => $this->owner->id], ['role' => 'agency_owner']);
    $this->owner = $this->owner->refresh();
    pastWorld($this);
});

/** Lo que el negocio ya tenía aquí: ventas de este mes y del pasado, perdidos, abiertos y por varias fuentes. */
function pastWorld($test): void
{
    $rows = [
        ['form', 'paid_google', '2026-11-16 09:00', '2026-11-17 15:00', null, 800000],
        ['whatsapp', 'whatsapp', '2026-11-10 09:00', '2026-11-12 11:00', null, 300000],
        ['whatsapp', 'whatsapp', '2026-10-05 09:00', '2026-10-09 11:00', null, 500000],
        ['form', 'paid_google', '2026-11-12 09:00', null, '2026-11-16 10:00', null],
        ['form', 'paid_google', '2026-11-17 09:00', null, null, 150000],
        ['manual', 'manual', '2026-10-20 09:00', null, null, 90000],
        ...array_fill(0, 6, ['form', 'paid_google', '2026-11-13 09:00', null, null, null]),
        ...array_fill(0, 5, ['whatsapp', 'whatsapp', '2026-11-13 10:00', '2026-11-14 10:00', null, 100000]),
    ];
    foreach ($rows as [$origin, $channel, $created, $won, $lost, $value]) {
        $at = CarbonImmutable::parse($created, 'America/Bogota');
        leadsRow($test, ['origin' => $origin, 'source' => ['channel' => $channel], 'stage' => $won !== null ? 'won' : ($lost !== null ? 'lost' : 'new'), 'value_ws' => $value,
            'won_at' => $won !== null ? CarbonImmutable::parse($won, 'America/Bogota')->utc() : null, 'lost_at' => $lost !== null ? CarbonImmutable::parse($lost, 'America/Bogota')->utc() : null,
            'lost_reason' => $lost !== null ? 'Precio' : null, 'first_response_at' => $at->addMinutes(8)->utc(), 'owner_id' => $test->owner->id, 'last_activity_at' => $at->utc(), 'created_at' => $at->utc()]);
    }
}

/** @param array<string, mixed> $attrs como los deja la importación: con su fecha de antes y la hora en que llegaron */
function pastBrought($test, array $attrs = []): Lead
{
    $created = CarbonImmutable::parse($attrs['created_at'] ?? '2026-11-02 09:00', 'America/Bogota')->utc();
    $lead = leadsRow($test, ['origin' => 'import', 'source' => ['channel' => 'import', 'from' => 'kommo'], 'score' => 0, 'temperature' => 'cold', 'owner_id' => $test->owner->id,
        'first_response_at' => $created, 'last_activity_at' => $created, 'stage_changed_at' => now(), 'created_at' => $created] + $attrs);
    leadsRun($test, fn () => $lead->forceFill(['imported_at' => now()])->saveQuietly());
    DB::table('lead_import_rows')->insert(['workspace_id' => $test->ws->id, 'lead_import_id' => str_repeat('0', 26), 'line' => random_int(2, 9_999_999), 'outcome' => 'created',
        'contact_id' => $lead->contact_id, 'lead_id' => $lead->id, 'new_contact' => true, 'created_at' => now()]);

    return $lead;
}

function pastAt(string $local): CarbonImmutable
{
    return CarbonImmutable::parse($local, 'America/Bogota')->utc();
}

it('traer ventas viejas, de este mes y de ayer no cambia ninguna cifra de ninguna pantalla', function () {
    figuresAll($this); // mirar las pantallas ya gasta IA y deja cosas vistas: se compara desde la segunda vez
    $before = figuresAll($this);

    // Ganadas hace dos años, el mes pasado, este mes y ayer; perdidas en cada tramo; y abiertas, con dinero y con dueño.
    foreach (['2024-03-10 10:00', '2026-10-12 10:00', '2026-11-05 10:00', '2026-11-17 16:00'] as $i => $day) {
        pastBrought($this, ['stage' => 'won', 'won_at' => pastAt($day), 'value_ws' => 5_000_000 + $i, 'created_at' => CarbonImmutable::parse($day)->subDays(3)->format('Y-m-d H:i')]);
        pastBrought($this, ['stage' => 'lost', 'lost_at' => pastAt($day), 'lost_reason' => 'Se fue con otro', 'value_ws' => 700_000, 'created_at' => CarbonImmutable::parse($day)->subDays(2)->format('Y-m-d H:i')]);
    }
    foreach (['2025-01-15 08:00', '2026-11-03 08:00', '2026-11-17 18:00', '2026-11-18 07:00'] as $day) {
        pastBrought($this, ['value_ws' => 2_000_000, 'created_at' => $day]);
    }

    expect(figuresChanged($before, figuresAll($this)))->toBe([]);
});

it('lo que se gana aquí después de llegar cuenta como cualquier venta', function () {
    $lead = pastBrought($this, ['value_ws' => 1_250_000, 'created_at' => '2026-08-01 09:00']);
    $before = figuresAll($this);
    $this->travel(5)->minutes();
    app(CurrentWorkspace::class)->run($this->ws, fn () => app(ChangeLeadStage::class)->handle($this->ws, $lead->refresh(), Pipelines::firstOfKind(Pipelines::for($lead), 'won'), 'user', $this->owner->id));

    $after = figuresAll($this);
    expect((float) $after['leads/kpis.won.value'] - (float) $before['leads/kpis.won.value'])->toBe(1_250_000.0)
        ->and($after['leads/kpis.won.count'] - $before['leads/kpis.won.count'])->toBe(1)
        ->and((float) $after['metricas.totals.revenue'] - (float) $before['metricas.totals.revenue'])->toBe(1_250_000.0);
});
