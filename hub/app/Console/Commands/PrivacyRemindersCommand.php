<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Privacy\Actions\CreateDataRequest;
use App\Domain\Privacy\Models\DataRequest;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\WorkspaceClosure;
use App\Support\Console\KeepGoing;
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
        // Una solicitud con un dato dañado no deja sin recordatorio a las demás, que tienen un plazo legal (0.84.0).
        KeepGoing::each('privacy.remind', $pending, function (DataRequest $request) use ($current): void {
            $workspace = Workspace::query()->find($request->workspace_id);
            if ($workspace === null || WorkspaceClosure::isClosed($workspace)) {
                return;
            }
            $current->run($workspace, function () use ($workspace, $request): void {
                CreateDataRequest::notify($workspace, $request, 'due');
                $request->forceFill(['evidence' => ($request->evidence ?? []) + ['reminded_at' => now()->toIso8601String()]])->save();
            });
        }, fn (DataRequest $request): array => ['workspace' => $request->workspace_id, 'request' => $request->id]);

        return self::SUCCESS;
    }
}
