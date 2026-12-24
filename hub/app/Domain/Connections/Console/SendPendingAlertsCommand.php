<?php

declare(strict_types=1);

namespace App\Domain\Connections\Console;

use App\Domain\Connections\Support\ConnectionAlerts;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Console\KeepGoing;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Console\Command;

/**
 * Cada cinco minutos (0.87.0): los canales que siguen con un problema que nadie sabe. El mismo problema se avisa como mucho una vez por hora
 * (`ConnectionAlerts::channelProblem`): si volvía antes y se quedaba, no salía nunca. Aquí sale cuando pasa la hora, una vez.
 *
 * «Nadie sabe» es que el problema empezó después del último aviso de esa cuenta, o que no hubo (al volver a funcionar se borra). Uno que Meta
 * está reconectando tiene su propio aviso.
 */
final class SendPendingAlertsCommand extends Command
{
    private const TASK = 'igr:connections:pending-alerts';

    protected $signature = self::TASK;

    protected $description = 'Avisa de los canales que siguen con un problema del que no salió aviso por haber salido uno igual hacía poco';

    public function handle(CurrentWorkspace $current, ConnectionAlerts $alerts): int
    {
        $accounts = ChannelAccount::withoutWorkspaceScope()->whereNotNull('problem')->whereNotIn('status', ['disconnected', ChannelAccount::RECONNECTING])
            ->where(fn ($q) => $q->whereNull('alert_sent_at')->orWhereColumn('problem_since', '>', 'alert_sent_at'))->orderBy('id')->get();
        $workspaces = Workspace::query()->whereKey($accounts->pluck('workspace_id')->unique()->all())->whereNull('closed_at')->get()->keyBy('id');
        KeepGoing::each(self::TASK, $accounts, function (ChannelAccount $account) use ($current, $alerts, $workspaces): void {
            $workspace = $workspaces->get($account->workspace_id);
            if ($workspace !== null) {
                $current->run($workspace, fn () => $alerts->channelProblem($account->refresh())); // pudo volver a funcionar entre tanto
            }
        }, fn (ChannelAccount $account): array => ['workspace' => $account->workspace_id, 'channel' => $account->id]);
        $this->line("Canales por avisar: {$accounts->count()}");

        return self::SUCCESS;
    }
}
