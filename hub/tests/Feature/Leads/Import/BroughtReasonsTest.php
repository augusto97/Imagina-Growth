<?php

use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Services\Leads\Close\IdleLeads;
use App\Domain\Services\Leads\Import\Choices;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadActivity;
use App\Domain\Services\Leads\Models\LeadTask;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/../LeadsHelpers.php';
require_once __DIR__.'/ImportFiles.php';
require_once __DIR__.'/ImportRuns.php';

/*
 * «Traer mi embudo» con lo demás de la 0.92.0: los motivos por los que se perdieron quedan con los de la lista del negocio sin perder lo que decían
 * allá, «Por qué se pierden» cuenta solo lo que se perdió aquí, deshacer respeta los archivos y los motivos que alguien puso, y una venta que nadie
 * ha tocado no sale «Sin próximo paso».
 */

beforeEach(function () {
    $this->travelTo('2026-12-24 15:00:00');
    Storage::fake('local');
    leadsSetUp($this);
    FakeAiGateway::install()->enabled = false;
    $this->base = "/api/w/{$this->ws->publicId()}";
    $this->list = fn () => $this->actingAs($this->owner)->putJson("{$this->base}/leads/lost-reasons", ['on' => true])->assertOk();
});

/** @return list<array<string, string>> una perdida por cada motivo */
function reasonRows(string ...$reasons): array
{
    return array_map(fn (string $why, int $i) => ['Nombre' => 'Persona Número '.$i, 'Celular' => '30200000'.str_pad((string) $i, 2, '0', STR_PAD_LEFT), 'Producto' => 'Reja '.$i, 'Valor' => '100000', 'Etapa' => 'Cotizado',
        'Estado' => 'Perdido', 'Fecha' => '01/12/2026', 'Fecha de cierre' => '10/12/2026', 'Motivo de pérdida' => $why], $reasons, array_keys($reasons));
}

function reasonLead($test, int $i): Lead
{
    return broughtLead($test, '+5730200000'.str_pad((string) $i, 2, '0', STR_PAD_LEFT));
}

it('propone los de tu lista por lo que quieren decir y guarda lo que decía allá', function () {
    ($this->list)();
    $import = importDraft($this, reasonRows('Muy caro', 'ES CARO', 'Se fue con la competencia', 'Se mudó de país'));
    expect(array_column(Choices::from($import->choices)->reasons, 'to', 'name'))->toBe(['Muy caro' => 'Es caro', 'ES CARO' => 'Es caro', 'Se fue con la competencia' => 'Compró en otro lado', 'Se mudó de país' => null]);

    importBring($this, $import);
    expect(array_map(fn (int $i) => [($lead = reasonLead($this, $i))->lost_reason_key, $lead->lost_reason], range(0, 3)))
        ->toBe([['price', 'Muy caro'], ['price', null], ['competitor', 'Se fue con la competencia'], [null, 'Se mudó de país']]);

    // En su historia se lee completo, y la nota no lo repite.
    $said = leadsActivities($this, reasonLead($this, 0));
    expect($said->where('kind', 'imported')->pluck('data.reason')->filter()->values()->all())->toBe(['Es caro · Muy caro'])
        ->and(collect(range(0, 3))->flatMap(fn (int $i) => leadsActivities($this, reasonLead($this, $i))->where('kind', 'note')->all())->all())->toBe([]);
});

it('sin la lista prendida queda como texto, igual que siempre', function () {
    importBring($this, importDraft($this, reasonRows('Muy caro')));
    expect(reasonLead($this, 0))->lost_reason_key->toBeNull()->lost_reason->toBe('Muy caro');
});

it('«Por qué se pierden» cuenta solo lo que se perdió aquí', function () {
    ($this->list)();
    importBring($this, importDraft($this, reasonRows('Muy caro', 'Muy caro', 'Se fue con la competencia')));
    leadsRow($this, ['stage' => 'lost', 'lost_at' => now()->subDays(2), 'lost_reason_key' => 'timing', 'lost_reason' => null, 'value_ws' => '50000']);

    $report = $this->actingAs($this->owner)->getJson("{$this->base}/leads/lost?days=30")->assertOk();
    expect($report->json('total'))->toBe(['count' => 1, 'value' => '50000.00'])->and(array_column($report->json('reasons'), 'count', 'key'))->toBe(['timing' => 1]);
});

it('agrupar los motivos viejos no impide deshacer; que alguien cambie uno, sí', function () {
    $import = importBring($this, importDraft($this, reasonRows('Muy caro', 'precio alto', 'Se fue con la competencia')));
    ($this->list)();
    $this->postJson("{$this->base}/leads/lost-reasons/groups", ['groups' => [['key' => 'price', 'texts' => ['Muy caro', 'precio alto']]]])->assertOk()->assertJsonPath('changed', 2);
    $kept = reasonLead($this, 2);
    $this->patchJson("{$this->base}/leads/{$kept->publicId()}/lost-reason", ['lost_reason_key' => 'timing', 'lost_reason' => 'Se fue con la competencia'])->assertOk();

    $import = importUndo($this, $import);
    expect($import->undo)->toMatchArray(['leads' => 2, 'kept_leads' => 1])->and(leadsAll($this)->pluck('id')->all())->toBe([$kept->id]);
});

it('deshacer no se lleva una venta con archivos', function () {
    $import = importBring($this, importDraft($this, reasonRows('Muy caro', 'precio alto')));
    $lead = reasonLead($this, 0);
    $this->actingAs($this->owner)->post("{$this->base}/leads/{$lead->publicId()}/files", ['files' => [UploadedFile::fake()->createWithContent('plano.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF")]], ['Accept' => 'application/json'])->assertCreated();
    // Aunque la historia no lo dijera, el archivo basta.
    leadsRun($this, fn () => LeadActivity::query()->where('lead_id', $lead->id)->where('kind', 'file')->delete());

    $import = importUndo($this, $import);
    expect($import->undo)->toMatchArray(['leads' => 1, 'kept_leads' => 1])->and(leadsAll($this)->pluck('id')->all())->toBe([$lead->id])->and(DB::table('lead_files')->count())->toBe(1);
});

it('una venta traída que nadie ha tocado no sale «Sin próximo paso»; desde que alguien la atiende aquí, sí', function () {
    $open = array_map(fn (array $row) => ['Estado' => 'Abierto', 'Fecha de cierre' => '', 'Motivo de pérdida' => ''] + $row, reasonRows('', ''));
    importBring($this, importDraft($this, $open));
    $busy = leadsRow($this);
    leadsRun($this, fn () => LeadTask::query()->create(['workspace_id' => $this->ws->id, 'lead_id' => $busy->id, 'contact_id' => $busy->contact_id, 'kind' => 'call', 'title' => 'Llamar', 'due_at' => now()->addDays(9), 'status' => 'open', 'source' => 'user']));
    $this->travel(3)->days();
    $idle = fn (): array => leadsRun($this, fn () => IdleLeads::only(Lead::query())->pluck('id')->all());
    expect($idle())->toBe([]);

    $lead = reasonLead($this, 0);
    $this->actingAs($this->owner)->postJson("{$this->base}/leads/{$lead->publicId()}/stage", ['stage' => 'contacted'])->assertOk();
    $this->travel(2)->days();
    expect($idle())->toBe([$lead->id]);
    $ids = collect($this->getJson("{$this->base}/leads?idle=1")->assertOk()->json('data'))->pluck('id')->all();
    expect($ids)->toBe([$lead->publicId()]);
});
