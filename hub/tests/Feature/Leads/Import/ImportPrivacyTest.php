<?php

use App\Domain\Contacts\Actions\MergeContacts;
use App\Domain\Contacts\Actions\RevertContactMerge;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactIdentity;
use App\Domain\Privacy\Actions\DeleteContactData;
use App\Domain\Privacy\Actions\ExportContactData;
use App\Domain\Services\Leads\Import\IssueFile;
use App\Domain\Services\Leads\Models\LeadImport;
use App\Domain\Services\Leads\Models\LeadImportRow;
use App\Domain\Services\Leads\Support\BroughtLeads;
use App\Support\Pii\BlindIndex;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/../LeadsHelpers.php';
require_once __DIR__.'/ImportFiles.php';
require_once __DIR__.'/ImportRuns.php';

/* Las personas que trae un embudo de otro programa (0.92.0): cuando se unen, cuando piden sus datos o que los borren, y cuando ya pasó su tiempo. */

beforeEach(function () {
    $this->travelTo('2026-12-24 15:00:00');
    Storage::fake('local');
    leadsSetUp($this);
});

/** La persona de ese celular. */
function importedPerson($test, string $phone): Contact
{
    return leadsRun($test, fn () => Contact::query()->findOrFail(ContactIdentity::query()->where('value', BlindIndex::phone($test->ws->id, $phone))->value('contact_id')));
}

/** @return list<string> las que cuentan como personas nuevas de aquí */
function peopleCounted($test): array
{
    return leadsRun($test, fn () => BroughtLeads::peopleNewHere(Contact::query()->whereNull('merged_into_id'))->pluck('id')->sort()->values()->all());
}

it('al unir dos perfiles, lo que se trajo queda en el que sigue; quien ya estaba no deja de ser de aquí ni se quita al deshacer', function () {
    $organic = leadsContact($this);
    $this->travel(2)->days();
    $import = importBring($this, importDraft($this, [['Nombre' => 'Ana R', 'Celular' => '3001234567', 'Valor' => '100000', 'Etapa' => 'Nuevo', 'Fecha' => '02/11/2026'], ['Nombre' => 'Luis', 'Celular' => '3017654321', 'Etapa' => 'Nuevo', 'Fecha' => '02/11/2026']]));
    [$brought, $luis] = [importedPerson($this, '+573001234567'), importedPerson($this, '+573017654321')];
    expect(peopleCounted($this))->toBe([$organic->id]);

    // La que ya escribía de aquí es la que queda: sigue siendo de aquí.
    $merge = leadsRun($this, fn () => app(MergeContacts::class)->handle($organic->fresh(), $brought, 'manual')['merge']);
    expect(peopleCounted($this))->toBe([$organic->id])->and(leadsRun($this, fn () => LeadImportRow::query()->where('contact_id', $organic->id)->count()))->toBe(1);
    leadsRun($this, fn () => app(RevertContactMerge::class)->handle($merge->fresh()));
    expect(peopleCounted($this))->toBe([$organic->id])->and(leadsRun($this, fn () => LeadImportRow::query()->where('contact_id', $brought->id)->count()))->toBe(1);

    // Quien vino en el archivo y después escribió con otro correo ya se conocía: no es nueva.
    $later = leadsContact($this, ['email' => 'luis@correo.co', 'first_name' => 'Luis']);
    leadsRun($this, fn () => app(MergeContacts::class)->handle($luis->fresh(), $later, 'manual'));
    leadsRun($this, fn () => app(MergeContacts::class)->handle($organic->fresh(), $brought->fresh(), 'manual'));
    expect(peopleCounted($this))->toBe([$organic->id]);

    // Deshacer no se lleva a ninguna de las dos.
    $import = importUndo($this, $import);
    expect($import->undo)->toMatchArray(['people' => 0])->and(leadsRun($this, fn () => Contact::query()->whereNull('merged_into_id')->pluck('id')->sort()->values()->all()))->toBe(collect([$organic->id, $luis->id])->sort()->values()->all());
});

it('en la copia de sus datos dice de qué programa vino cada venta', function () {
    importBring($this, importDraft($this, [['Nombre' => 'Ana', 'Celular' => '3001234567', 'Producto' => 'Portón', 'Etapa' => 'Ganado', 'Cierre' => '05/11/2026']], 'kommo'));
    $export = leadsRun($this, fn () => app(ExportContactData::class)->handle($this->ws, importedPerson($this, '+573001234567')));

    expect($export['leads'])->toHaveCount(1)->and($export['leads'][0])->toMatchArray(['stage' => 'won', 'origin' => 'import', 'brought' => ['from' => 'kommo', 'at' => '2026-12-24 15:00:00']]);
});

it('al borrar a una persona no queda nada suyo en la importación, y el mismo archivo no la vuelve a traer', function () {
    $rows = [
        ['ID' => '901', 'Nombre' => 'Ana', 'Celular' => '3001234567', 'Valor' => '-100', 'Etapa' => 'Nuevo', 'Fecha' => '02/11/2026'],
        ['ID' => '902', 'Nombre' => 'Luis', 'Celular' => '3017654321', 'Valor' => '-200', 'Etapa' => 'Nuevo', 'Fecha' => '02/11/2026'],
    ];
    $import = importBring($this, importDraft($this, $rows));
    expect($import->totals)->toMatchArray(['open' => 2, 'incomplete' => 2]);
    $counts = leadsRun($this, fn () => app(DeleteContactData::class)->handle($this->ws, importedPerson($this, '+573001234567')));

    $row = leadsRun($this, fn () => LeadImportRow::query()->where('line', 2)->sole());
    expect($counts['lead_import_rows'])->toBe(1)->and($row->only(['contact_id', 'lead_id', 'filled', 'lead_mark', 'contact_mark']))->toBe(['contact_id' => null, 'lead_id' => null, 'filled' => null, 'lead_mark' => null, 'contact_mark' => null])->and($row->ref)->not->toBeNull();
    $file = leadsRun($this, fn () => iterator_to_array(IssueFile::rows($import->fresh(), ['ID', 'Nombre', 'Celular', 'Valor', 'Etapa', 'Fecha']), false));
    expect($file)->toHaveCount(2)->and($file[1][1])->toBe('Luis')->and(json_encode($file))->not->toContain('3001234567');

    // Deshacer y volver a subir el archivo no la reviven.
    expect(importBring($this, importDraft($this, $rows))->totals)->toMatchArray(['open' => 0, 'known' => 2]);
    $import = importUndo($this, $import);
    expect($import->undo)->toMatchArray(['leads' => 1, 'people' => 1]);
});

it('a los siete días se van los archivos y lo que se guardó para deshacer; quedan las cuentas y qué ventas ya se trajeron', function () {
    $draft = importDraft($this, [['Nombre' => 'Ana', 'Celular' => '3001234567', 'Etapa' => 'Nuevo']]);
    $done = importBring($this, importDraft($this, [['Nombre' => 'Luis', 'Celular' => '3017654321', 'Valor' => '-200', 'Etapa' => 'Nuevo', 'Fecha' => '02/11/2026']]));
    leadsRun($this, fn () => LeadImportRow::query()->update(['filled' => encrypt('x')]));
    $stuck = importDraft($this, [['Nombre' => 'Eva', 'Celular' => '3021112233', 'Etapa' => 'Nuevo']]);
    leadsRun($this, fn () => $stuck->forceFill(['status' => 'running', 'started_at' => now()])->save());

    $this->travel(6)->days();
    $this->artisan('igr:retention:purge')->assertSuccessful();
    expect(leadsRun($this, fn () => LeadImport::query()->pluck('status')->all()))->toEqualCanonicalizing(['draft', 'completed', 'running'])->and(Storage::disk('local')->exists($done->folder().'/revisar-1.enc'))->toBeTrue();

    $this->travel(2)->days();
    $this->artisan('igr:retention:purge', ['--dry-run' => true])->expectsOutputToContain('lead_imports: 3')->assertSuccessful();
    expect(leadsRun($this, fn () => LeadImport::query()->count()))->toBe(3);
    $this->artisan('igr:retention:purge')->expectsOutputToContain('lead_imports: 3')->assertSuccessful();

    [$done, $stuck] = leadsRun($this, fn () => [$done->fresh(), $stuck->fresh()]);
    expect(leadsRun($this, fn () => LeadImport::query()->whereKey($draft->id)->exists()))->toBeFalse()->and(Storage::disk('local')->allFiles("imports/{$this->ws->id}"))->toBe([])
        ->and([$done->status, $done->facts, $done->choices, $done->preview, $done->errors, $done->issue_parts, $done->path])->toBe(['completed', null, null, null, null, 0, null])->and($done->totals['open'])->toBe(1)
        ->and($done->undoable())->toBeFalse()
        // Una que se quedó a medias no detiene a las demás para siempre.
        ->and([$stuck->status, $stuck->settled_at !== null])->toBe(['failed', true]);
    $row = DB::table('lead_import_rows')->sole();
    expect([$row->filled, $row->lead_mark, $row->contact_mark])->toBe([null, null, null])->and($row->ref)->not->toBeNull()->and($row->lead_id)->not->toBeNull();
    $this->artisan('igr:retention:purge')->expectsOutputToContain('lead_imports: 0')->assertSuccessful();

    // El mismo archivo no vuelve a entrar aunque ya no estén los detalles.
    expect(importBring($this, importDraft($this, [['Nombre' => 'Luis', 'Celular' => '3017654321', 'Valor' => '-200', 'Etapa' => 'Nuevo', 'Fecha' => '02/11/2026']]))->totals)->toMatchArray(['open' => 0, 'known' => 1]);
});
