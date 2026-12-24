<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactIdentity;
use App\Domain\Services\Leads\Actions\ChangeLeadStage;
use App\Domain\Services\Leads\Import\UndoLeads;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadActivity;
use App\Domain\Services\Leads\Models\LeadImportRow;
use App\Domain\Services\Leads\Models\LeadPipeline;
use App\Domain\Services\Leads\Models\LeadTask;
use App\Domain\Services\Leads\Support\Pipelines;
use App\Support\Pii\BlindIndex;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/../LeadsHelpers.php';
require_once __DIR__.'/ImportFiles.php';
require_once __DIR__.'/ImportRuns.php';
require_once __DIR__.'/ImportFigures.php';

/* Deshacer un embudo traído (0.92.0): quita solo lo que trajo y nadie tocó, y dice qué dejó y por qué. */

beforeEach(function () {
    $this->travelTo('2026-12-24 15:00:00');
    Storage::fake('local');
    leadsSetUp($this);
});

/** @return list<array<string, string>> una abierta por persona, en dos etapas nuevas */
function undoRows(int $n): array
{
    return array_map(fn (int $i) => ['Nombre' => 'Persona Número '.$i, 'Celular' => '30100000'.str_pad((string) $i, 2, '0', STR_PAD_LEFT), 'Producto' => 'Reja '.$i, 'Valor' => '100000', 'Etapa' => $i % 2 === 0 ? 'Visita técnica' : 'Muestra lista', 'Fecha' => '02/11/2026'], range(0, $n - 1));
}

function undoLead($test, int $i): Lead
{
    return leadsRun($test, fn () => Lead::query()->where('contact_id', ContactIdentity::query()->where('value', BlindIndex::phone($test->ws->id, '+5730100000'.str_pad((string) $i, 2, '0', STR_PAD_LEFT)))->value('contact_id'))->sole());
}

/** @return array<string, int> */
function undoCounts(): array
{
    return array_map(fn (string $t) => DB::table($t)->count(), array_combine($t = ['contacts', 'contact_identities', 'leads', 'lead_activities', 'segment_memberships'], $t));
}

it('si nadie tocó nada, deja todo como estaba', function () {
    leadsRun($this, fn () => Pipelines::default($this->ws->id));
    [$before, $stages] = [undoCounts(), leadsRun($this, fn () => Pipelines::default($this->ws->id)->stages)];
    $import = importUndo($this, importBring($this, importDraft($this, undoRows(6))));

    expect($import->status)->toBe('undone')->and($import->undone_at)->not->toBeNull()->and($import->settled_at)->not->toBeNull()
        ->and($import->undo)->toMatchArray(['phase' => 'done', 'leads' => 6, 'kept_leads' => 0, 'people' => 6, 'kept_people' => 0, 'stages' => 2, 'kept_stages' => [], 'left' => []])
        ->and(undoCounts())->toBe($before)->and(leadsRun($this, fn () => Pipelines::default($this->ws->id)->stages))->toEqual($stages)
        ->and(Storage::disk('local')->allFiles("imports/{$this->ws->id}"))->toBe([]);

    // Y se puede volver a traer.
    expect(importBring($this, importDraft($this, undoRows(6)))->totals)->toMatchArray(['open' => 6, 'known' => 0]);
});

it('después de que alguien movió la mitad, quita la otra mitad y dice cuáles dejó y por qué', function () {
    $import = importBring($this, importDraft($this, undoRows(8)));
    $this->travel(1)->days();
    $move = undoLead($this, 0);
    leadsRun($this, fn () => app(ChangeLeadStage::class)->handle($this->ws, $move, 'contacted', 'user', $this->owner->id));
    $task = undoLead($this, 1);
    leadsRun($this, fn () => LeadTask::query()->create(['workspace_id' => $this->ws->id, 'lead_id' => $task->id, 'contact_id' => $task->contact_id, 'title' => 'Llamar', 'due_at' => now()->addDay()]));
    $edited = undoLead($this, 2);
    leadsRun($this, fn () => $edited->forceFill(['value_ws' => 999])->save());
    $note = undoLead($this, 3);
    leadsRun($this, fn () => LeadActivity::query()->create(['workspace_id' => $this->ws->id, 'lead_id' => $note->id, 'kind' => 'note', 'actor' => 'user', 'data' => ['body' => encrypt('Le interesa')]]));

    $import = importUndo($this, $import);
    expect($import->undo)->toMatchArray(['leads' => 4, 'kept_leads' => 4, 'people' => 4, 'kept_people' => 4])->and($import->undo['why'])->toEqualCanonicalizing(['moved' => 3, 'worked' => 1])
        ->and(array_column($import->undo['left'], 'lead'))->toEqualCanonicalizing([$move->publicId(), $task->publicId(), $edited->publicId(), $note->publicId()])
        ->and(leadsAll($this)->pluck('id')->all())->toEqualCanonicalizing([$move->id, $task->id, $edited->id, $note->id])
        // Las dos etapas ya tienen algo de lo que se dejó.
        ->and($import->undo['kept_stages'])->toEqualCanonicalizing(['Visita técnica', 'Muestra lista'])->and($import->undo['stages'])->toBe(0)
        // Lo que se dejó no vuelve a entrar; lo que se quitó, sí.
        ->and(importBring($this, importDraft($this, undoRows(8)))->totals)->toMatchArray(['open' => 4, 'known' => 4]);
});

it('la que se anotó en otra corre la suerte de esa: si se quitó, puede volver a entrar', function () {
    $luis = leadsContact($this, ['first_name' => 'Luis', 'phone' => '+573109876543', 'phone_bidx' => BlindIndex::phone($this->ws->id, '+573109876543')]);
    leadsRun($this, fn () => Lead::query()->create(['workspace_id' => $this->ws->id, 'pipeline_id' => Pipelines::default($this->ws->id)->id, 'contact_id' => $luis->id, 'stage' => 'contacted', 'origin' => 'whatsapp', 'last_activity_at' => now()->subDays(2)]));
    $two = fn (string $name, string $phone): array => array_map(fn (string $title, string $date) => ['Nombre' => $name, 'Celular' => $phone, 'Negocio' => $title, 'Etapa' => 'Nuevo', 'Fecha' => $date], ['Fachada', 'Patio'], ['25/11/2026', '10/10/2026']);
    $rows = [...$two('Ana', '3001234567'), ...$two('Luis', '3109876543'), ...$two('Eva', '3021112233')];
    $import = importBring($this, importDraft($this, $rows));
    expect($import->totals)->toMatchArray(['open' => 2, 'completed' => 2, 'joined' => 2]);
    leadsRun($this, fn () => broughtLead($this, '+573021112233')->update(['service' => 'Pintura'])); // a Eva la cambió alguien
    expect(importUndo($this, $import)->undo)->toMatchArray(['leads' => 1, 'kept_leads' => 1]);

    $again = importBring($this, importDraft($this, $rows));
    expect($again->totals)->toMatchArray(['open' => 1, 'completed' => 2, 'joined' => 1, 'known' => 2]);
    $notes = leadsRun($this, fn () => LeadActivity::query()->where('lead_id', broughtLead($this, '+573001234567')->id)->where('kind', 'imported')->pluck('data')->map(fn (array $d) => $d['outcome'] ?? null)->all());
    expect($notes)->toBe([null, 'joined']);
});

it('una persona que ya escribió, compró o agendó se queda aunque su venta se quite', function () {
    $import = importBring($this, importDraft($this, undoRows(4)));
    [$seen, $noted, $renamed] = array_map(fn (int $i) => leadsRun($this, fn () => Contact::query()->findOrFail(undoLead($this, $i)->contact_id)), [0, 1, 2]);
    leadsRun($this, function () use ($seen, $noted, $renamed): void {
        $seen->forceFill(['last_seen_at' => now()])->save();
        DB::table('contact_notes')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'contact_id' => $noted->id, 'user_id' => $this->owner->id, 'body' => encrypt('Es amable'), 'created_at' => now(), 'updated_at' => now()]);
        $renamed->update(['first_name' => 'Otro nombre']);
    });
    $import = importUndo($this, $import);

    expect($import->undo)->toMatchArray(['leads' => 4, 'people' => 1, 'kept_people' => 3])->and(leadsRun($this, fn () => Contact::query()->pluck('id')->all()))->toEqualCanonicalizing([$seen->id, $noted->id, $renamed->id]);
});

it('a quien ya estaba le devuelve lo que se le llenó, menos lo que alguien cambió después', function () {
    $ana = leadsContact($this, ['city' => null, 'tags' => ['cliente']]);
    $lead = leadsRun($this, fn () => Lead::query()->create(['workspace_id' => $this->ws->id, 'pipeline_id' => Pipelines::default($this->ws->id)->id, 'contact_id' => $ana->id, 'stage' => 'contacted', 'origin' => 'whatsapp', 'last_activity_at' => now()->subDays(2)]));
    $activities = leadsActivities($this, $lead)->count();
    $import = importBring($this, importDraft($this, [['Nombre' => 'Ana Ruiz', 'Correo' => 'ana@ruizabogados.co', 'Celular' => '3001234567', 'Ciudad' => 'Cali', 'Etiquetas' => 'vip', 'Producto' => 'Portón', 'Valor' => '900.000', 'Etapa' => 'Nuevo', 'Fecha' => '02/11/2026']]));
    expect($import->totals)->toMatchArray(['completed' => 1])->and(leadsRun($this, fn () => $ana->fresh()->only(['city', 'phone'])))->toBe(['city' => 'Cali', 'phone' => '+573001234567']);
    leadsRun($this, function () use ($ana, $lead): void {
        $ana->fresh()->update(['city' => 'Medellín', 'tags' => ['cliente', 'vip', 'nuevo']]);
        $lead->fresh()->forceFill(['value_ws' => 1200000])->save();
    });
    $import = importUndo($this, $import);

    [$a, $l] = leadsRun($this, fn () => [$ana->fresh(), $lead->fresh()]);
    expect([$a->city, $a->phone, $a->phone_bidx, $a->tags])->toBe(['Medellín', null, null, ['cliente', 'nuevo']])->and([$l->stage, $l->service, (float) $l->value_ws])->toBe(['contacted', null, 1200000.0])
        ->and(leadsActivities($this, $lead)->count())->toBe($activities)->and($import->undo)->toMatchArray(['leads' => 0, 'people' => 0, 'restored' => 1])
        ->and(leadsRun($this, fn () => ContactIdentity::query()->where('contact_id', $ana->id)->count()))->toBe(0);
});

it('se puede cortar y seguir, y un embudo creado se va si queda vacío', function () {
    $rows = array_map(fn (array $row) => ['Embudo' => 'Obras'] + $row, undoRows(90));
    $rows = [...$rows, ...array_map(fn (array $row) => ['Celular' => '32'.substr($row['Celular'], 2)] + $row, $rows), ...array_map(fn (array $row) => ['Celular' => '35'.substr($row['Celular'], 2)] + $row, $rows)];
    $import = importBring($this, importDraft($this, $rows, change: fn ($c) => $c->pipelines[0]['to'] = 'new'));
    expect($import->totals['open'])->toBe(270)->and(leadsRun($this, fn () => LeadPipeline::query()->where('name', 'Obras')->exists()))->toBeTrue();

    // Se cae en la segunda tanda.
    $n = 0;
    LeadImportRow::updating(function () use (&$n) {
        if (++$n === 230) {
            throw new RuntimeException('se cayó');
        }
    });
    $import = importUndo($this, $import);
    expect($import->status)->toBe('failed')->and($import->undo)->toMatchArray(['phase' => 'leads', 'leads' => 200])->and(leadsAll($this))->toHaveCount(70);

    $import = importUndo($this, $import, 0);
    expect($import->status)->toBe('undone')->and($import->undo)->toMatchArray(['leads' => 270, 'people' => 270, 'stages' => 1])->and(leadsAll($this))->toHaveCount(0)
        ->and(leadsRun($this, fn () => LeadPipeline::query()->where('name', 'Obras')->exists()))->toBeFalse();
});

it('lo que otra importación trajo de la misma persona se queda', function () {
    $first = importBring($this, importDraft($this, undoRows(2)));
    importBring($this, importDraft($this, [['Estado' => 'Ganado', 'Cierre' => '05/11/2026'] + undoRows(1)[0]]));
    $first = importUndo($this, $first);

    expect($first->undo)->toMatchArray(['leads' => 2, 'people' => 1, 'kept_people' => 1])->and(leadsAll($this))->toHaveCount(1)->and(leadsRun($this, fn () => Contact::query()->count()))->toBe(1);
});

it('ninguna cifra cambia al deshacer', function () {
    leadsRow($this, ['origin' => 'form', 'source' => ['channel' => 'paid_google'], 'stage' => 'won', 'value_ws' => 800000, 'won_at' => now()->subDay(), 'created_at' => now()->subDays(3), 'owner_id' => $this->owner->id]);
    $import = importBring($this, importDraft($this, array_map(fn (array $row) => ['Etapa' => 'Nuevo'] + $row, undoRows(6)))); // sin crear etapas: esas sí se ven en el embudo
    figuresAll($this);
    $before = figuresAll($this);
    importUndo($this, $import);

    expect(figuresChanged($before, figuresAll($this)))->toBe([]);
});

it('conoce todo lo que cuelga de un lead', function () {
    $found = array_map(fn ($r) => $r->t, DB::select("SELECT table_name AS t FROM information_schema.columns WHERE table_schema = DATABASE() AND column_name = 'lead_id' ORDER BY 1"));

    // Si agregaste una tabla con `lead_id`: ¿es de la venta y se va con ella (`WITH_LEAD`), o dice que alguien ya la trabajó (`WORKED`)?
    expect([...UndoLeads::WITH_LEAD, ...UndoLeads::WORKED, 'lead_import_rows'])->toEqualCanonicalizing($found);
});
