<?php

declare(strict_types=1);

namespace App\Domain\Cases\Listeners;

use App\Domain\Cases\Events\CaseMoved;
use App\Domain\Cases\Models\SupportCase;
use App\Domain\Cases\Realtime\CaseUpdated;
use App\Domain\Cases\Support\CaseTeamNotices;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;

/** Lo que pasa en un caso llega al equipo (0.91.0): la app abierta se pone al día y a quien le toca le sale el aviso. Una falla no toca el caso. */
final class CaseToTeam
{
    public function __construct(private readonly CurrentWorkspace $current) {}

    public function handle(CaseMoved $moved): void
    {
        $workspace = Workspace::query()->find($moved->workspaceId);
        if ($workspace === null) {
            return;
        }
        $this->current->run($workspace, function () use ($workspace, $moved): void {
            $case = SupportCase::query()->find($moved->caseId);
            if ($case === null) {
                return;
            }
            rescue(fn () => event(new CaseUpdated($workspace->id, $case->id, $case->conversation_id, $case->contact_id, $moved->kind)));
            rescue(fn () => CaseTeamNotices::tell($workspace, $case, $moved));
        });
    }
}
