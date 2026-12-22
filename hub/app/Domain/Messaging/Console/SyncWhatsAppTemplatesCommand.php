<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Console;

use App\Domain\Messaging\Channels\Drivers\MetaCloudDriver;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Console\Command;
use Throwable;

/**
 * Una vez al día (0.80.0): las plantillas de cada número oficial de WhatsApp, como están en Meta. Un aviso de Meta que se
 * perdió (pausada, rechazada, borrada) no deja una plantilla «Aprobada» para siempre. Si un número falla, sigue con el otro.
 */
final class SyncWhatsAppTemplatesCommand extends Command
{
    protected $signature = 'igr:whatsapp:templates';

    protected $description = 'Pone al día con Meta las plantillas de los números oficiales de WhatsApp';

    public function handle(MetaCloudDriver $meta, CurrentWorkspace $current): int
    {
        $ok = $failed = 0;
        ChannelAccount::withoutWorkspaceScope()->where('provider', 'meta_cloud')->whereIn('status', ChannelAccount::CONNECTED)->orderBy('id')
            ->each(function (ChannelAccount $account) use ($meta, $current, &$ok, &$failed): void {
                $workspace = Workspace::query()->find($account->workspace_id);
                if ($workspace === null) {
                    return;
                }
                try {
                    $current->run($workspace, fn (): int => $meta->syncTemplates($account));
                    $ok++;
                } catch (Throwable $e) {
                    report_if(! $e instanceof \RuntimeException, $e);
                    $failed++;
                }
            });
        $this->line("Números al día: {$ok}; sin respuesta de Meta: {$failed}");

        return self::SUCCESS;
    }
}
