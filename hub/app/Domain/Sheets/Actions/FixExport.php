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
use App\Domain\Sheets\Exports\Jobs\WriteSheet;
use App\Domain\Sheets\Exports\SheetPage;
use App\Domain\Sheets\Exports\SheetProblem;
use App\Domain\Sheets\Models\SheetLink;
use App\Domain\Sheets\Support\SheetsError;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\User;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;

/**
 * El botón que arregla una hoja (0.90.0, `ExportProblems`). Siempre termina con la hoja andando, aunque para eso haga falta una pestaña
 * nueva; si no se puede, lanza la falla de Google con su texto y la hoja se queda como estaba.
 *
 * - `retry`: mira si ya está bien y sigue.
 * - `column`: vuelve a poner la columna que falta; si ya no están los códigos o no hay sitio, sigue en una pestaña nueva.
 * - `drop`: sigue sin esa columna.
 * - `tab`: una pestaña nueva en el mismo archivo, con todo.
 * - `new` y `file`: un archivo nuevo, u otro de la persona, con todo.
 * - `continue`: la que se llenó se queda corrigiendo lo suyo y lo nuevo va a otro archivo.
 *
 * Una que ya está bien se queda como está: tocar el botón dos veces no hace dos hojas.
 */
final class FixExport
{
    public const FIXES = ['retry', 'column', 'drop', 'tab', 'new', 'file', 'continue'];

    public function __construct(private readonly SheetsApi $sheets, private readonly CurrentWorkspace $current, private readonly SaveToSheet $save, private readonly RecordAuditLog $audit) {}

    /**
     * @return array{link: SheetLink, done: string} `done`: lo que se hizo de verdad (`column` puede terminar en `tab`)
     *
     * @throws SheetsError|SheetProblem
     */
    public function handle(SheetLink $link, string $fix, ?string $fileId, ?User $by): array
    {
        $fixed = ExportLock::wait($link, fn (): array => $link->status === 'broken' ? $this->fix($link, $fix, $fileId, $by) : ['link' => $link, 'done' => 'retry']);
        WriteSheet::dispatch($fixed['link']->id, $link->workspace_id)->afterCommit();

        return $fixed;
    }

    /** @return array{link: SheetLink, done: string} */
    private function fix(SheetLink $link, string $fix, ?string $fileId, ?User $by): array
    {
        $scope = ExportScope::of($link, $this->current->get());
        $page = new SheetPage($this->sheets, $link, $scope);
        $done = match ($fix) {
            'column' => $this->column($link, $scope, $page),
            'drop' => $this->drop($link, $page),
            'tab' => $this->move($link, $scope, $link->file_id),
            'new' => $this->move($link, $scope, null),
            'file' => $this->move($link, $scope, $fileId),
            'continue' => 'continue',
            default => 'retry',
        };
        if ($done === 'continue') {
            $link = $this->another($link, $scope, $by);
        } elseif ($done === 'retry') {
            $page->look(true);
        }
        $link->resume();
        ExportIndex::forget($link->workspace_id);
        $this->audit->handle('sheets.export_fixed', $link, ['what' => ExportNames::of($scope), 'file' => $link->file_name], $link->workspace_id);

        return ['link' => $link, 'done' => $done];
    }

    private function column(SheetLink $link, ExportScope $scope, SheetPage $page): string
    {
        $added = $page->restore();
        if ($added === null) {
            return $this->move($link, $scope, $link->file_id);
        }
        if ($added > 0) {
            ExportQueue::refresh($link, true);
        }

        return 'column';
    }

    private function drop(SheetLink $link, SheetPage $page): string
    {
        $missing = array_diff($page->missing(), [ExportColumn::CODE]);
        $link->forceFill(['columns' => array_values(array_filter((array) $link->columns, fn (array $c): bool => ! in_array($c['key'], $missing, true)))])->save();

        return 'drop';
    }

    /** Una pestaña nueva con los títulos de siempre, y todo lo que ya estaba entra otra vez. */
    private function move(SheetLink $link, ExportScope $scope, ?string $fileId): string
    {
        [$columns, $same] = [array_map(ExportColumn::sheet(...), array_values((array) $link->columns)), $fileId === $link->file_id];
        if ($fileId === null) {
            $file = $this->sheets->create($link->workspace_id, ExportNames::file($scope), ExportNames::of($scope), $columns);
            $tab = $file->tabs[0];
        } else {
            $file = $this->sheets->open($link->workspace_id, $fileId);
            $tab = $this->sheets->addTab($link->workspace_id, $fileId, ExportNames::of($scope), $columns);
        }
        DB::transaction(function () use ($link, $file, $tab): void {
            $link->forceFill(['file_id' => $file->id, 'file_name' => mb_substr($file->name, 0, 200), 'tab_id' => $tab->id, 'tab_name' => mb_substr($tab->name, 0, 100),
                // Si estaba detenida desde que se desconectó Google, también falta lo que pasó mientras tanto.
                'filled_at' => isset($link->options['paused_by']) ? null : $link->filled_at,
                'options' => array_filter(['account' => ExportAccounts::name($link->workspace_id)]) + array_diff_key((array) $link->options, ['dropped' => true, 'paused_by' => true])]);
            $link->startsWith();
            $link->save();
            ExportQueue::restart($link);
        });

        return $fileId === null ? 'new' : ($same ? 'tab' : 'file');
    }

    /** La que se llenó sigue corrigiendo lo que ya tiene; lo que faltaba por escribir y lo nuevo van a la otra. */
    private function another(SheetLink $full, ExportScope $scope, ?User $by): SheetLink
    {
        $keys = array_values(array_diff(array_column((array) $full->columns, 'key'), [ExportColumn::CODE]));
        $next = $this->save->handle($scope->from(now()->toImmutable()), $keys, null, $by, extra: true);
        DB::transaction(function () use ($full, $next): void {
            $full->resume();
            $full->forceFill(['options' => ['closed' => true] + (array) $full->options])->save();
            $next->forceFill(['options' => ['after' => [...(array) ($full->options['after'] ?? []), $full->id]] + (array) $next->options])->save();
            DB::table('sheet_rows')->where('workspace_id', $full->workspace_id)->where('link_id', $full->id)->where('state', 'new')->update(['link_id' => $next->id]);
        });

        return $next;
    }
}
