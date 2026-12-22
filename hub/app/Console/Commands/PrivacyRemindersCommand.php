<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Privacy\Actions\CreateDataRequest;
use App\Domain\Privacy\Models\DataRequest;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\WorkspaceClosure;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Console\Command;

/** Avisa una vez de cada solicitud de datos sin atender a la que le quedan tres días de plazo (0.78.0, cumplimiento.md §9). */
final class PrivacyRemindersCommand extends Command
{
    protected $signature = 'igr:privacy:remind';

    protected $description = 'Avisa de las solicitudes de datos personales que están por vencer';

    private const DAYS = 3;

    public function handle(CurrentWorkspace $current): int
    {
        $pending = DataRequest::withoutWorkspaceScope()->where('status', 'pending')->whereBetween('due_at', [now(), now()->addDays(self::DAYS)])
            ->orderBy('workspace_id')->get()->reject(fn (DataRequest $r) => isset($r->evidence['reminded_at']));
        foreach ($pending->groupBy('workspace_id') as $workspaceId => $requests) {
            $workspace = Workspace::query()->find($workspaceId);
            if ($workspace === null || WorkspaceClosure::isClosed($workspace)) {
                continue;
            }
            $current->run($workspace, function () use ($workspace, $requests): void {
                foreach ($requests as $request) {
                    CreateDataRequest::notify($workspace, $request, 'due');
                    $request->forceFill(['evidence' => ($request->evidence ?? []) + ['reminded_at' => now()->toIso8601String()]])->save();
                }
            });
        }

        return self::SUCCESS;
    }
}
