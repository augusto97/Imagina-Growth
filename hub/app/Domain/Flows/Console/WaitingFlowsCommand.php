<?php

declare(strict_types=1);

namespace App\Domain\Flows\Console;

use App\Domain\Flows\Actions\ActivateWaitingFlows;
use App\Domain\Flows\Models\FlowSuggestion;
use App\Domain\Flows\Suggestions\ReviewSuggestions;
use App\Domain\Messaging\Channels\Drivers\MetaCloudDriver;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Cada hora, de respaldo del webhook de Meta (0.28.0, revisión M1): en los espacios de trabajo con automatizaciones que
 * esperan que Meta apruebe sus textos de WhatsApp, vuelve a leer el estado de las plantillas en revisión de sus números
 * oficiales y activa las que ya quedaron aprobadas. Lo mismo con las mejoras que esperan un mensaje (0.89.0).
 */
final class WaitingFlowsCommand extends Command
{
    protected $signature = 'igr:flows:waiting';

    protected $description = 'Activa las automatizaciones que esperaban la aprobación de Meta';

    public function handle(ActivateWaitingFlows $action, ReviewSuggestions $suggestions, MetaCloudDriver $meta, CurrentWorkspace $current): int
    {
        $ids = DB::table('flows')->where('status', 'draft')->whereNotNull('waiting_since')->distinct()->pluck('workspace_id')
            ->merge(DB::table('flow_suggestions')->where('status', FlowSuggestion::WAITING)->distinct()->pluck('workspace_id'))->unique();
        $activated = 0;
        foreach ($ids as $id) {
            $workspace = Workspace::query()->find((string) $id);
            if ($workspace === null) {
                continue;
            }
            $current->run($workspace, function () use ($workspace, $meta): void {
                $accounts = ChannelAccount::query()->where('channel', 'whatsapp')->where('provider', 'meta_cloud')->whereIn('status', ChannelAccount::CONNECTED)
                    ->whereIn('id', DB::table('wa_templates')->where('workspace_id', $workspace->id)->whereIn('status', ['PENDING', 'IN_APPEAL'])->select('channel_account_id'))
                    ->get();
                foreach ($accounts as $account) {
                    try {
                        $meta->syncTemplates($account);
                    } catch (Throwable $e) {
                        report($e);
                    }
                }
            });
            $activated += $action->handle($workspace);
            $current->run($workspace, fn () => $suggestions->finishWaiting($workspace));
        }
        $this->line("Activadas: {$activated}");

        return self::SUCCESS;
    }
}
