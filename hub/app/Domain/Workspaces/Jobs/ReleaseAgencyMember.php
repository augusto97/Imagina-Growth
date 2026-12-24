<?php

declare(strict_types=1);

namespace App\Domain\Workspaces\Jobs;

use App\Domain\Workspaces\Actions\ReleaseMember;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;

/**
 * Lo que pudo quedar a nombre de quien salió de la agencia en cada cliente donde no es del equipo (0.87.0, `ChangeAgencyTeam`): una ficha de
 * la agenda, un equipo o una regla de reparto, sus chats y sus leads. Es lo mismo que deja quien sale del equipo de un negocio
 * (`ReleaseMember`), cliente por cliente; va en la cola porque una agencia puede tener muchos. Se puede repetir; si volvió a la agencia
 * antes de correr, no hace nada.
 */
final class ReleaseAgencyMember implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = 300;

    public function __construct(public string $accountId, public string $userId)
    {
        $this->onQueue('default');
    }

    public function handle(ReleaseMember $release): void
    {
        $person = User::query()->find($this->userId);
        if ($person === null || DB::table('account_user')->where('account_id', $this->accountId)->where('user_id', $this->userId)->exists()) {
            return;
        }
        Workspace::query()->where('account_id', $this->accountId)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('workspace_user')->whereColumn('workspace_user.workspace_id', 'workspaces.id')->where('workspace_user.user_id', $this->userId))
            ->chunkById(100, function ($workspaces) use ($release, $person): void {
                foreach ($workspaces as $workspace) {
                    DB::transaction(fn () => $release->handle($workspace, $person));
                }
            });
    }
}
