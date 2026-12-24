<?php

use App\Domain\Billing\Contracts\Entitlements;
use App\Domain\Services\Leads\Import\Jobs\BringLeads;
use App\Domain\Services\Leads\Import\Jobs\ReviewImport;
use App\Domain\Services\Leads\Import\Jobs\UndoImport;
use App\Domain\Services\Leads\Import\Tally;
use App\Domain\Services\Leads\Import\UndoLeads;
use App\Domain\Services\Leads\Models\LeadImport;
use App\Domain\Services\Leads\Models\LeadPipeline;
use App\Domain\Services\Leads\Support\Pipelines;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\AuditLog;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/../LeadsHelpers.php';
require_once __DIR__.'/ImportFiles.php';
require_once __DIR__.'/ImportRuns.php';

/* «Traer mi embudo» desde el panel (0.92.0): subir, decir qué es cada cosa, ver cómo queda, traer y deshacer. */

beforeEach(function () {
    $this->travelTo('2026-12-24 15:00:00');
    Storage::fake('local');
    leadsSetUp($this);
    $this->owner->update(['name' => 'Paola Mejía']);
    $this->url = "/api/w/{$this->ws->publicId()}/leads/imports";
    $this->actingAs($this->owner);
});

/** @param  string|list<array<string, string>>  $rows */
function apiUpload($test, string|array $rows, string $source = 'sheet', array $more = [], string $name = 'negocios.csv')
{
    return $test->post($test->url, ['source' => $source, 'file' => importUpload(is_string($rows) ? $rows : importTable($rows), $name)] + $more, ['Accept' => 'application/json']);
}

it('sube el archivo de Kommo, lo empareja, ve cómo queda, lo trae y lo deshace', function () {
    [$headers, $rows] = importSample('kommo');
    $import = apiUpload($this, sheetCsv([$headers, ...$rows]), 'kommo')->assertCreated()->json();

    expect($import)->toMatchArray(['source' => 'kommo', 'program' => 'Kommo', 'filename' => 'negocios.csv', 'status' => 'draft', 'by' => 'Paola Mejía', 'rows' => 3, 'missing' => [], 'same_file' => null, 'preview' => null])
        ->and(collect($import['columns'])->firstWhere('name', 'Estatus del lead'))->toMatchArray(['is' => 'stage', 'filled' => 3])
        ->and($import['fields']['deals'])->toContain('stage', 'phone', 'note', 'ignore')
        // Cotizado se parece a «Propuesta»; las cerradas no hay que emparejarlas.
        ->and(array_column($import['match']['stages'], 'name'))->toContain('Cotizado')
        ->and($import['match']['owners'][0])->toBe(['to' => $this->owner->publicId(), 'name' => 'Paola Mejía', 'rows' => 2])
        ->and($import['match']['owners'][1])->toBe(['to' => null, 'name' => 'Carlos Peña', 'rows' => 1])
        ->and($import['here']['team'])->toBe([['id' => $this->owner->publicId(), 'name' => 'Paola Mejía']])
        ->and($import['here']['pipelines'][0]['stages'])->toBe(leadsRun($this, fn () => Pipelines::default($this->ws->id)->stages));
    $url = $this->url.'/'.$import['id'];

    $this->postJson($url.'/start')->assertConflict()->assertJsonPath('error', 'import_not_ready');
    $this->patchJson($url, ['stages' => [['pipeline' => 'Ventas', 'name' => 'cotizado', 'to' => 'create']], 'owners' => [['name' => 'Carlos Peña', 'to' => $this->owner->publicId()]], 'existing' => 'keep'])->assertOk()
        ->assertJsonPath('match.stages.0.to', 'create')->assertJsonPath('match.owners.1.to', $this->owner->publicId())->assertJsonPath('match.existing', 'keep');

    $ready = $this->postJson($url.'/check')->assertOk()->json();
    expect($ready['status'])->toBe('ready')->and($ready['preview']['totals'])->toMatchArray(['rows' => 3, 'open' => 1, 'won' => 1, 'lost' => 1, 'new_people' => 3])
        ->and(collect($ready['preview']['pipelines'][0]['stages'])->firstWhere('label', 'Cotizado'))->toMatchArray(['new' => true, 'count' => 1, 'value' => '3200000.00'])
        ->and(leadsAll($this))->toHaveCount(0);

    // Cambiar algo después de verlo obliga a verlo otra vez.
    $this->patchJson($url, ['existing' => 'complete'])->assertOk()->assertJsonPath('status', 'draft')->assertJsonPath('preview', null);
    $this->postJson($url.'/start')->assertConflict();
    $this->postJson($url.'/check')->assertOk();
    $this->postJson($url.'/start')->assertAccepted();

    $done = $this->getJson($url)->assertOk()->json();
    expect($done)->toMatchArray(['status' => 'completed', 'rows' => 3, 'done' => 3, 'columns' => [], 'match' => null, 'undo_until' => '2026-12-31T15:00:00+00:00', 'undo' => null, 'can_discard' => false])->and($done['totals'])->toMatchArray(['open' => 1, 'won' => 1, 'lost' => 1, 'new_people' => 3])
        ->and(leadsAll($this)->pluck('owner_id')->unique()->all())->toBe([$this->owner->id]);
    $this->getJson($this->url)->assertOk()->assertJsonPath('data.0.id', $import['id'])->assertJsonPath('data.0.totals.won', 1);
    $this->patchJson($url, ['existing' => 'keep'])->assertConflict()->assertJsonPath('error', 'import_closed');
    $this->deleteJson($url)->assertConflict();

    // El mismo archivo otra vez: avisa, y nada entra dos veces.
    $again = apiUpload($this, sheetCsv([$headers, ...$rows]), 'kommo')->assertCreated()->json();
    expect($again['same_file'])->toBe(['id' => $import['id'], 'at' => '2026-12-24T15:00:00+00:00'])
        ->and($this->postJson($this->url.'/'.$again['id'].'/check')->assertOk()->json('preview.totals'))->toMatchArray(['known' => 3, 'open' => 0, 'won' => 0]);
    $this->deleteJson($this->url.'/'.$again['id'])->assertNoContent();

    $this->postJson($url.'/undo')->assertAccepted();
    expect($this->getJson($url)->json())->toMatchArray(['status' => 'undone', 'undo_until' => null])->and($this->getJson($url)->json('undo'))->toMatchArray(['leads' => 3, 'people' => 3, 'kept_leads' => 0])
        ->and(leadsAll($this))->toHaveCount(0);
    $this->postJson($url.'/undo')->assertConflict();
    expect(AuditLog::query()->withoutGlobalScopes()->where('workspace_id', $this->ws->id)->whereIn('action', ['leads.imported', 'leads.import_undone'])->orderBy('id')->pluck('changes')->all())
        ->toMatchArray([['imported_from' => 'Kommo', 'deals_in' => 3, 'people_in' => 3, 'subject_name' => 'negocios.csv'], ['imported_from' => 'Kommo', 'deals_removed' => 3, 'deals_kept' => 0, 'people_removed' => 3, 'people_kept' => 0, 'subject_name' => 'negocios.csv']]);
});

it('un archivo que no se puede leer dice qué pasa y no deja nada guardado', function (string $content, string $name, string $says) {
    $message = apiUpload($this, $content, 'other', [], $name)->assertUnprocessable()->json('errors.file.0');

    expect($message)->toContain($says)->and(leadsRun($this, fn () => LeadImport::query()->count()))->toBe(0)->and(Storage::disk('local')->allFiles())->toBe([]);
})->with([
    'vacío' => ['', 'negocios.csv', 'está vacío'],
    'solo los títulos' => ["Nombre,Celular,Etapa\r\n", 'negocios.csv', 'solo trae los títulos'],
    'una sola columna' => ["Nombre\r\nAna\r\nLuis\r\n", 'negocios.csv', 'una sola columna'],
    'un PDF con otro nombre' => ["%PDF-1.7\n%âãÏÓ\n1 0 obj", 'negocios.csv', 'No es una hoja'],
    'un Excel de los de antes' => ["\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1".str_repeat("\0", 600), 'negocios.xls', 'Guardar como'],
]);

it('sin teléfono ni correo pide los contactos, y con ellos se puede seguir', function () {
    $deals = [['Nombre' => 'Portón', 'Contacto' => 'Ana Ruiz', 'Etapa' => 'Nuevo', 'Valor' => '100000', 'Fecha' => '25/11/2026'], ['Nombre' => 'Reja', 'Contacto' => 'Luis Díaz', 'Etapa' => 'Nuevo', 'Valor' => '200000', 'Fecha' => '26/11/2026']];
    $import = apiUpload($this, $deals)->assertCreated()->json();
    $url = $this->url.'/'.$import['id'];
    expect(array_column($import['missing'], 'what'))->toBe(['reach'])->and($import['people_columns'])->toBe([]);
    $this->postJson($url.'/check')->assertUnprocessable()->assertJsonValidationErrors(['reach']);

    // Uno que tampoco los trae no cambia nada.
    $this->post($url.'/people', ['file' => importUpload(importTable([['Nombre' => 'Ana Ruiz', 'Ciudad' => 'Cali']]))], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors(['file']);
    $this->getJson($url)->assertJsonPath('status', 'draft')->assertJsonPath('people_filename', null);

    $people = $this->post($url.'/people', ['file' => importUpload(importTable([['Nombre completo' => 'Ana Ruiz', 'Teléfono' => '3001234567'], ['Nombre completo' => 'Luis Díaz', 'Teléfono' => '3109876543']]), 'contactos.csv')], ['Accept' => 'application/json'])->assertOk()->json();
    expect($people)->toMatchArray(['people_filename' => 'contactos.csv', 'people_rows' => 2, 'missing' => []])->and(array_column($people['people_columns'], 'is'))->toBe(['contact_name', 'phone'])
        ->and($this->postJson($url.'/check')->assertOk()->json('preview.totals'))->toMatchArray(['open' => 2, 'new_people' => 2, 'rejected' => 0]);
});

it('lo que falta decidir se dice antes de revisar: las fechas de dos lecturas y las etapas que no caben', function () {
    $import = apiUpload($this, [['Nombre' => 'Ana', 'Celular' => '3001234567', 'Etapa' => 'Nuevo', 'Fecha' => '03/04/2026'], ['Nombre' => 'Luis', 'Celular' => '3109876543', 'Etapa' => 'Nuevo', 'Fecha' => '05/06/2026']])->json();
    $url = $this->url.'/'.$import['id'];
    expect($import['missing'][0]['what'])->toBe('order')->and($import['missing'][0]['message'])->toContain('03/04/2026')->and($import['match'])->toMatchArray(['order' => null, 'order_known' => false]);
    $this->postJson($url.'/check')->assertUnprocessable();
    $this->patchJson($url, ['order' => 'mdy'])->assertOk()->assertJsonPath('missing', [])->assertJsonPath('match.order', 'mdy');
    // Lo que se eligió a mano no se pierde al cambiar otra columna.
    $columns = array_column($import['columns'], 'is');
    $columns[2] = 'note';
    $this->patchJson($url, ['columns' => $columns])->assertOk()->assertJsonPath('match.order', 'mdy')->assertJsonPath('columns.2.is', 'note');

    $many = apiUpload($this, array_map(fn (int $i) => ['Nombre' => 'P'.$i, 'Celular' => '30012345'.$i, 'Etapa' => 'Paso raro '.chr(65 + $i - 10), 'Fecha' => '25/11/2026'], range(10, 24)))->json();
    $room = 12 - count(leadsRun($this, fn () => Pipelines::default($this->ws->id)->stages));
    // Propone crear las que caben; si alguien pide más, lo dice.
    expect(count(array_filter($many['match']['stages'], fn ($s) => $s['to'] === 'create')))->toBe($room)->and($many['missing'])->toBe([]);
    $more = $this->patchJson($this->url.'/'.$many['id'], ['stages' => array_map(fn ($s) => ['pipeline' => $s['pipeline'], 'name' => $s['name'], 'to' => 'create'], $many['match']['stages'])])->assertOk()->json('missing.0');
    expect($more['what'])->toBe('full')->and($more['message'])->toContain('máximo 12');
});

it('no acepta lo que no existe: una columna repetida, una etapa o un responsable que no están', function () {
    $import = apiUpload($this, [['Nombre' => 'Ana', 'Celular' => '3001234567', 'Etapa' => 'Nuevo', 'Fase' => 'x', 'Vendedor' => 'Carlos', 'Fecha' => '25/11/2026']])->json();
    $url = $this->url.'/'.$import['id'];
    $columns = array_column($import['columns'], 'is');
    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer);

    $this->patchJson($url, ['columns' => array_replace($columns, [3 => 'stage'])])->assertUnprocessable()->assertJsonPath('errors.columns.0', '«Etapa» y «Fase» dicen ser lo mismo: deja una de las dos.');
    $this->patchJson($url, ['columns' => array_slice($columns, 1)])->assertUnprocessable();
    $this->patchJson($url, ['columns' => array_replace($columns, [0 => 'cedula'])])->assertUnprocessable();
    $this->patchJson($url, ['stages' => [['pipeline' => '', 'name' => 'Nuevo', 'to' => 'inventada']]])->assertUnprocessable()->assertJsonValidationErrors(['stages']);
    $this->patchJson($url, ['pipelines' => [['name' => '', 'to' => 'lpl_01MAM43G2GSWX51F7W1EYRYY45']]])->assertUnprocessable()->assertJsonValidationErrors(['pipelines']);
    $this->patchJson($url, ['owners' => [['name' => 'Carlos', 'to' => 'usr_01MAM43G2GSWX51F7W1EYRYY45']]])->assertUnprocessable()->assertJsonValidationErrors(['owners']);
    $this->patchJson($url, ['owners' => [['name' => 'Carlos', 'to' => $viewer->publicId()]]])->assertUnprocessable();
    $this->patchJson($url, ['currency' => 'pesos'])->assertUnprocessable();
    $this->patchJson($url, ['country' => 'Narnia'])->assertUnprocessable();
    $this->patchJson($url, ['currency' => 'USD', 'country' => 'MX'])->assertOk()->assertJsonPath('match.currency', 'USD')->assertJsonPath('match.country', 'MX');
    $this->post($this->url, ['source' => 'salesforce', 'file' => importUpload('a')], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors(['source']);
    $this->post($this->url, ['source' => 'kommo'], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors(['file']);
});

it('al terminar dice en qué embudo quedó la mayoría, para abrir ese y no el principal', function () {
    $row = fn (string $name, string $phone, string $pipeline): array => ['Nombre' => $name, 'Celular' => $phone, 'Embudo' => $pipeline, 'Etapa' => 'Visita', 'Fecha' => '25/11/2026'];
    $url = $this->url.'/'.apiUpload($this, [$row('Ana', '3001234567', 'Obras'), $row('Luis', '3109876543', 'Cursos'), $row('Eva', '3021112233', 'Cursos')])->json('id');
    $this->postJson($url.'/check')->assertOk()->assertJsonPath('board', null);
    $this->postJson($url.'/start')->assertAccepted();
    $courses = leadsRun($this, fn () => LeadPipeline::query()->where('name', 'Cursos')->sole());
    $this->getJson($url)->assertJsonPath('board', $courses->publicId());

    // En el principal, que se abre sin decir cuál.
    $url = $this->url.'/'.apiUpload($this, [['Nombre' => 'Rosa', 'Celular' => '3042223344', 'Etapa' => 'Nuevo', 'Fecha' => '25/11/2026']])->json('id');
    $this->postJson($url.'/check')->assertOk();
    $this->postJson($url.'/start')->assertAccepted();
    $this->getJson($url)->assertJsonPath('status', 'completed')->assertJsonPath('board', null);
});

it('la venta se reconoce por el nombre que tenía allá: en el tablero, en la lista, en su ficha y en el perfil de la persona', function () {
    $row = fn (string $name, string $phone, string $title, string $service): array => ['Nombre' => $name, 'Celular' => $phone, 'Negocio' => $title, 'Servicio' => $service, 'Etapa' => 'Nuevo', 'Fecha' => '25/11/2026'];
    importBring($this, importDraft($this, [$row('Ana', '3001234567', 'Pintura fachada', ''), $row('Luis', '3109876543', 'Pintura del patio', 'Pintura'), $row('Eva', '3021112233', 'Lead #18332', '')]));
    $names = fn (array $leads): array => collect($leads)->mapWithKeys(fn (array $l) => [$l['contact']['name'] => [$l['service'], $l['need']]])->sortKeys()->all();
    // Si trae el servicio, ese; si no, cómo se llamaba; y si allá tampoco decía nada, nada.
    $expected = ['Ana' => [null, 'Pintura fachada'], 'Eva' => [null, null], 'Luis' => ['Pintura', null]];
    $api = "/api/w/{$this->ws->publicId()}";

    expect($names($this->getJson($api.'/leads')->assertOk()->json('data')))->toBe($expected)
        ->and($names(collect($this->getJson($api.'/leads/board')->assertOk()->json('columns'))->pluck('leads')->flatten(1)->all()))->toBe($expected);
    $ana = broughtLead($this, '+573001234567');
    $this->getJson($api.'/leads/'.$ana->publicId())->assertOk()->assertJsonPath('need', 'Pintura fachada');
    $this->getJson($api.'/services/contacts/'.leadsRun($this, fn () => $ana->contact->publicId()))->assertOk()->assertJsonPath('leads.0.need', 'Pintura fachada');

    // Quien pone el servicio aquí ya no lo necesita, y a un lead de aquí no se le agrega nada.
    leadsRun($this, fn () => $ana->update(['service' => 'Fachadas']));
    $this->getJson($api.'/leads/'.$ana->publicId())->assertJsonPath('service', 'Fachadas')->assertJsonPath('need', null);
    leadsRun($this, fn () => $ana->forceFill(['service' => null, 'import_id' => null, 'imported_at' => null])->save());
    $this->getJson($api.'/leads/'.$ana->publicId())->assertJsonPath('need', null);
});

it('dos a la vez no: la segunda espera a que termine la primera', function () {
    Queue::fake([BringLeads::class, UndoImport::class]);
    $ids = array_map(fn (string $phone) => apiUpload($this, [['Nombre' => 'Ana', 'Celular' => $phone, 'Etapa' => 'Nuevo', 'Fecha' => '25/11/2026']])->json('id'), ['3001234567', '3109876543']);
    foreach ($ids as $id) {
        $this->postJson("{$this->url}/{$id}/check")->assertOk();
    }
    $this->postJson("{$this->url}/{$ids[0]}/start")->assertAccepted()->assertJsonPath('status', 'queued');
    $this->postJson("{$this->url}/{$ids[0]}/start")->assertConflict()->assertJsonPath('error', 'import_running');
    $this->postJson("{$this->url}/{$ids[1]}/start")->assertConflict()->assertJsonPath('error', 'import_running')->assertJsonPath('message', 'Hay otro embudo entrando («negocios.csv»). Cuando termine puedes seguir con este.');
    $this->postJson("{$this->url}/{$ids[0]}/undo")->assertConflict();
    Queue::assertPushed(BringLeads::class, 1);
    Queue::assertNotPushed(UndoImport::class);
});

it('deshecha, dice de quién es cada venta que se queda y por qué', function () {
    $row = fn (string $name, string $phone, string $title): array => ['Nombre' => $name, 'Celular' => $phone, 'Negocio' => $title, 'Etapa' => 'Nuevo', 'Fecha' => '25/11/2026'];
    $url = $this->url.'/'.apiUpload($this, [$row('Ana Ruiz', '3001234567', 'Pintura fachada'), $row('Luis Díaz', '3109876543', ''), $row('Eva Mora', '3021112233', 'Reja'), $row('Rosa Gil', '3042223344', 'Portón')])->json('id');
    $this->postJson($url.'/check')->assertOk();
    $this->postJson($url.'/start')->assertAccepted();
    [$ana, $luis, $eva] = array_map(fn (string $phone) => broughtLead($this, $phone), ['+573001234567', '+573109876543', '+573021112233']);
    $api = "/api/w/{$this->ws->publicId()}/leads/";
    $this->postJson($api.$ana->publicId().'/stage', ['stage' => 'contacted'])->assertOk();
    $this->postJson($api.$luis->publicId().'/tasks', ['title' => 'Llamar', 'kind' => 'call', 'due_at' => '2026-12-28T15:00:00Z'])->assertCreated();
    $this->postJson($api.$eva->publicId().'/notes', ['body' => 'Quedamos en vernos'])->assertCreated();
    $this->postJson($url.'/undo')->assertAccepted();

    expect($this->getJson($url)->assertOk()->json('undo'))->toMatchArray(['leads' => 1, 'kept_leads' => 3, 'why' => ['moved' => 2, 'worked' => 1], 'left' => [
        ['lead' => $ana->publicId(), 'why' => 'moved', 'name' => 'Ana Ruiz', 'about' => 'Pintura fachada'],
        ['lead' => $luis->publicId(), 'why' => 'worked', 'name' => 'Luis Díaz', 'about' => null],
        ['lead' => $eva->publicId(), 'why' => 'moved', 'name' => 'Eva Mora', 'about' => 'Reja'],
    ]]);
    // En la base no queda el nombre de nadie, y la que alguien borró después ya no sale.
    expect(leadsRun($this, fn () => LeadImport::query()->sole()->getRawOriginal('undo')))->not->toContain('Ana');
    leadsRun($this, fn () => $ana->delete());
    expect(array_column($this->getJson($url)->json('undo.left'), 'name'))->toBe(['Luis Díaz', 'Eva Mora']);
});

it('una que se quedó a medias se puede seguir o deshacer', function () {
    $import = importDraft($this, [['Nombre' => 'Ana', 'Celular' => '3001234567', 'Etapa' => 'Nuevo', 'Fecha' => '25/11/2026']]);
    leadsRun($this, fn () => $import->forceFill(['status' => 'failed', 'started_at' => now(), 'finished_at' => now(), 'totals' => Tally::ZERO])->save()); // se cayó antes del primer lote
    $url = $this->url.'/'.$import->publicId();
    $this->getJson($url)->assertJsonPath('can_resume', true)->assertJsonPath('undo_until', '2026-12-31T15:00:00+00:00');
    $this->postJson($url.'/start')->assertAccepted();
    expect($this->getJson($url)->json())->toMatchArray(['status' => 'completed', 'can_resume' => false])->and(leadsAll($this))->toHaveCount(1);

    // Si lo que se cortó fue el deshacer, ya no se puede seguir trayendo.
    leadsRun($this, fn () => $import->forceFill(['status' => 'failed', 'undo' => ['phase' => 'leads', 'after' => 0, 'leads' => 0, 'kept_leads' => 0, 'people' => 0, 'kept_people' => 0, 'restored' => 0, 'stages' => 0, 'kept_stages' => [], 'why' => [], 'left' => []]])->save());
    $this->postJson($url.'/start')->assertConflict();
    $this->postJson($url.'/undo')->assertAccepted()->assertJsonPath('status', 'undone');
    $this->travel(8)->days();
    $late = importBring($this, importDraft($this, [['Nombre' => 'Eva', 'Celular' => '3021112233', 'Etapa' => 'Nuevo', 'Fecha' => '25/11/2026']]));
    $this->travel(8)->days();
    $this->postJson($this->url.'/'.$late->publicId().'/undo')->assertConflict()->assertJsonPath('message', 'Ya pasaron los 7 días para deshacerlo, o no trajo nada.');
});

it('una que se quedó colgada no bloquea a las demás: se suelta sola y se puede seguir', function () {
    Queue::fake([BringLeads::class, UndoImport::class]);
    $row = fn (string $name, string $phone): array => ['Nombre' => $name, 'Celular' => $phone, 'Etapa' => 'Nuevo', 'Fecha' => '25/11/2026'];
    $urls = array_map(fn (array $rows) => $this->url.'/'.apiUpload($this, $rows)->json('id'), [[$row('Ana', '3001234567')], [$row('Luis', '3109876543')]]);
    foreach ($urls as $url) {
        $this->postJson($url.'/check')->assertOk();
    }
    $lost = LeadImport::findByPublicId(basename($urls[0]));

    // El servidor se reinició y la cola perdió el trabajo antes de empezar: vuelve a quedar lista, con lo decidido.
    $this->postJson($urls[0].'/start')->assertAccepted();
    $this->travel(170)->minutes();
    $this->postJson($urls[1].'/start')->assertConflict();
    $this->travel(15)->minutes();
    $this->getJson($urls[0])->assertJsonPath('status', 'ready')->assertJsonPath('issues.0', ['row' => '', 'kind' => 'start', 'message' => 'No alcanzó a empezar y no entró nada. Inténtalo otra vez.']);

    // Se perdió a la mitad: mientras el trabajo pueda volver solo, se espera; después, se suelta sin que nadie abra esa página.
    $this->postJson($urls[0].'/start')->assertAccepted()->assertJsonPath('issues', []);
    leadsRun($this, fn () => LeadImport::query()->whereKey($lost->id)->update(['status' => 'running', 'started_at' => now(), 'updated_at' => now()]));
    $this->travel(40)->minutes();
    $this->postJson($urls[1].'/start')->assertConflict()->assertJsonPath('error', 'import_running');
    $this->travel(10)->minutes();
    $this->postJson($urls[1].'/start')->assertAccepted();
    $this->getJson($urls[0])->assertJsonPath('status', 'failed')->assertJsonPath('can_resume', true);

    // Igual si lo que se perdió fue el deshacer.
    leadsRun($this, fn () => LeadImport::query()->whereKey($lost->id)->update(['status' => 'undoing', 'undo' => json_encode(UndoLeads::START), 'updated_at' => now()]));
    $this->travel(50)->minutes();
    expect($this->getJson($this->url)->json('data.*.status'))->toEqualCanonicalizing(['queued', 'failed']);
});

it('si algo falla al subirlo, no queda uno a medio leer', function () {
    Storage::shouldReceive('disk')->andThrow(new RuntimeException('se acabó el disco'));
    apiUpload($this, [['Nombre' => 'Ana', 'Celular' => '3001234567']])->assertStatus(500);

    expect(leadsRun($this, fn () => LeadImport::query()->count()))->toBe(0);
});

it('solo quien administra el embudo la usa, y con la cuenta al día', function () {
    $id = apiUpload($this, [['Nombre' => 'Ana', 'Celular' => '3001234567', 'Etapa' => 'Nuevo', 'Fecha' => '25/11/2026']])->json('id');
    foreach ([WorkspaceRole::Agent, WorkspaceRole::Marketing, WorkspaceRole::Viewer] as $role) {
        $this->actingAs($this->addMember($this->ws, $role));
        $this->getJson($this->url)->assertForbidden();
        $this->getJson("{$this->url}/{$id}")->assertForbidden();
        apiUpload($this, [['Nombre' => 'Ana', 'Celular' => '3001234567']])->assertForbidden();
        $this->patchJson("{$this->url}/{$id}", ['existing' => 'keep'])->assertForbidden();
        foreach (['check', 'start', 'undo'] as $action) {
            $this->postJson("{$this->url}/{$id}/{$action}")->assertForbidden();
        }
        $this->getJson("{$this->url}/{$id}/issues")->assertForbidden();
        $this->deleteJson("{$this->url}/{$id}")->assertForbidden();
    }

    $this->actingAs($this->owner);
    $this->mock(Entitlements::class, fn ($m) => $m->shouldReceive('allows')->andReturnUsing(fn ($ws, $what) => $what !== 'imports'));
    apiUpload($this, [['Nombre' => 'Ana', 'Celular' => '3001234567']])->assertStatus(402)->assertJsonPath('error', 'billing_suspended');
    $this->postJson("{$this->url}/{$id}/start")->assertStatus(402);
    $this->getJson("{$this->url}/{$id}")->assertOk();
});

it('un archivo grande se lee y se revisa en la cola, y la pantalla sabe en qué va', function () {
    Queue::fake([ReviewImport::class]);
    $row = fn (int $i) => ['Nombre' => 'Persona '.$i, 'Celular' => '3'.str_pad((string) (10_000_000 + $i), 9, '0', STR_PAD_LEFT), 'Etapa' => 'Nuevo', 'Fecha' => '25/11/2026', 'Notas' => str_repeat('Quedamos en hablar. ', 100)];
    $big = apiUpload($this, array_map($row, range(1, 3300)))->assertCreated()->json();
    expect($big)->toMatchArray(['status' => 'reading', 'rows' => 0, 'columns' => [], 'missing' => []])->and(Storage::disk('local')->allFiles())->toHaveCount(1);
    $url = $this->url.'/'.$big['id'];
    $this->patchJson($url, ['existing' => 'keep'])->assertConflict();
    $this->deleteJson($url)->assertConflict();
    $raw = (string) Storage::disk('local')->get(Storage::disk('local')->allFiles()[0]);
    expect($raw)->not->toContain('Persona 1');

    $work = fn () => leadsRun($this, fn () => app()->call([new ReviewImport($this->ws->id, LeadImport::findByPublicId($big['id'])->id), 'handle']));
    $work();
    $this->getJson($url)->assertJsonPath('status', 'draft')->assertJsonPath('rows', 3300)->assertJsonPath('match.stages.0.to', 'new');
    expect(array_filter(Storage::disk('local')->allFiles(), fn ($f) => str_contains($f, 'subido')))->toBe([]);

    $this->postJson($url.'/check')->assertAccepted()->assertJsonPath('status', 'checking');
    $work();
    $this->getJson($url)->assertJsonPath('status', 'ready')->assertJsonPath('preview.totals.open', 3300);
    Queue::assertPushed(ReviewImport::class, 2);
});

it('si la cola no pudo leerlo, lo dice', function () {
    Queue::fake([ReviewImport::class]);
    $id = apiUpload($this, '%PDF-1.7'.str_repeat('x', 7 * 1024 * 1024), 'other')->assertCreated()->json('id');
    leadsRun($this, fn () => app()->call([new ReviewImport($this->ws->id, LeadImport::findByPublicId($id)->id), 'handle']));
    $this->getJson("{$this->url}/{$id}")->assertJsonPath('status', 'failed')->assertJsonPath('issues.0.kind', 'file')->assertJsonPath('can_discard', true)->assertJsonPath('can_resume', false);

    $draft = importDraft($this, [['Nombre' => 'Ana', 'Celular' => '3001234567', 'Etapa' => 'Nuevo', 'Fecha' => '25/11/2026']]);
    leadsRun($this, fn () => $draft->forceFill(['status' => 'checking'])->save());
    (new ReviewImport($this->ws->id, $draft->id))->failed(new RuntimeException('se acabó el tiempo'));
    $this->getJson("{$this->url}/{$draft->publicId()}")->assertJsonPath('status', 'draft')->assertJsonPath('issues.0.message', 'No pudimos revisar el archivo. Inténtalo otra vez.');
    $this->postJson("{$this->url}/{$draft->publicId()}/check")->assertOk()->assertJsonPath('issues', []);
});

it('baja las filas para revisar como venían, sin que una fórmula se ejecute en Excel', function () {
    $import = importBring($this, importDraft($this, [['Nombre' => '=HYPERLINK("http://malo.example","Ana")', 'Celular' => '', 'Etapa' => 'Nuevo', 'Fecha' => '25/11/2026'], ['Nombre' => 'Luis', 'Celular' => '3109876543', 'Etapa' => 'Nuevo', 'Fecha' => '25/11/2026']]));
    $url = $this->url.'/'.$import->publicId();
    $this->getJson($url)->assertJsonPath('issues_file', true)->assertJsonPath('issues.0.row', '2')->assertJsonPath('issues.0.kind', 'rejected');
    $csv = $this->get($url.'/issues')->assertOk()->streamedContent();

    expect($csv)->toStartWith("\xEF\xBB\xBFNombre,Celular,Etapa,Fecha,Fila,¿Entró?,\"Qué pasó\"")->and($csv)->toContain("'=HYPERLINK")->and(substr_count($csv, "\n"))->toBe(2);
    $this->travel(8)->days();
    $this->get($url.'/issues')->assertNotFound();
});

it('si el archivo no dice la moneda, la pregunta con la que diga el título; si la dice en todas, no pregunta', function () {
    $file = fn (string $title, array $currencies): array => array_map(fn (string $currency, int $i) => ['Cliente' => 'Ana', 'Celular' => '300123456'.$i, 'Etapa' => 'Nuevo', $title => '100', 'Moneda' => $currency], $currencies, array_keys($currencies));
    $match = fn (string $title, array $currencies): array => array_intersect_key(apiUpload($this, $file($title, $currencies))->assertCreated()->json('match'), ['currency' => 1, 'currency_known' => 1]);

    expect($match('Valor', ['COP', 'USD']))->toBe(['currency' => 'COP', 'currency_known' => true])->and($match('Valor', ['', 'USD']))->toBe(['currency' => 'COP', 'currency_known' => false])
        ->and($match('Valor', ['$', 'Bs']))->toBe(['currency' => 'COP', 'currency_known' => false])->and($match('Precio USD', ['', '']))->toBe(['currency' => 'USD', 'currency_known' => false]);
});

it('las filas por mirar salen en el orden del archivo y cada lista cuadra con su número: la que está en dos, sale en las dos', function () {
    $row = fn (string $name, string $phone, string $value, string $date): array => ['Negocio' => $name, 'Celular' => $phone, 'Etapa' => 'Nuevo', 'Valor' => $value, 'Fecha' => $date];
    $url = $this->url.'/'.apiUpload($this, [$row('Portón', '3001234567', '-500000', '02/11/2026'), $row('Reja', '3001234567', '700000', '15/11/2026'), $row('Malla', '', '1', '15/11/2026'), $row('Techo', '3109876543', '-1', '15/11/2026')])->json('id');
    $kinds = [['2', 'incomplete'], ['2', 'joined'], ['4', 'rejected'], ['5', 'incomplete']];
    $seen = fn (array $issues): array => array_map(fn (array $i) => [$i['row'], $i['kind']], $issues);

    $preview = $this->postJson($url.'/check')->assertOk()->json('preview');
    expect($seen($preview['issues']))->toBe($kinds)->and($preview['totals'])->toMatchArray(array_count_values(array_column($kinds, 1)));
    $this->postJson($url.'/start')->assertAccepted();
    expect($seen($this->getJson($url)->json('issues')))->toBe($kinds);
});

it('si alguien borró el embudo elegido antes de traerlo, no se pierde nada', function () {
    $extra = leadsRun($this, fn () => LeadPipeline::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Obras', 'stages' => [['key' => 'visita', 'label' => 'Visita', 'kind' => 'open'], ['key' => 'won', 'label' => 'Ganado', 'kind' => 'won'], ['key' => 'lost', 'label' => 'Perdido', 'kind' => 'lost']]]));
    $import = apiUpload($this, [['Nombre' => 'Ana', 'Celular' => '3001234567', 'Embudo' => 'Obras', 'Etapa' => 'Visita', 'Fecha' => '25/11/2026']])->json();
    expect($import['match']['pipelines'][0])->toMatchArray(['name' => 'Obras', 'to' => $extra->publicId(), 'rows' => 1])->and($import['match']['stages'][0]['to'])->toBe('visita');
    $url = $this->url.'/'.$import['id'];
    $this->postJson($url.'/check')->assertOk();
    leadsRun($this, fn () => $extra->delete());
    $this->postJson($url.'/start')->assertAccepted()->assertJsonPath('status', 'completed');
    expect(leadsOne($this)->stage)->toBe('new')->and($this->getJson($url)->json('issues.0.message'))->toContain('no quedó emparejada');
});
