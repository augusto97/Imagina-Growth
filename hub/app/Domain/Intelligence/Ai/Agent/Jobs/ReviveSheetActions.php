<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Jobs;

use App\Domain\Connections\Models\OAuthConnection;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Sheets\SheetActions;
use App\Domain\Sheets\Models\SheetLink;
use App\Domain\Sheets\Support\SheetCopy;
use App\Domain\Sheets\Support\SheetsConnection;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Volvieron a conectar Google Sheets (0.90.0): las acciones de hojas que se habían quedado sin permiso se revisan ya y vuelven solas, sin que
 * nadie las abra una por una. La que ahora tiene otro problema (la cuenta nueva no ve esa hoja) dice cuál es.
 */
final class ReviveSheetActions implements ShouldBeUniqueUntilProcessing, ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 2;

    public int $timeout = 240;

    public int $uniqueFor = 600;

    public function __construct(public string $workspaceIdValue) {}

    /** La cuenta de las hojas cambió: conectada, se revisan sus acciones; desconectada, las copias de sus hojas se borran ya. */
    public static function accountSaved(OAuthConnection $connection): void
    {
        if ($connection->subject !== SheetsConnection::SUBJECT) {
            return;
        }
        if ($connection->isActive() && ($connection->wasRecentlyCreated || $connection->wasChanged(['connected_at', 'status']))) {
            self::dispatch($connection->workspace_id)->afterCommit();
        } elseif ($connection->status === OAuthConnection::REVOKED && $connection->wasChanged('status')) {
            foreach (SheetLink::withoutWorkspaceScope()->where('workspace_id', $connection->workspace_id)->get(['file_id', 'tab_id']) as $link) {
                SheetCopy::forget($connection->workspace_id, $link->file_id, $link->tab_id);
            }
        }
    }

    public function workspaceId(): string
    {
        return $this->workspaceIdValue;
    }

    public function uniqueId(): string
    {
        return $this->workspaceIdValue;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new SetWorkspaceContext];
    }

    public function handle(SheetActions $sheets): void
    {
        $actions = AgentAction::query()->with('sheetLink')->where('workspace_id', $this->workspaceIdValue)->whereIn('type', ['sheet_lookup', 'sheet_append'])->orderBy('id')->get();
        foreach ($actions as $action) {
            if ($action->sheetLink?->problem === 'auth' || $action->fail_hint === 'auth') {
                $sheets->recheck($action, null);
            }
        }
    }
}
