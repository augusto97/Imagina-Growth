<?php

declare(strict_types=1);

namespace App\Domain\Sheets\Actions;

use App\Domain\Sheets\Contracts\SheetsApi;
use App\Domain\Sheets\Exports\ExportAccounts;
use App\Domain\Sheets\Exports\ExportColumn;
use App\Domain\Sheets\Exports\ExportIndex;
use App\Domain\Sheets\Exports\ExportLock;
use App\Domain\Sheets\Exports\ExportNames;
use App\Domain\Sheets\Exports\ExportQueue;
use App\Domain\Sheets\Exports\ExportScope;
use App\Domain\Sheets\Exports\ExportSubjects;
use App\Domain\Sheets\Exports\Jobs\WriteSheet;
use App\Domain\Sheets\Exports\SheetLayout;
use App\Domain\Sheets\Exports\SheetPage;
use App\Domain\Sheets\Exports\SheetProblem;
use App\Domain\Sheets\Models\SheetLink;
use App\Domain\Sheets\Support\SheetsError;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Validation\ValidationException;

/**
 * Cambiar qué columnas se guardan, pausar y seguir (0.90.0).
 *
 * Una columna nueva se agrega al final de la hoja, después de lo que la persona tenga; una que se quita se queda allá con lo que ya decía y
 * deja de actualizarse: borrarla es de quien usa la hoja. Si vuelve, se reconoce por su título. El orden lo cambia la persona en la hoja.
 */
final class ChangeExport
{
    public function __construct(private readonly SheetsApi $sheets, private readonly CurrentWorkspace $current, private readonly RecordAuditLog $audit) {}

    /**
     * @param  list<string>  $keys  las columnas que quedan, sin la del código
     *
     * @throws SheetsError|SheetProblem|ValidationException
     */
    public function columns(SheetLink $link, array $keys): SheetLink
    {
        ExportLock::wait($link, fn () => $this->change($link, $keys));
        WriteSheet::dispatch($link->id, $link->workspace_id)->afterCommit();

        return $link;
    }

    /** @param list<string> $keys */
    private function change(SheetLink $link, array $keys): void
    {
        $scope = ExportScope::of($link, $this->current->get());
        $now = array_column((array) $link->columns, null, 'key');
        $dropped = (array) ($link->options['dropped'] ?? []);
        $kept = array_filter($now, fn (array $c): bool => $c['key'] === ExportColumn::CODE || in_array($c['key'], $keys, true));
        $new = array_values(array_diff($keys, array_keys($now)));
        $back = [];
        if ($new !== []) {
            $page = new SheetPage($this->sheets, $link, $scope);
            $page->look(false);
            $heads = array_count_values(array_map(SheetLayout::plain(...), $page->heads));
            $back = array_filter(array_intersect_key($dropped, array_flip($new)), fn (array $c): bool => ($heads[SheetLayout::plain((string) $c['title'])] ?? 0) === 1);
            $wanted = array_values(array_diff($new, array_keys($back)));
            $add = $wanted === [] ? [] : array_slice(SaveToSheet::columns($scope, $wanted, [...$page->heads, ...array_column($now, 'title')]), 1);
            if ($add !== []) {
                $free = $page->free(count($add)) ?? throw ValidationException::withMessages(['columns' => __('sheets.no_room')]);
                $this->sheets->addColumns($link->workspace_id, $link->file_id, $link->tab_id, $page->row, $free, array_map(fn (ExportColumn $c) => ExportColumn::sheet($c->toArray()), $add));
            }
            $kept = [...$kept, ...$back, ...array_map(fn (ExportColumn $c): array => $c->toArray(), $add)];
        }
        // La que se quita se recuerda con el título que lleva en la hoja.
        $titles = SheetPage::titles($link);
        $gone = array_map(fn (array $c): array => ['title' => $titles[$c['key']]] + $c, array_diff_key($now, array_column($kept, null, 'key')));
        $link->forceFill(['columns' => array_values($kept), 'options' => array_filter(['dropped' => array_diff_key($gone + $dropped, array_column($kept, null, 'key')),
            // Las vio todas al elegir: la pregunta que dejó por fuera no se agrega sola.
            'asked' => array_values(array_unique([...(array) ($link->options['asked'] ?? []), ...ExportSubjects::source($scope->subject)->asked($scope)]))]) + array_diff_key((array) $link->options, ['dropped' => true])])->save();
        if ($new !== []) {
            ExportQueue::refresh($link);
        }
        $this->audit->handle('sheets.export_changed', $link, ['what' => ExportNames::of($scope), 'file' => $link->file_name], $link->workspace_id);
    }

    public function pause(SheetLink $link): SheetLink
    {
        $link->forceFill(['status' => 'off', 'problem' => null, 'problem_detail' => null, 'problem_at' => null, 'next_at' => null])->save();
        ExportIndex::forget($link->workspace_id);
        $this->audit->handle('sheets.export_paused', $link, ['what' => ExportNames::of(ExportScope::of($link, $this->current->get())), 'file' => $link->file_name], $link->workspace_id);

        return $link;
    }

    /** Sigue donde iba, con lo que pasó mientras tanto. */
    public function resume(SheetLink $link): SheetLink
    {
        ExportAccounts::follow($link);
        $this->audit->handle('sheets.export_resumed', $link, ['what' => ExportNames::of(ExportScope::of($link, $this->current->get())), 'file' => $link->file_name], $link->workspace_id);
        WriteSheet::dispatch($link->id, $link->workspace_id)->afterCommit();

        return $link;
    }
}
