<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Services\Leads\Brief\LeadBrief;
use App\Domain\Services\Leads\Import\CheckLeads;
use App\Domain\Services\Leads\Import\Choices;
use App\Domain\Services\Leads\Import\IssueFile;
use App\Domain\Services\Leads\Import\SheetFacts;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadActivity;
use App\Domain\Services\Leads\Models\LeadImportRow;
use App\Domain\Services\Leads\Models\LeadPipeline;
use App\Domain\Services\Leads\Support\Pipelines;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Pii\BlindIndex;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/../LeadsHelpers.php';
require_once __DIR__.'/ImportFiles.php';
require_once __DIR__.'/ImportRuns.php';

/* Traer el embudo de otro programa de verdad (0.92.0): lo que queda guardado, sin repetir ni perder nada si se corta. */

beforeEach(function () {
    $this->travelTo('2026-12-24 15:00:00'); // las 10 a. m. en Bogotá
    Storage::fake('local');
    leadsSetUp($this);
});

function broughtNote($test, Lead $lead): ?string
{
    return leadsRun($test, fn () => ($note = LeadActivity::query()->where('lead_id', $lead->id)->where('kind', 'note')->first()) !== null ? decrypt($note->data['body']) : null);
}

it('trae cada venta con su persona, su etapa, su valor, sus fechas, quién la atiende y su historia', function () {
    $paola = $this->addMember($this->ws, WorkspaceRole::Agent);
    $paola->forceFill(['name' => 'Paola Mejía'])->save();
    [$headers, $rows] = importSample('kommo');
    $import = importBring($this, importDraft($this, sheetCsv([$headers, ...$rows]), 'kommo'));

    expect($import->status)->toBe('completed')->and($import->totals)->toMatchArray(['rows' => 3, 'open' => 1, 'won' => 1, 'lost' => 1, 'new_people' => 3, 'known_people' => 0, 'rejected' => 0]);
    $ana = broughtLead($this, '+573001234567');
    expect($ana->stage)->toBe('proposal')->and($ana->isOpen())->toBeTrue()->and((float) $ana->value_ws)->toBe(3200000.0)->and($ana->owner_id)->toBe($paola->id)->and($ana->origin)->toBe('import')->and($ana->source)->toBe(['channel' => 'import', 'from' => 'kommo'])
        ->and($ana->created_at->toIso8601String())->toBe('2026-11-02T14:15:00+00:00')->and($ana->last_activity_at->toIso8601String())->toBe('2026-11-20T15:00:00+00:00')
        ->and($ana->first_response_at->equalTo($ana->created_at))->toBeTrue()->and($ana->stage_changed_at->toIso8601String())->toBe('2026-12-24T15:00:00+00:00')
        ->and($ana->score)->toBe(0)->and($ana->temperature)->toBe('cold')->and($ana->imported_at->toIso8601String())->toBe('2026-12-24T15:00:00+00:00')->and($ana->import_id)->toBe($import->id)
        ->and($ana->next_step_at)->toBeNull(); // la tarea era de hace un mes
    expect(LeadBrief::value($ana->brief, 'need'))->toBe('Pintura fachada')
        ->and(broughtNote($this, $ana))->toBe("Empresa: Casa Ruiz\nPróximo paso que tenía: 30/11/2026\nMarca del carro: Mazda");
    $contact = leadsRun($this, fn () => $ana->contact);
    expect($contact->displayName())->toBe('Ana Ruiz')->and($contact->phone)->toBe('+573001234567')->and($contact->email)->toBe('ana@ejemplo.co')->and($contact->country)->toBe('CO')->and($contact->tags)->toBe(['feria', 'vip'])
        ->and($contact->lifecycle_stage)->toBe('lead')->and($contact->last_seen_at)->toBeNull()->and($contact->first_seen_at->toIso8601String())->toBe('2026-11-02T14:15:00+00:00')
        ->and(DB::table('contact_consents')->count())->toBe(0)
        ->and($contact->name_prefix_bidx)->not->toBeEmpty();

    $luis = broughtLead($this, '+573109876543');
    expect($luis->won_at->toIso8601String())->toBe('2026-10-25T15:00:00+00:00')->and($luis->stage)->toBe('won')->and($luis->owner_id)->toBeNull()->and(broughtNote($this, $luis))->toBe('La atendía: Carlos Peña');
    $marta = broughtLead($this, '+573201112233');
    expect($marta->lost_at->toIso8601String())->toBe('2026-09-05T15:00:00+00:00')->and($marta->value_ws)->toBeNull(); // un cero de allá es «sin valor»
    expect(leadsActivities($this, $ana)->map(fn ($a) => [$a->kind, $a->actor, $a->created_at->toDateString()])->all())->toBe([['created', 'system', '2026-11-02'], ['imported', 'system', '2026-12-24'], ['note', 'system', '2026-12-24']])
        ->and(leadsActivities($this, $ana)[1]->data)->toBe(['import' => $import->publicId(), 'from' => 'kommo', 'ref' => '18332001', 'pipeline' => 'Ventas', 'stage' => 'Cotizado']);
    // Al terminar no queda el archivo.
    expect(Storage::disk('local')->allFiles("imports/{$this->ws->id}"))->toBe([]);
});

it('la historia de cada venta queda con sus fechas de allá, y nunca con una que el archivo no dice', function () {
    $row = fn (string $name, string $phone, string $state, string $created, string $closed, string $reason = ''): array => ['Nombre' => $name, 'Celular' => $phone, 'Estado' => $state, 'Fecha' => $created, 'Cierre' => $closed, 'Motivo de pérdida' => $reason];
    $import = importBring($this, importDraft($this, [
        $row('Ana', '3001234567', 'Ganado', '02/03/2026', '25/03/2026'), $row('Luis', '3109876543', 'Perdido', '04/05/2026', '20/05/2026', 'Muy caro'),
        $row('Eva', '3021112233', 'Perdido', '', '', 'No respondió'), $row('Rosa', '3042223344', 'Nuevo', '25/11/2026', ''), $row('Iván', '3053334455', 'Nuevo', '', ''),
    ], 'kommo'));
    $history = fn (string $phone) => leadsActivities($this, broughtLead($this, $phone))->map(fn (LeadActivity $a) => [$a->created_at->toDateString(), $a->kind, $a->data['outcome'] ?? null, $a->data['reason'] ?? null])->sort()->values()->all();

    expect($history('+573001234567'))->toBe([['2026-03-02', 'created', null, null], ['2026-03-25', 'imported', 'won', null], ['2026-12-24', 'imported', null, null]])
        ->and($history('+573109876543'))->toBe([['2026-05-04', 'created', null, null], ['2026-05-20', 'imported', 'lost', 'Muy caro'], ['2026-12-24', 'imported', null, null]])
        // Sin fechas, el motivo queda en la línea del día en que llegó.
        ->and($history('+573021112233'))->toBe([['2026-12-24', 'imported', null, 'No respondió']])
        ->and($history('+573042223344'))->toBe([['2026-11-25', 'created', null, null], ['2026-12-24', 'imported', null, null]])
        ->and($history('+573053334455'))->toBe([['2026-12-24', 'imported', null, null]]);
    $luis = leadsActivities($this, broughtLead($this, '+573109876543'));
    expect($luis->firstWhere('kind', 'created')->data)->toMatchArray(['origin' => 'import', 'from' => 'kommo'])->and($luis->firstWhere('data.outcome', 'lost')->data)->toBe(['import' => $import->publicId(), 'from' => 'kommo', 'outcome' => 'lost', 'reason' => 'Muy caro']);

    // Y al deshacer, esa historia no se toma por algo que alguien hizo aquí.
    expect(importUndo($this, $import)->undo)->toMatchArray(['leads' => 5, 'kept_leads' => 0]);
});

it('trae el embudo de cada programa', function (string $from, int $created) {
    importRates(['2026-07-01' => 4000]);
    DB::table('fx_rates')->insert(['date' => '2026-07-01', 'base' => 'USD', 'quote' => 'BRL', 'rate' => 5, 'source' => 'prueba', 'fetched_at' => now()]);
    [$headers, $rows] = importSample($from);
    $people = in_array($from, ['zoho', 'clientify'], true) ? [['Nombre' => 'Ana Ruiz', 'Teléfono' => '3001234567'], ['Nombre' => 'Luis Díaz', 'Teléfono' => '3109876543']] : null;
    $import = importBring($this, importDraft($this, sheetCsv([$headers, ...$rows]), strtok($from, '-'), $people, fn (Choices $c) => $c->order ??= 'dmy'));

    expect($import->status)->toBe('completed')->and($import->totals['open'] + $import->totals['won'] + $import->totals['lost'])->toBe($created)->and($import->totals['rejected'])->toBe(0)
        ->and(leadsAll($this))->toHaveCount($created);
})->with([['kommo', 3], ['hubspot', 2], ['pipedrive', 3], ['pipedrive-pt', 2], ['zoho', 2], ['bitrix24', 2], ['clientify', 2], ['excel', 3]]);

it('a quien ya está le llena lo que le falta y no le pisa nada; su permiso no cambia', function () {
    $ana = leadsContact($this, ['first_name' => 'Ana', 'last_name' => 'Ruiz', 'city' => 'Bogotá', 'email' => 'ana@ejemplo.co', 'tags' => ['cliente'], 'last_seen_at' => now()->subDay()]);
    $luis = leadsContact($this, ['first_name' => 'Lucho ⚽', 'last_name' => null, 'name_source' => 'whatsapp_profile', 'email' => null, 'email_bidx' => null, 'city' => null, 'phone' => '+573109876543', 'phone_bidx' => BlindIndex::phone($this->ws->id, '+573109876543')]);
    importBring($this, importDraft($this, [
        ['Nombre' => 'Ana María Ruiz Gómez', 'Celular' => '3001234567', 'Correo' => 'ANA@ejemplo.co', 'Ciudad' => 'Cali', 'Etiquetas' => 'vip', 'Estado' => 'Ganado', 'Fecha' => '02/11/2026'],
        ['Nombre' => 'Luis Díaz', 'Celular' => '310 987 6543', 'Correo' => 'luis@ejemplo.co', 'Ciudad' => 'Cali', 'Etiquetas' => '', 'Estado' => 'Ganado', 'Fecha' => '02/11/2026'],
    ]));

    [$a, $l] = leadsRun($this, fn () => [$ana->fresh(), $luis->fresh()]);
    expect([$a->displayName(), $a->city, $a->phone, $a->tags])->toBe(['Ana Ruiz', 'Bogotá', '+573001234567', ['cliente', 'vip']])->and($a->last_seen_at->equalTo($ana->last_seen_at))->toBeTrue()
        ->and([$l->displayName(), $l->getAttribute('name_source'), $l->city, $l->email])->toBe(['Luis Díaz', null, 'Cali', 'luis@ejemplo.co'])
        ->and(leadsRun($this, fn () => Contact::query()->count()))->toBe(2)
        ->and(leadsRun($this, fn () => LeadImportRow::query()->where('contact_id', $ana->id)->sole()->filled))->toMatchArray(['contact' => ['phone' => [null, '+573001234567']], 'tags' => ['vip']]);
});

it('si ya tenía una venta abierta, le llena lo que no tenía y la deja en su etapa', function () {
    $ana = leadsContact($this, ['phone' => '+573001234567', 'phone_bidx' => BlindIndex::phone($this->ws->id, '+573001234567')]);
    $lead = leadsRun($this, fn () => Lead::query()->create(['workspace_id' => $this->ws->id, 'pipeline_id' => Pipelines::default($this->ws->id)->id, 'contact_id' => $ana->id, 'stage' => 'contacted', 'origin' => 'whatsapp', 'service' => 'Pintura', 'last_activity_at' => now()->subDays(2)]));
    $import = importBring($this, importDraft($this, [['Nombre' => 'Ana Ruiz', 'Celular' => '3001234567', 'Producto' => 'Portón', 'Valor' => '900.000', 'Etapa' => 'Cotizado', 'Fecha' => '02/11/2026', 'Observaciones' => 'Lo quiere gris']]));

    $lead = leadsRun($this, fn () => $lead->fresh());
    expect($import->totals)->toMatchArray(['completed' => 1, 'open' => 0, 'new_people' => 0, 'known_people' => 1])
        ->and([$lead->stage, $lead->service, (float) $lead->value_ws, $lead->origin, $lead->imported_at])->toBe(['contacted', 'Pintura', 900000.0, 'whatsapp', null])->and($lead->last_activity_at->toDateString())->toBe('2026-12-22')
        ->and(broughtNote($this, $lead))->toBe("Lo que decía tu hoja de cálculo de esta venta:\nEtapa: Cotizado\nValor: \$900.000\nCreada: 02/11/2026\nServicio: Portón\n\nLo quiere gris")
        ->and(leadsAll($this))->toHaveCount(1);
});

it('las otras abiertas de la misma persona quedan escritas en la más reciente', function () {
    $import = importBring($this, importDraft($this, [
        ['Negocio' => 'Portón', 'Contacto' => 'Ana Ruiz', 'Celular' => '3001234567', 'Etapa' => 'Nuevo', 'Valor' => '500000', 'Fecha' => '02/11/2026'],
        ['Negocio' => 'Reja', 'Contacto' => 'Ana Ruiz', 'Celular' => '3001234567', 'Etapa' => 'Cotizado', 'Valor' => '700000', 'Fecha' => '15/11/2026'],
    ]));

    $lead = leadsOne($this);
    expect($import->totals)->toMatchArray(['open' => 1, 'joined' => 1, 'new_people' => 1])->and((float) $lead->value_ws)->toBe(700000.0)
        ->and(broughtNote($this, $lead))->toBe("Otra venta abierta de esta persona en tu hoja de cálculo:\nVenta: Portón\nEtapa: Nuevo\nValor: \$500.000\nCreada: 02/11/2026")
        ->and($import->errors)->toBe([['row' => '2', 'kind' => 'joined', 'message' => 'Esta persona trae otra venta abierta más reciente: esta quedó escrita en ella.']]);
});

it('crea las etapas y el embudo que se eligieron, una vez', function () {
    $import = importBring($this, importDraft($this, [
        ['Embudo' => 'Obras', 'Etapa' => 'Visita técnica', 'Nombre' => 'Ana Ruiz', 'Celular' => '3001234567', 'Fecha' => '02/11/2026'],
        ['Embudo' => 'Cursos', 'Etapa' => 'Matrícula', 'Nombre' => 'Luis Díaz', 'Celular' => '3109876543', 'Fecha' => '02/11/2026'],
    ], change: function (Choices $c): void {
        $c->pipelines[0]['to'] = leadsRun(test(), fn () => Pipelines::default(test()->ws->id)->publicId());
    }));

    [$main, $new] = leadsRun($this, fn () => [Pipelines::default($this->ws->id), LeadPipeline::query()->where('name', 'Cursos')->sole()]);
    expect(array_column($new->stages, 'label'))->toBe(['Matrícula', 'Ganado', 'Perdido'])->and($main->stage('visita_tecnica'))->not->toBeNull()
        ->and($import->created_stages)->toBe(['pipelines' => [$new->id], 'stages' => [['pipeline' => $main->id, 'key' => 'visita_tecnica', 'label' => 'Visita técnica']]])
        ->and(broughtLead($this, '+573001234567')->only(['pipeline_id', 'stage']))->toBe(['pipeline_id' => $main->id, 'stage' => 'visita_tecnica'])
        ->and(broughtLead($this, '+573109876543')->only(['pipeline_id', 'stage']))->toBe(['pipeline_id' => $new->id, 'stage' => 'matricula']);
});

/** @return list<array<string, string>> */
function manyDeals(int $n, int $from = 0): array
{
    return array_map(fn (int $i) => ['Nombre' => 'Persona '.chr(65 + $i % 26).' Número '.$i, 'Celular' => '3'.str_pad((string) (10_000_000 + $i), 9, '0', STR_PAD_LEFT), 'Producto' => 'Reja', 'Valor' => '100000', 'Estado' => ['Nuevo', 'Ganado', 'Perdido'][$i % 3], 'Fecha' => '02/11/2026'], range($from, $from + $n - 1));
}

it('trabaja por tandas y sigue donde iba', function () {
    $import = importBring($this, importDraft($this, manyDeals(450)), 0); // cada lote en un trabajo aparte

    expect($import->status)->toBe('completed')->and($import->totals)->toMatchArray(['rows' => 450, 'open' => 150, 'won' => 150, 'lost' => 150, 'new_people' => 450])
        ->and(leadsAll($this))->toHaveCount(450)->and(leadsRun($this, fn () => LeadImportRow::query()->count()))->toBe(450);
});

it('si se cae a la mitad queda lo que entró, y al seguir no repite ni salta ninguna', function () {
    $import = importDraft($this, manyDeals(1200));
    $path = $import->folder().'/deals-1.enc';
    $part = Storage::disk('local')->get($path);
    Storage::disk('local')->put($path, 'roto'); // la segunda parte del archivo no se deja leer
    $import = importBring($this, $import);
    expect($import->status)->toBe('failed')->and($import->started_at)->not->toBeNull();

    // Se cae escribiendo, no leyendo: la quinta tanda.
    Storage::disk('local')->put($path, $part);
    $n = 0;
    Lead::creating(function () use (&$n) {
        if (++$n === 850) {
            throw new RuntimeException('se cayó');
        }
    });
    $import = importBring($this, $import);
    expect($import->status)->toBe('failed')->and($import->totals['rows'])->toBe(800)->and(leadsAll($this))->toHaveCount(800);

    $this->travel(2)->hours();
    $import = importBring($this, $import);
    expect($import->status)->toBe('completed')->and($import->totals)->toMatchArray(['rows' => 1200, 'open' => 400, 'won' => 400, 'lost' => 400, 'new_people' => 1200, 'rejected' => 0])
        ->and(leadsAll($this))->toHaveCount(1200)->and(leadsRun($this, fn () => LeadImportRow::query()->distinct()->count('ref')))->toBe(1200)
        ->and(leadsRun($this, fn () => Lead::query()->where('imported_at', '!=', '2026-12-24 15:00:00')->count()))->toBe(0); // la hora de llegada es una sola
});

it('si el archivo no trae fecha de cierre, lo dice una vez y no en cada venta', function () {
    $rows = array_map(fn (array $row) => ['Estado' => 'Ganado'] + $row, manyDeals(3));
    $import = importDraft($this, $rows);
    leadsRun($this, fn () => app(CheckLeads::class)->handle($import, $this->ws));
    expect($import->preview['notices'])->toBe(['El archivo no dice cuándo se ganó o se perdió cada venta: quedan con la última fecha que trae cada una.'])->and($import->preview['issues'])->toBe([]);

    $import = importDraft($this, [['Cierre' => '05/11/2026'] + $rows[0], $rows[1]]);
    leadsRun($this, fn () => app(CheckLeads::class)->handle($import, $this->ws));
    expect($import->preview['notices'])->toBe([])->and(array_column($import->preview['issues'], 'message'))->toBe(['No dice cuándo se ganó: quedó con la fecha 02/11/2026.']);
});

it('una fila que la base de datos no acepta no deja por fuera a las demás', function () {
    $import = importDraft($this, manyDeals(5));
    Lead::creating(function (Lead $lead) {
        if ($lead->contact?->phone === '+573010000002') {
            throw new QueryException('mariadb', 'insert', [], new Exception('dato raro de ana@ejemplo.co'));
        }
    });
    $import = importBring($this, $import);

    expect($import->status)->toBe('completed')->and($import->totals)->toMatchArray(['rows' => 5, 'rejected' => 1, 'new_people' => 4])->and(leadsAll($this))->toHaveCount(4)
        ->and($import->errors)->toBe([['row' => '4', 'kind' => 'rejected', 'message' => 'No pudimos guardar esta fila: revisa que sus datos estén en la columna correcta.']]);
});

it('el mismo archivo no trae dos veces lo mismo', function () {
    $rows = manyDeals(30);
    importBring($this, importDraft($this, $rows));
    $again = importBring($this, importDraft($this, [...$rows, ...manyDeals(2, 30)]));

    expect($again->totals)->toMatchArray(['rows' => 32, 'known' => 30, 'new_people' => 2])->and(leadsAll($this))->toHaveCount(32);
});

it('las filas para revisar salen en un archivo y, al subirlo corregido, solo entra lo que faltaba', function () {
    $rows = [
        ['Nombre' => 'Ana Ruiz', 'Celular' => '3001234567', 'Estado' => 'Ganado', 'Cierre' => '02/11/2026'],
        ['Nombre' => 'Luis Díaz', 'Celular' => '', 'Estado' => 'Nuevo', 'Cierre' => '02/11/2026'],
        ['Nombre' => 'Marta León', 'Celular' => '3201112233', 'Estado' => 'Ganado', 'Cierre' => ''],
    ];
    $import = importBring($this, importDraft($this, $rows));
    $sheet = SheetFacts::from($import->facts['deals']);
    $file = leadsRun($this, fn () => iterator_to_array(IssueFile::rows($import, $sheet->headers()), false));

    expect($file)->toBe([
        ['Nombre', 'Celular', 'Estado', 'Cierre', 'Fila', '¿Entró?', 'Qué pasó'],
        ['Luis Díaz', '', 'Nuevo', '02/11/2026', '3', 'No', 'No trae un teléfono ni un correo que sirva: no habría cómo contactar a esta persona.'],
        ['Marta León', '3201112233', 'Ganado', '', '4', 'Sí', 'No dice cuándo se ganó: quedó con la fecha 24/12/2026.'],
    ])->and($import->totals)->toMatchArray(['rejected' => 1, 'incomplete' => 1]);

    $file[1][1] = '3109876543';
    $again = importDraft($this, sheetCsv($file));
    expect($again->facts['deals']['rows'])->toBe(1)->and(array_slice($again->choices['columns'], 4))->toBe(['ignore', 'ignore', 'ignore']);
    $again = importBring($this, $again);
    expect($again->totals)->toMatchArray(['rows' => 1, 'open' => 1])->and(leadsAll($this))->toHaveCount(3);
});

it('la nota va cifrada y ningún dato del archivo queda en claro', function () {
    $import = importBring($this, importDraft($this, [['Nombre' => 'Ana Ruiz', 'Celular' => '3001234567', 'Correo' => 'ana@ejemplo.co', 'Estado' => 'Nuevo', 'Fecha' => '02/11/2026', 'Observaciones' => 'Vive en la Calle 45']]));

    $raw = json_encode([DB::table('leads')->get(), DB::table('lead_activities')->get(), DB::table('contacts')->get(), DB::table('lead_import_rows')->get(), DB::table('lead_imports')->get()], JSON_UNESCAPED_UNICODE);
    foreach (['Calle 45', '3001234567', 'ana@ejemplo.co', 'Ruiz'] as $plain) {
        expect(str_contains($raw, $plain))->toBeFalse($plain);
    }
    expect($import->status)->toBe('completed');
});
