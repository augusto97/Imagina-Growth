<?php

declare(strict_types=1);

namespace App\Domain\Sheets\Actions;

use App\Domain\Sheets\Contracts\SheetsApi;
use App\Domain\Sheets\Exports\ExportAccounts;
use App\Domain\Sheets\Exports\ExportColumn;
use App\Domain\Sheets\Exports\ExportIndex;
use App\Domain\Sheets\Exports\ExportNames;
use App\Domain\Sheets\Exports\ExportScope;
use App\Domain\Sheets\Exports\ExportSubjects;
use App\Domain\Sheets\Exports\Jobs\WriteSheet;
use App\Domain\Sheets\Exports\SheetLayout;
use App\Domain\Sheets\Models\SheetLink;
use App\Domain\Sheets\Support\SheetsError;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Empieza a guardar algo en una hoja (0.90.0): en un archivo nuevo o en uno de la persona, siempre en una pestaña que hace la app. En una
 * tabla que ya existía no se escribe nunca. La primera vuelta sale de inmediato.
 */
final class SaveToSheet
{
    /** Hojas que puede llenar un negocio a la vez. */
    public const MAX = 20;

    public function __construct(private readonly SheetsApi $sheets, private readonly RecordAuditLog $audit) {}

    /**
     * @param  list<string>  $keys  las columnas, en orden; ninguna: las de fábrica
     * @param  string|null  $fileId  null: un archivo nuevo
     * @param  bool  $extra  la que sigue a una que se llenó: no cuenta para el tope
     *
     * @throws SheetsError|ValidationException
     */
    public function handle(ExportScope $scope, array $keys, ?string $fileId, ?User $by, bool $extra = false): SheetLink
    {
        if (! $extra && SheetLink::query()->where('use', 'export')->count() >= self::MAX) {
            throw ValidationException::withMessages(['subject' => __('sheets.too_many', ['max' => self::MAX])]);
        }
        $columns = self::columns($scope, $keys);
        [$titles, $name] = [array_map(fn (ExportColumn $c) => ExportColumn::sheet($c->toArray()), $columns), ExportNames::of($scope)];
        if ($fileId === null) {
            $file = $this->sheets->create($scope->workspace->id, ExportNames::file($scope), $name, $titles);
            $tab = $file->tabs[0];
        } else {
            $file = $this->sheets->open($scope->workspace->id, $fileId);
            $tab = $this->sheets->addTab($scope->workspace->id, $fileId, $name, $titles);
        }
        $link = new SheetLink([
            'workspace_id' => $scope->workspace->id, 'use' => 'export', 'subject' => $scope->subject, 'subject_id' => $scope->formId,
            'file_id' => $file->id, 'file_name' => mb_substr($file->name, 0, 200), 'tab_id' => $tab->id, 'tab_name' => mb_substr($tab->name, 0, 100),
            'columns' => array_map(fn (ExportColumn $c): array => $c->toArray(), $columns),
            'options' => array_filter(['pipeline_id' => $scope->pipelineId, 'form' => $scope->form, 'form_key' => $scope->formKey, 'account' => ExportAccounts::name($scope->workspace->id),
                'asked' => ExportSubjects::source($scope->subject)->asked($scope)]),
            'since' => $scope->since, 'swept_at' => now(), 'created_by' => $by?->id,
        ]);
        $link->startsWith();
        $link->save();
        ExportIndex::forget($scope->workspace->id);
        $this->audit->handle('sheets.export_created', $link, ['what' => $name, 'file' => $link->file_name], $scope->workspace->id);
        WriteSheet::dispatch($link->id, $link->workspace_id)->afterCommit();

        return $link;
    }

    /**
     * La del código primero y, sin títulos repetidos, las elegidas.
     *
     * @param  list<string>  $keys
     * @param  list<string>  $taken  títulos que ya no se pueden usar
     * @return list<ExportColumn>
     */
    public static function columns(ExportScope $scope, array $keys, array $taken = []): array
    {
        $all = [];
        foreach (ExportSubjects::source($scope->subject)->columns($scope) as $column) {
            $all[$column->key] = $column;
        }
        $keys = $keys === [] ? array_keys(array_filter($all, fn (ExportColumn $c): bool => $c->chosen)) : $keys;
        $out = [ExportColumn::code()];
        $used = array_flip(array_map(SheetLayout::plain(...), [$out[0]->title, ...$taken]));
        foreach (array_unique($keys) as $key) {
            if (! isset($all[$key])) {
                continue;
            }
            [$column, $title] = [$all[$key], $all[$key]->title];
            for ($n = 2; isset($used[SheetLayout::plain($title)]); $n++) {
                $title = $column->title.' '.$n;
            }
            $used[SheetLayout::plain($title)] = true;
            $out[] = new ExportColumn($column->key, $title, $column->kind, $column->chosen, $column->decimals);
        }

        return $out;
    }
}
