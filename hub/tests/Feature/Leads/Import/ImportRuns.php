<?php

use App\Domain\Contacts\Models\ContactIdentity;
use App\Domain\Services\Leads\Import\Choices;
use App\Domain\Services\Leads\Import\Jobs\BringLeads;
use App\Domain\Services\Leads\Import\Jobs\UndoImport;
use App\Domain\Services\Leads\Import\Planner;
use App\Domain\Services\Leads\Import\PrepareImport;
use App\Domain\Services\Leads\Import\Proposal;
use App\Domain\Services\Leads\Import\Step;
use App\Domain\Services\Leads\Import\UndoLeads;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadImport;
use App\Support\Pii\BlindIndex;
use Carbon\CarbonImmutable;

/*
 * De un archivo a una importación, para las pruebas de «Traer mi embudo» (0.92.0). Las filas van como `['Celular' => '300…']`: los
 * títulos son los de todas. Lo cargan los archivos de esta carpeta con require_once, después de LeadsHelpers e ImportFiles.
 */

/** @param  list<array<string, string>>  $rows */
function importTable(array $rows): string
{
    $headers = array_keys(array_merge(...$rows));

    return sheetCsv([$headers, ...array_map(fn (array $row) => array_map(fn (string $h) => $row[$h] ?? '', $headers), $rows)]);
}

/**
 * Leída y con lo que la app propone, como queda al subir el archivo.
 *
 * @param  string|list<array<string, string>>  $rows
 * @param  list<array<string, string>>|null  $people  el archivo de contactos
 * @param  Closure(Choices): void|null  $change  lo que cambió la persona
 */
function importDraft($test, string|array $rows, string $source = 'sheet', ?array $people = null, ?Closure $change = null): LeadImport
{
    return leadsRun($test, function () use ($test, $rows, $source, $people, $change): LeadImport {
        $content = is_string($rows) ? $rows : importTable($rows);
        $import = LeadImport::query()->create(['workspace_id' => $test->ws->id, 'user_id' => $test->owner->id, 'source' => $source, 'filename' => 'negocios.csv', 'file_hash' => hash('sha256', $content)]);
        $files = [['path' => importUpload($content)->getPathname(), 'name' => 'negocios.csv']];
        if ($people !== null) {
            $files[] = ['path' => importUpload(importTable($people))->getPathname(), 'name' => 'contactos.csv'];
        }
        app(PrepareImport::class)->read($import, $files, $test->ws);
        if ($change !== null) {
            $choices = Choices::from($import->choices);
            $change($choices);
            app(PrepareImport::class)->match($import, $choices, $test->ws);
            $import->save();
        }

        return $import;
    });
}

/** @return array<int, Step> qué se haría con cada fila, por su número en el archivo */
function importSteps($test, LeadImport $import): array
{
    return leadsRun($test, function () use ($test, $import): array {
        $planner = Planner::for($import, $test->ws, Proposal::pipelines($test->ws), CarbonImmutable::now())->survey();
        $steps = [];
        foreach ($planner->batches() as $rows) {
            $here = $planner->here($rows);
            foreach ($rows as $row) {
                $steps[$row->line] = $planner->decide($row, $here);
                $planner->assume($steps[$row->line]);
            }
        }
        ksort($steps);

        return $steps;
    });
}

/** La trae de verdad, como al tocar «Traer». */
function importBring($test, LeadImport $import, int $budget = 1200): LeadImport
{
    leadsRun($test, fn () => $import->forceFill(['status' => 'queued'])->save());
    BringLeads::dispatch($test->ws->id, $import->id, $budget);

    return leadsRun($test, fn () => $import->fresh());
}

/** La deshace, como al tocar «Deshacer». */
function importUndo($test, LeadImport $import, int $budget = 1200): LeadImport
{
    leadsRun($test, fn () => $import->forceFill(['status' => 'undoing', 'settled_at' => null, 'undo' => $import->undo ?? UndoLeads::START])->save());
    UndoImport::dispatch($test->ws->id, $import->id, $test->owner->id, $budget);

    return leadsRun($test, fn () => $import->fresh());
}

/** La venta más reciente de quien tiene ese teléfono. */
function broughtLead($test, string $phone): ?Lead
{
    return leadsRun($test, function () use ($test, $phone) {
        $id = ContactIdentity::query()->where('value', BlindIndex::phone($test->ws->id, $phone))->value('contact_id');

        return Lead::query()->where('contact_id', $id)->orderByDesc('created_at')->first();
    });
}
