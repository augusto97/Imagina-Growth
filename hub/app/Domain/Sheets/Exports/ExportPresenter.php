<?php

declare(strict_types=1);

namespace App\Domain\Sheets\Exports;

use App\Domain\Services\Leads\Models\LeadPipeline;
use App\Domain\Sheets\Models\SheetLink;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;
use stdClass;

/** Las hojas de un negocio para la pantalla: qué se guarda, dónde, cuántas filas, cuándo se escribió la última vez y qué pasa si algo falla. */
final class ExportPresenter
{
    /** @return list<array<string, mixed>> primero las que necesitan a alguien */
    public function all(Workspace $workspace): array
    {
        $links = SheetLink::query()->where('use', 'export')->orderByRaw("FIELD(status, 'broken', 'on', 'off')")->orderBy('id')->get();
        $counts = $this->counts($workspace, array_values($links->pluck('id')->all()));

        return array_values($links->map(fn (SheetLink $l): array => $this->present($workspace, $l, $counts[$l->id] ?? null))->all());
    }

    /** @return array<string, mixed> */
    public function one(Workspace $workspace, SheetLink $link): array
    {
        return $this->present($workspace, $link, $this->counts($workspace, [$link->id])[$link->id] ?? null);
    }

    /** @return array<string, mixed> */
    private function present(Workspace $workspace, SheetLink $link, ?stdClass $count): array
    {
        $scope = ExportScope::of($link, $workspace);
        $left = (int) ($count->old_left ?? 0);

        return [
            'id' => $link->publicId(),
            'subject' => $link->subject,
            'pipeline_id' => $scope->pipelineId !== null ? LeadPipeline::ID_PREFIX.'_'.$scope->pipelineId : null,
            'form' => $scope->form,
            'form_id' => $scope->form !== null ? ExportSubjects::FORM_IDS[$scope->form].'_'.$scope->formId : null,
            'form_key' => $scope->formKey,
            'what' => ExportNames::of($scope),
            'file' => ['id' => $link->file_id, 'name' => $link->file_name],
            'tab' => $link->tab_name,
            'url' => $link->url(),
            'columns' => array_values(array_filter(array_map(fn (array $c): ?array => $c['key'] === ExportColumn::CODE ? null : ['key' => $c['key'], 'title' => $link->layout['renamed'][$c['key']] ?? $c['title']], array_values((array) $link->columns)))),
            'status' => $link->status,
            'closed' => $link->closed(),
            'problem' => ExportProblems::of($link),
            'waiting' => ExportProblems::waiting($link),
            'rows' => (int) ($count->rows_there ?? 0),
            // «Traer también lo anterior»: cuánto lleva, mientras quede algo.
            'progress' => $link->status !== 'off' && ($left > 0 || $link->filled_at === null) ? ['done' => (int) ($count->total ?? 0) - $left, 'total' => $link->filled_at === null ? null : (int) ($count->total ?? 0)] : null,
            'written_at' => isset($count->last) ? now()->parse($count->last)->toIso8601String() : null,
            'since' => $scope->since->toIso8601String(),
        ];
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, stdClass>
     */
    private function counts(Workspace $workspace, array $ids): array
    {
        return $ids === [] ? [] : DB::table('sheet_rows')->where('workspace_id', $workspace->id)->whereIn('link_id', $ids)->groupBy('link_id')
            ->selectRaw("link_id, SUM(state IN ('written', 'sending') AND (erase IS NULL OR erase = 'person')) AS rows_there, SUM(state <> 'gone') AS total, SUM(state = 'new' AND old = 1) AS old_left, MAX(written_at) AS last")
            ->get()->keyBy('link_id')->all();
    }
}
