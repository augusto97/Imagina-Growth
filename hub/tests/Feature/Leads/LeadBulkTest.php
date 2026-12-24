<?php

require_once __DIR__.'/LeadsHelpers.php';

use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use Illuminate\Support\Facades\DB;

/* Leads (modulos.md M18): exportar la lista y cambiar de dueño o de etapa varios a la vez (0.78.0). */

beforeEach(function () {
    leadsSetUp($this);
    FakeAiGateway::install()->enabled = false;
    FakeMessageDispatcher::install();
    $this->base = "/api/w/{$this->ws->publicId()}/leads";
    $this->agent = $this->addMember($this->ws, WorkspaceRole::Agent);
});

it('exporta los leads que cumplen los filtros, con la persona, la etapa y quién lo lleva, solo con permiso y con constancia', function () {
    leadsRow($this, ['owner_id' => $this->agent->id, 'temperature' => 'hot', 'value_ws' => '1000000', 'service' => 'Asesoría laboral']);
    leadsRow($this, ['stage' => 'lost', 'lost_at' => now(), 'lost_reason' => 'Precio', 'service' => 'Divorcio']);
    $read = function (string $query): array {
        $csv = ltrim($this->actingAs($this->owner)->get($this->base.'/export?'.$query)->assertOk()->streamedContent(), "\xEF\xBB\xBF");
        $lines = array_map(fn (string $l) => str_getcsv($l, ',', '"', ''), explode("\n", trim($csv)));
        $head = array_shift($lines);

        return array_map(fn (array $l) => array_combine($head, $l), $lines);
    };
    $rows = collect($read(''))->keyBy('servicio');
    expect($rows)->toHaveCount(2)
        ->and($rows['Asesoría laboral'])->toMatchArray(['nombre' => 'Ana', 'etapa' => 'Nuevo', 'estado' => 'Abierto', 'valor' => '1000000.00', 'moneda' => 'COP', 'vendedor' => $this->agent->name, 'temperatura' => 'Caliente', 'canal' => 'Google Ads'])
        ->and($rows['Asesoría laboral']['correo'])->toContain('@empresa.co')
        ->and($rows['Divorcio'])->toMatchArray(['estado' => 'Perdido', 'motivo' => 'Precio', 'vendedor' => ''])
        ->and($read('status=lost'))->toHaveCount(1);
    expect(DB::table('audit_logs')->where('workspace_id', $this->ws->id)->where('action', 'leads.exported')->count())->toBe(2);
    $this->actingAs($this->agent)->get($this->base.'/export')->assertForbidden();
});

it('cambia de dueño y de etapa los elegidos, con su historia, sin tocar los ganados ni los de otro espacio', function () {
    $a = leadsRow($this);
    $b = leadsRow($this, ['stage' => 'contacted']);
    $won = leadsRow($this, ['stage' => 'won', 'won_at' => now(), 'value_ws' => '500000']);
    $ids = [$a->publicId(), $b->publicId(), $won->publicId()];

    $this->actingAs($this->owner)->postJson($this->base.'/bulk', ['ids' => $ids, 'owner_id' => $this->agent->publicId()])->assertOk()->assertExactJson(['changed' => 3, 'selected' => 3, 'won' => 0, 'left' => [], 'left_count' => 0]);
    expect($a->fresh()?->owner_id)->toBe($this->agent->id)->and($won->fresh()?->owner_id)->toBe($this->agent->id);

    // `b` ya estaba en la etapa y la venta del ganado no se borra.
    $this->actingAs($this->owner)->postJson($this->base.'/bulk', ['ids' => $ids, 'to_stage' => 'contacted'])->assertOk()->assertExactJson(['changed' => 1, 'selected' => 3, 'won' => 1, 'left' => [], 'left_count' => 0]);
    expect($a->fresh()?->stage)->toBe('contacted')->and($won->fresh()?->stage)->toBe('won')
        ->and(DB::table('lead_activities')->where('lead_id', $a->id)->whereIn('kind', ['owner', 'stage'])->count())->toBe(2);

    // Todos los que cumplen un filtro, con el mismo motivo.
    $this->actingAs($this->owner)->postJson($this->base.'/bulk', ['all' => true, 'stage' => 'contacted', 'to_stage' => 'lost', 'lost_reason' => 'No contestó'])->assertOk()->assertJsonPath('changed', 2);
    expect($b->fresh()?->lost_reason)->toBe('No contestó')->and($won->fresh()?->won_at)->not->toBeNull();

    $this->actingAs($this->owner)->postJson($this->base.'/bulk', ['ids' => $ids, 'to_stage' => 'won'])->assertUnprocessable()->assertJsonValidationErrors('to_stage');
    $this->actingAs($this->owner)->postJson($this->base.'/bulk', ['ids' => $ids])->assertUnprocessable();
    $other = $this->workspaceFor($stranger = $this->userWith2fa(), 'Otra');
    $this->actingAs($stranger)->postJson('/api/w/'.$other->publicId().'/leads/bulk', ['ids' => $ids, 'owner_id' => null])->assertUnprocessable()->assertJsonValidationErrors('ids');
});

it('quien solo ve los suyos mueve los suyos y no los reasigna', function () {
    $mine = leadsRow($this, ['owner_id' => $this->agent->id]);
    $other = leadsRow($this);
    $this->actingAs($this->agent)->postJson($this->base.'/bulk', ['ids' => [$mine->publicId(), $other->publicId()], 'to_stage' => 'contacted'])->assertOk()->assertJsonPath('changed', 1);
    expect($other->fresh()?->stage)->toBe('new');
    $this->actingAs($this->agent)->postJson($this->base.'/bulk', ['ids' => [$mine->publicId()], 'owner_id' => null])->assertForbidden();
});
