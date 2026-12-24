<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Import;

use App\Domain\Services\Leads\Models\LeadImport;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;

/** Revisa el archivo entero sin guardar nada del embudo: cómo quedaría cada fila con lo que se decidió (0.92.0). */
final class CheckLeads
{
    public function handle(LeadImport $import, Workspace $workspace): void
    {
        $sheet = SheetFacts::from($import->facts['deals'] ?? null);
        if ($sheet === null) {
            return;
        }
        IssueFile::forget($import);
        $planner = Planner::for($import, $workspace, Proposal::pipelines($workspace), CarbonImmutable::now())->survey();
        $tally = new Tally($sheet);
        $preview = new Preview($workspace, $sheet, $planner->stages);
        foreach ($planner->batches() as $rows) {
            $here = $planner->here($rows);
            $issues = [];
            foreach ($rows as $row) {
                $step = $planner->decide($row, $here);
                $planner->assume($step);
                $preview->add($step);
                $message = $tally->add($step);
                if ($message !== null) {
                    $issues[] = IssueFile::row($step, $sheet, $message);
                }
            }
            IssueFile::add($import, $issues);
        }
        $import->forceFill(['status' => 'ready', 'errors' => null, 'preview' => $preview->toArray($tally, $planner->notices(), $planner->unusedPeople())])->save();
    }
}
