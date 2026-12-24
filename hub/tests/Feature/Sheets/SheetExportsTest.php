<?php

use App\Domain\Capture\Models\LandingPage;
use App\Domain\Capture\Models\LandingSubmission;
use App\Domain\Capture\Models\LeadAdLead;
use App\Domain\Capture\Models\LeadAdSource;
use App\Domain\Capture\Models\SiteForm;
use App\Domain\Onsite\Models\OnsiteWidget;
use App\Domain\Services\Leads\Models\LeadPipeline;
use App\Domain\Sheets\Actions\SaveToSheet;
use App\Domain\Sheets\Exports\ExportLock;
use App\Domain\Sheets\Exports\ExportQueue;
use App\Domain\Sheets\Exports\Jobs\WriteSheet;
use App\Domain\Sheets\Exports\SheetWriter;
use App\Domain\Sheets\Models\SheetLink;
use App\Domain\Sheets\Models\SheetRow;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Tests\Feature\Sheets\Support\SheetsWorld;

/*
 * «Guardar en una hoja» desde el panel (0.90.0, docs/diseno/conexiones-abiertas.md §2.2): qué se puede guardar, sus últimas cinco filas de
 * verdad, empezar, pausar, cambiar columnas, arreglar con un botón y dejar de guardar.
 */

uses(SheetsWorld::class);

beforeEach(function () {
    $this->setUpSheets();
    $this->url = "{$this->api}/sheets/exports";
    $this->actingAs($this->owner);
    $this->link = fn (string $publicId): SheetLink => SheetLink::withoutWorkspaceScope()->findOrFail((string) str($publicId)->after('_'));
});

it('ofrece lo que el negocio usa, con sus palabras, sus embudos y sus formularios', function () {
    // Un negocio recién creado: solo lo que cualquiera tiene.
    expect(array_column($this->getJson("{$this->url}/choices")->assertOk()->json('subjects'), 'name', 'subject'))->toBe(['leads' => 'Clientes interesados', 'contacts' => 'Clientes nuevos'])
        ->and($this->getJson("{$this->url}/choices")->json('forms'))->toBe([]);

    $this->visit();
    $this->charge();
    $this->order(90000);
    $this->in(function (): void {
        $this->pipeline()->update(['name' => 'Pacientes']);
        SiteForm::query()->create(['workspace_id' => $this->ws->id, 'site_id' => '01J00000000000000000000001', 'form_plugin' => 'wpforms', 'form_id' => '12', 'name' => 'Cotización', 'last_at' => now()]);
        LandingPage::query()->create(['workspace_id' => $this->ws->id, 'slug' => 'promo', 'name' => 'Promo de mayo', 'status' => 'published']);
        LandingPage::query()->create(['workspace_id' => $this->ws->id, 'slug' => 'borrador', 'name' => 'Borrador', 'status' => 'draft']);
        // La que ya se quitó, pero respondieron: lo que hay se puede guardar.
        $old = LandingPage::query()->create(['workspace_id' => $this->ws->id, 'slug' => 'feria', 'name' => 'Feria pasada', 'status' => 'archived']);
        LandingSubmission::query()->create(['workspace_id' => $this->ws->id, 'page_id' => $old->id, 'created_at' => now()]);
        OnsiteWidget::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Bienvenida', 'kind' => 'popup', 'status' => 'active']);
        OnsiteWidget::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Botón de WhatsApp', 'kind' => 'wa_widget', 'status' => 'active']);
        $source = LeadAdSource::query()->create(['workspace_id' => $this->ws->id, 'platform' => 'meta', 'external_id' => '99', 'name' => 'Pinturas La 14']);
        foreach (['a' => 'Pide tu cotización', 'b' => null] as $n => $name) {
            LeadAdLead::query()->create(['workspace_id' => $this->ws->id, 'source_id' => $source->id, 'platform' => 'meta', 'external_id' => $n, 'form_id' => "form_{$n}", 'status' => 'processed',
                'data' => array_filter(['form_name' => $name]), 'received_at' => now()]);
        }
    });
    $choices = $this->getJson("{$this->url}/choices")->assertOk()->json();
    // Con un solo embudo, «clientes interesados» se llama como el negocio lo llama.
    expect(array_column($choices['subjects'], 'name', 'subject'))->toBe(['leads' => 'Pacientes', 'sales' => 'Ventas', 'appointments' => 'Citas', 'charges' => 'Cobros por enlace', 'contacts' => 'Clientes nuevos', 'form' => 'Formularios'])
        ->and($choices['subjects'][0]['pipelines'])->toBe([])
        ->and(array_map(fn (array $f): array => [$f['form'], $f['name']], $choices['forms']))->toBe([['site', 'Cotización'], ['landing', 'Promo de mayo'], ['landing', 'Feria pasada'], ['widget', 'Bienvenida'], ['ad', 'Pide tu cotización'], ['ad', 'Formulario form_b']])
        ->and($choices['forms'][4])->toMatchArray(['form_key' => 'form_a', 'where' => 'Pinturas La 14']);

    $this->in(fn () => LeadPipeline::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Obras', 'stages' => $this->pipeline()->stages]));
    $leads = $this->getJson("{$this->url}/choices")->json('subjects.0');
    expect($leads['name'])->toBe('Clientes interesados')->and(array_column($leads['pipelines'], 'name'))->toBe(['Pacientes', 'Obras'])->and($leads['pipelines'][0]['id'])->toStartWith('lpl_');
});

it('muestra las últimas cinco filas de verdad, como se van a ver, y cuántas trae cada plazo', function () {
    foreach ([400, 100, 60, 20, 10, 5] as $n => $days) {
        $lead = $this->lead(['value_ws' => 1000000 + $n], $this->person("Persona {$n}", null, "p{$n}@example.com"));
        DB::table('leads')->where('id', $lead->id)->update(['created_at' => now()->subDays($days)]);
    }
    $res = $this->getJson("{$this->url}/preview?subject=leads")->assertOk();
    $titles = array_column($res->json('columns'), 'title', 'key');
    $rows = array_map(fn (array $row): array => array_combine(array_keys($titles), $row), $res->json('rows'));
    // En el orden de la hoja: lo más nuevo, abajo.
    expect(array_column($rows, 'name'))->toBe(['Persona 1', 'Persona 2', 'Persona 3', 'Persona 4', 'Persona 5'])
        ->and($rows[4])->toMatchArray(['created_at' => '05/02/2027 10:00', 'stage' => 'Nuevo', 'value' => '1.000.005', 'origin' => 'WhatsApp'])
        ->and($titles)->toMatchArray(['stage' => 'Etapa', 'value' => 'Valor'])->and($titles)->not->toHaveKey('code')
        ->and($res->json('counts'))->toBe(['0' => 0, '30' => 3, '90' => 4, '365' => 5])->and($res->json('past_max'))->toBe(ExportQueue::PAST_MAX)
        ->and($res->json('file'))->toBe('Pinturas La 14 · Clientes interesados')
        ->and($res->json('codes'))->toHaveCount(5)->and($res->json('codes.4'))->toBe($lead->publicId())
        ->and($this->sheets->calls)->toBe([]);   // sin llamar a Google

    // Las elegidas de fábrica alcanzan para usarla sin tocar nada.
    expect(array_column(array_filter($res->json('columns'), fn (array $c): bool => $c['chosen']), 'key'))->toContain('created_at', 'name', 'phone', 'stage', 'value', 'owner', 'origin');
});

it('sin datos todavía, la vista previa trae las columnas y ninguna fila', function (string $subject) {
    $res = $this->getJson("{$this->url}/preview?subject={$subject}")->assertOk()->assertJsonPath('rows', [])->assertJsonPath('codes', []);
    expect($res->json('columns'))->not->toBe([])->and(array_sum($res->json('counts')))->toBe(0);
})->with(['leads', 'sales', 'appointments', 'charges', 'contacts']);

it('en las citas, «desde ahora» cuenta también las que ya están agendadas', function () {
    $this->visit();
    $this->visit(more: ['starts_at' => now()->subDays(50), 'ends_at' => now()->subDays(50)->addHour(), 'created_at' => now()->subDays(60)]);
    expect($this->getJson("{$this->url}/preview?subject=appointments")->assertOk()->json('counts'))->toBe(['0' => 1, '30' => 1, '90' => 2, '365' => 2]);
});

it('empieza en una hoja nueva con lo de fábrica, y en una que ya existe hace su propia pestaña', function () {
    $this->lead();
    $export = $this->postJson($this->url, ['subject' => 'leads', 'days' => 30])->assertCreated()->json('data');
    expect($export)->toMatchArray(['subject' => 'leads', 'what' => 'Clientes interesados', 'status' => 'on', 'problem' => null, 'rows' => 0, 'progress' => ['done' => 0, 'total' => null], 'tab' => 'Clientes interesados'])
        ->and($export['file']['name'])->toBe('Pinturas La 14 · Clientes interesados')->and($export['url'])->toStartWith('https://docs.google.com/spreadsheets/d/'.$export['file']['id'].'/edit#gid=')
        ->and(array_column($export['columns'], 'key'))->not->toContain('code');
    $link = ($this->link)($export['id']);
    Queue::assertPushed(WriteSheet::class, fn (WriteSheet $j) => $j->linkId === $link->id);
    $this->write($link);
    expect($this->getJson($this->url)->assertOk()->json('data.0'))->toMatchArray(['rows' => 1, 'progress' => null, 'written_at' => now()->toIso8601String()]);

    // En una de la persona, con sus columnas en el orden que eligió: su tabla no se toca.
    $file = $this->sheets->file('Mi negocio', ['Lo mío' => [['Nota'], ['No tocar']]]);
    $sales = $this->postJson($this->url, ['subject' => 'contacts', 'days' => 0, 'columns' => ['email', 'name'], 'file_id' => $file])->assertCreated()->json('data');
    expect($sales['file'])->toBe(['id' => $file, 'name' => 'Mi negocio'])->and(array_column($sales['columns'], 'key'))->toBe(['email', 'name'])
        ->and($this->sheet(($this->link)($sales['id'])))->toBe([['Código', 'Correo', 'Nombre']])->and($this->sheets->read($file))->toBe([['Nota'], ['No tocar']]);

    expect(DB::table('audit_logs')->where('action', 'sheets.export_created')->count())->toBe(2);
});

it('de un embudo o de un formulario guarda solo lo suyo, y lo que no existe lo dice', function () {
    [$sales, $works] = $this->in(fn () => [$this->pipeline(), LeadPipeline::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Obras', 'stages' => $this->pipeline()->stages])]);
    $this->lead(contact: $this->person('Ana'));
    $this->lead(['pipeline_id' => $works->id], $this->person('Luis', null, 'luis@example.com'));
    $export = $this->postJson($this->url, ['subject' => 'leads', 'days' => 30, 'pipeline_id' => $works->publicId(), 'columns' => ['name']])->assertCreated()->json('data');
    expect($export['what'])->toBe('Obras')->and($export['pipeline_id'])->toBe($works->publicId());
    expect(array_column($this->lines($this->write(($this->link)($export['id']))), 'Nombre'))->toBe(['Luis']);

    $form = $this->in(fn () => SiteForm::query()->create(['workspace_id' => $this->ws->id, 'site_id' => '01J00000000000000000000001', 'form_plugin' => 'wpforms', 'form_id' => '12', 'name' => 'Cotización',
        'questions' => [['key' => 'medida', 'label' => 'Qué medida necesitas']]]));
    $preview = $this->getJson("{$this->url}/preview?subject=form&form=site&form_id={$form->publicId()}")->assertOk();
    expect($preview->json('what'))->toBe('Cotización')->and(array_column($preview->json('columns'), 'title'))->toContain('Qué medida necesitas');
    $this->postJson($this->url, ['subject' => 'form', 'days' => 0, 'form' => 'site', 'form_id' => $form->publicId()])->assertCreated()->assertJsonPath('data.form', 'site')->assertJsonPath('data.form_id', $form->publicId());

    foreach ([['subject' => 'nada'], ['subject' => 'leads', 'pipeline_id' => 'lpl_01J00000000000000000000009'], ['subject' => 'form'], ['subject' => 'form', 'form' => 'site', 'form_id' => 'sf_01J00000000000000000000009'],
        ['subject' => 'form', 'form' => 'ad', 'form_id' => 'las_01J00000000000000000000009'], ['subject' => 'leads', 'columns' => []], ['subject' => 'leads', 'columns' => ['inventada']], ['subject' => 'leads', 'days' => 7]] as $bad) {
        $this->postJson($this->url, $bad + ['days' => 0])->assertUnprocessable();
    }
    expect(SheetLink::withoutWorkspaceScope()->count())->toBe(2);
});

it('si Google no deja crear la hoja lo dice y no queda nada a medias; y hay un tope de hojas', function () {
    $this->sheets->fail('forbidden');
    $this->postJson($this->url, ['subject' => 'leads', 'days' => 0])->assertUnprocessable()->assertJsonPath('reason', 'forbidden');
    expect(SheetLink::withoutWorkspaceScope()->count())->toBe(0);

    $this->in(fn () => array_map(fn (int $n) => SheetLink::query()->create(['workspace_id' => $this->ws->id, 'use' => 'export', 'subject' => 'contacts', 'file_id' => "hoja_numero_{$n}", 'file_name' => 'X', 'tab_id' => 0, 'tab_name' => 'X',
        'columns' => [], 'status' => 'off']), range(1, SaveToSheet::MAX)));
    $before = count($this->sheets->calls);
    $this->postJson($this->url, ['subject' => 'leads', 'days' => 0])->assertUnprocessable()->assertJsonFragment(['message' => 'Ya guardas 20 cosas en hojas, que es el máximo. Deja de guardar una para agregar otra.']);
    expect($this->sheets->calls)->toHaveCount($before)->and($this->getJson($this->url)->json('max'))->toBe(SaveToSheet::MAX);
});

it('pausar deja de escribir y seguir trae lo que pasó mientras tanto', function () {
    $lead = $this->lead(contact: $this->person('Ana'));
    $link = $this->write($this->keep(columns: ['name', 'stage'], days: 30));
    $this->patchJson("{$this->url}/{$link->publicId()}", ['status' => 'off'])->assertOk()->assertJsonPath('data.status', 'off')->assertJsonPath('data.rows', 1);
    $this->changed($lead, ['stage' => 'quoted']);
    $this->lead(contact: $this->person('Luis', null, 'luis@example.com'));
    $this->write($link);
    expect(array_map(array_values(...), $this->lines($link)))->toBe([[$lead->publicId(), 'Ana', 'Nuevo']]);

    $this->patchJson("{$this->url}/{$link->publicId()}", ['status' => 'on'])->assertOk()->assertJsonPath('data.status', 'on');
    $this->write($link);
    expect(array_map(fn (array $l): array => [$l['Nombre'], $l['Etapa']], $this->lines($link)))->toBe([['Ana', 'Cotizado'], ['Luis', 'Nuevo']])
        ->and(DB::table('audit_logs')->whereIn('action', ['sheets.export_paused', 'sheets.export_resumed'])->count())->toBe(2);
});

it('lo que hace la persona manda sobre la vuelta que va por la mitad', function () {
    $this->lead();
    $link = $this->keep(days: 30);
    // La pausa mientras se escribe, y Google falla en ese momento: ni se vuelve a prender ni sale un aviso.
    $this->sheets->before('change', function () use ($link): void {
        $this->patchJson("{$this->url}/{$link->publicId()}", ['status' => 'off'])->assertOk();
        $this->sheets->fail('gone');
    });
    expect($this->write($link))->toMatchArray(['status' => 'off', 'problem' => null]);

    // Rota, la vuelta la encuentra bien justo cuando la persona la pausa.
    DB::table('sheet_links')->where('id', $link->id)->update(['status' => 'broken', 'problem' => 'gone']);
    $this->sheets->before('change', fn () => $this->patchJson("{$this->url}/{$link->publicId()}", ['status' => 'off'])->assertOk());
    expect($this->write($link))->toMatchArray(['status' => 'off', 'problem' => null]);
});

it('agrega una columna al final, después de las de la persona, y la llena; la que quita se queda allá y vuelve si la elige otra vez', function () {
    $lead = $this->lead(contact: $this->person('Ana'));
    $link = $this->write($this->keep(columns: ['name', 'stage'], days: 30));
    $this->sheets->edit($link->file_id, $link->tab_id, fn (array $rows): array => [[...$rows[0], 'Mis notas'], [...$rows[1], 'Llamar el lunes']]);

    $res = $this->patchJson("{$this->url}/{$link->publicId()}", ['columns' => ['name', 'value']])->assertOk();
    expect(array_column($res->json('data.columns'), 'key'))->toBe(['name', 'value']);
    $this->changed($lead, ['stage' => 'quoted']);
    $this->write($link);
    // «Etapa» ya no se corrige: es de la persona.
    expect($this->lines($link))->toBe([['Código' => $lead->publicId(), 'Nombre' => 'Ana', 'Etapa' => 'Nuevo', 'Mis notas' => 'Llamar el lunes', 'Valor' => '250000']]);

    $this->patchJson("{$this->url}/{$link->publicId()}", ['columns' => ['name', 'stage', 'value']])->assertOk();
    $this->write($link);
    expect($this->lines($link))->toBe([['Código' => $lead->publicId(), 'Nombre' => 'Ana', 'Etapa' => 'Cotizado', 'Mis notas' => 'Llamar el lunes', 'Valor' => '250000']]);

    $this->patchJson("{$this->url}/{$link->publicId()}", ['columns' => []])->assertUnprocessable();
    $this->patchJson("{$this->url}/{$link->publicId()}", [])->assertUnprocessable();
});

it('una columna nueva que se llama como una de la persona no la pisa', function () {
    $this->lead(contact: $this->person('Ana'));
    $link = $this->write($this->keep(columns: ['name'], days: 30));
    $this->sheets->edit($link->file_id, $link->tab_id, fn (array $rows): array => [[...$rows[0], 'Etapa'], [...$rows[1], 'la mía']]);
    $this->patchJson("{$this->url}/{$link->publicId()}", ['columns' => ['name', 'stage']])->assertOk()->assertJsonPath('data.columns.1.title', 'Etapa 2');
    $this->write($link);
    expect($this->lines($link)[0])->toMatchArray(['Etapa' => 'la mía', 'Etapa 2' => 'Nuevo']);
});

it('dice qué pasó y lo arregla: vuelve a poner la columna, sigue sin ella o hace otra pestaña', function () {
    $lead = $this->lead(contact: $this->person('Ana'));
    $link = $this->write($this->keep(columns: ['name', 'stage', 'value'], days: 30));
    $without = fn (int $column) => $this->sheets->edit($link->file_id, $link->tab_id, fn (array $rows): array => array_map(fn (array $r): array => array_values(array_diff_key($r, [$column => 1])), $rows));
    $break = function () use ($link, $lead): array {
        $this->changed($lead, ['value_ws' => random_int(1000, 9_000_000)]);
        $this->write($link);

        return $this->getJson($this->url)->json('data.0');
    };

    $without(2);
    $broken = $break();
    expect($broken['status'])->toBe('broken')->and($broken['problem'])->toBe(['reason' => 'column_missing', 'text' => 'Falta la columna «Etapa»: la borraron o le cambiaron el título.', 'fixes' => ['column', 'drop']]);
    $this->postJson("{$this->url}/{$link->publicId()}/fix", ['fix' => 'column'])->assertOk()->assertJsonPath('done', 'column')->assertJsonPath('data.status', 'on')->assertJsonPath('data.problem', null);
    $this->write($link);
    expect($this->sheet($link)[0])->toBe(['Código', 'Nombre', 'Valor', 'Etapa'])->and($this->lines($link)[0]['Etapa'])->toBe('Nuevo');

    // Sin ella, y una que ya está bien se queda como está aunque toquen el botón dos veces.
    $without(3);
    $break();
    foreach (['drop', 'tab'] as $twice) {
        $this->postJson("{$this->url}/{$link->publicId()}/fix", ['fix' => $twice])->assertOk()->assertJsonPath('done', $twice === 'drop' ? 'drop' : 'retry');
    }
    expect(array_column($this->getJson($this->url)->json('data.0.columns'), 'key'))->toBe(['name', 'value'])->and($this->write($link)->status)->toBe('on');

    // Sin la columna del código no hay cómo encontrar las filas: una pestaña nueva en el mismo archivo, con todo.
    $without(0);
    expect($break()['problem']['fixes'])->toBe(['column']);
    $this->postJson("{$this->url}/{$link->publicId()}/fix", ['fix' => 'column'])->assertOk()->assertJsonPath('done', 'tab');
    $moved = $this->write($link);
    expect($moved->file_id)->toBe($link->file_id)->and($moved->tab_id)->not->toBe($link->tab_id)->and($this->lines($moved))->toHaveCount(1)
        ->and(DB::table('audit_logs')->where('action', 'sheets.export_fixed')->count())->toBe(3);
});

it('sin la pestaña o sin el archivo sigue en otra, con todo lo que ya tenía menos lo que la persona quitó', function () {
    $people = array_map(fn (int $n) => $this->lead(contact: $this->person("Persona {$n}", null, "p{$n}@example.com")), range(1, 3));
    $link = $this->write($this->keep(columns: ['name', 'stage'], days: 30));
    $this->sheets->edit($link->file_id, $link->tab_id, fn (array $rows): array => array_values(array_filter($rows, fn (array $r): bool => $r[1] !== 'Persona 2')));
    $this->changed($people[1], ['stage' => 'quoted']);
    $this->write($link);

    $this->sheets->removeTab($link->file_id, $link->tab_name);
    $this->changed($people[0], ['stage' => 'quoted']);
    expect($this->write($link)->problem)->toBe('tab');
    $this->postJson("{$this->url}/{$link->publicId()}/fix", ['fix' => 'tab'])->assertOk()->assertJsonPath('done', 'tab');
    expect(array_column($this->lines($this->write($link)), 'Nombre'))->toBe(['Persona 1', 'Persona 3']);

    $this->sheets->removeFile($link->file_id);
    $this->changed($people[0], ['stage' => 'new']);
    expect($this->write($link)->problem)->toBe('gone');
    // Todavía no está: lo dice y todo sigue como estaba.
    $this->postJson("{$this->url}/{$link->publicId()}/fix", ['fix' => 'retry'])->assertUnprocessable()->assertJsonPath('reason', 'gone');
    expect($this->write($link))->toMatchArray(['status' => 'broken', 'problem' => 'gone']);
    $this->postJson("{$this->url}/{$link->publicId()}/fix", ['fix' => 'new'])->assertOk()->assertJsonPath('done', 'new');
    $new = $this->write($link);
    expect($new->file_id)->not->toBe($link->file_id)->and(array_column($this->lines($new), 'Nombre'))->toBe(['Persona 1', 'Persona 3']);

    $this->sheets->removeFile($new->file_id);
    $this->changed($people[0], ['stage' => 'quoted']);
    $this->write($link);
    $mine = $this->sheets->file('Mi negocio', ['Lo mío' => [['Nota']]]);
    $this->postJson("{$this->url}/{$link->publicId()}/fix", ['fix' => 'file'])->assertUnprocessable();
    $this->postJson("{$this->url}/{$link->publicId()}/fix", ['fix' => 'file', 'file_id' => $mine])->assertOk()->assertJsonPath('data.file.name', 'Mi negocio');
    expect(array_column($this->lines($this->write($link)), 'Nombre'))->toBe(['Persona 1', 'Persona 3'])->and($this->sheets->read($mine))->toBe([['Nota']]);
});

it('una hoja llena sigue en otra: la vieja corrige lo suyo y lo nuevo entra en la nueva', function () {
    // Con la misma hora en todo, Ana entraría en las dos si no se mirara la que se llenó.
    $ana = $this->lead(contact: $this->person('Ana'));
    $link = $this->write($this->keep(columns: ['name', 'stage'], days: 30));
    // Como si ya tuviera el tope.
    DB::table('sheet_rows')->insert(array_map(fn (int $n): array => ['workspace_id' => $this->ws->id, 'link_id' => $link->id, 'record' => 'lead', 'record_id' => sprintf('01J%023d', $n), 'state' => 'gone', 'pending' => 0], range(1, 4)));
    $full = new ReflectionClassConstant(SheetWriter::class, 'TAB_ROWS');
    expect($full->getValue())->toBe(50_000);
    DB::table('sheet_links')->where('id', $link->id)->update(['status' => 'broken', 'problem' => 'full']);
    $luis = $this->lead(contact: $this->person('Luis', null, 'luis@example.com'));
    expect($this->getJson($this->url)->json('data.0.problem'))->toBe(['reason' => 'full', 'text' => 'Ya tiene 50.000 filas y se pondría muy lenta.', 'fixes' => ['continue']]);

    $res = $this->postJson("{$this->url}/{$link->publicId()}/fix", ['fix' => 'continue'])->assertOk()->assertJsonPath('done', 'continue');
    $next = ($this->link)($res->json('data.id'));
    expect($next->id)->not->toBe($link->id)->and($next->file_id)->not->toBe($link->file_id);
    // Tocarlo otra vez no hace una tercera.
    $this->postJson("{$this->url}/{$link->publicId()}/fix", ['fix' => 'continue'])->assertOk();
    expect(SheetLink::withoutWorkspaceScope()->count())->toBe(2);

    $this->changed($ana, ['stage' => 'quoted']);
    $this->lead(contact: $this->person('Zoe', null, 'zoe@example.com'));
    [$old, $next] = [$this->write($link), $this->write($next)];
    expect($this->lines($old))->toHaveCount(1)->and($this->lines($old)[0])->toMatchArray(['Nombre' => 'Ana', 'Etapa' => 'Cotizado'])
        ->and(array_column($this->lines($next), 'Nombre'))->toBe(['Luis', 'Zoe'])
        ->and(collect($this->getJson($this->url)->json('data'))->firstWhere('id', $link->publicId())['closed'])->toBeTrue();
    $this->changed($luis, ['stage' => 'quoted']);
    expect(DB::table('sheet_rows')->where('link_id', $link->id)->where('record_id', $luis->id)->exists())->toBeFalse();
});

it('dejar de guardar deja la hoja como está y la app la olvida', function () {
    $this->lead(contact: $this->person('Ana'));
    $link = $this->write($this->keep(columns: ['name'], days: 30));
    $this->deleteJson("{$this->url}/{$link->publicId()}")->assertOk()->assertJson(['left' => []]);
    expect(SheetLink::withoutWorkspaceScope()->count())->toBe(0)->and(SheetRow::withoutWorkspaceScope()->count())->toBe(0)->and(array_column($this->lines($link), 'Nombre'))->toBe(['Ana'])
        ->and(DB::table('audit_logs')->where('action', 'sheets.export_stopped')->count())->toBe(1);
    $this->lead(contact: $this->person('Luis', null, 'luis@example.com'));
    expect(SheetRow::withoutWorkspaceScope()->count())->toBe(0);
    $this->deleteJson("{$this->url}/{$link->publicId()}")->assertNotFound();
});

it('al dejar de guardar vacía antes la fila de quien pidió que borraran sus datos, y si no puede dice cuál es', function () {
    [$ana, $luis] = [$this->person('Ana'), $this->person('Luis', null, 'luis@example.com')];
    $leads = [$this->lead(contact: $ana), $this->lead(contact: $luis)];
    $links = [$this->write($this->keep(columns: ['name'], days: 30)), $this->write($this->keep(columns: ['name'], days: 30))];
    $this->in(fn () => ExportQueue::forgetPerson($this->ws->id, [$ana->id]));
    $this->deleteJson("{$this->url}/{$links[0]->publicId()}")->assertOk()->assertJson(['left' => []]);
    expect(array_column($this->lines($links[0]), 'Nombre'))->not->toContain('Ana');

    $this->sheets->fail('forbidden', 5);
    $this->deleteJson("{$this->url}/{$links[1]->publicId()}")->assertOk()->assertJson(['left' => [$leads[0]->publicId()]]);
});

it('mientras se está escribiendo, cambiar la hoja espera y, si tarda, lo dice', function () {
    $link = $this->write($this->keep(columns: ['name'], days: 30));
    $lock = ExportLock::of($link);
    expect($lock->get())->toBeTrue();
    Sleep::fake();
    $this->patchJson("{$this->url}/{$link->publicId()}", ['columns' => ['name', 'stage']])->assertStatus(409)->assertJsonFragment(['message' => 'Estamos escribiendo en esa hoja en este momento. Intenta otra vez en unos segundos.']);
    $lock->release();
    $this->patchJson("{$this->url}/{$link->publicId()}", ['columns' => ['name', 'stage']])->assertOk();
});

it('solo quien administra el negocio ve y cambia sus hojas', function () {
    $link = $this->keep(days: 30);
    $calls = count($this->sheets->calls);
    foreach ([WorkspaceRole::Marketing, WorkspaceRole::Agent] as $role) {
        $this->actingAs($this->addMember($this->ws, $role, true));
        foreach (['', '/choices', '/preview?subject=leads'] as $path) {
            $this->getJson($this->url.$path)->assertForbidden();
        }
        $this->postJson($this->url, ['subject' => 'leads', 'days' => 0])->assertForbidden();
        $this->patchJson("{$this->url}/{$link->publicId()}", ['status' => 'off'])->assertForbidden();
        $this->postJson("{$this->url}/{$link->publicId()}/fix", ['fix' => 'retry'])->assertForbidden();
        $this->deleteJson("{$this->url}/{$link->publicId()}")->assertForbidden();
        $this->postJson("{$this->api}/sheets/picker")->assertForbidden();
    }
    $this->actingAs($this->addMember($this->ws, WorkspaceRole::Admin, true))->getJson($this->url)->assertOk()->assertJsonCount(1, 'data');
    expect($this->sheets->calls)->toHaveCount($calls)->and(SheetLink::withoutWorkspaceScope()->value('status'))->toBe('on');
});
