<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Jobs;

use App\Domain\Messaging\Channels\Drivers\MetaCloudDriver;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\WaTemplate;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Pregunta a Meta el estado, la categoría y la calidad de una plantilla de WhatsApp (0.69.9): al desarchivarla (vuelve
 * al estado que tenía) y cuando un envío dijo que su categoría ya no es la guardada. Único por plantilla hasta que corre.
 */
final class RefreshWaTemplateJob implements ShouldBeUniqueUntilProcessing, ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 300];

    public int $uniqueFor = 600;

    public function __construct(public string $workspaceIdValue, public string $templateId) {}

    public function uniqueId(): string
    {
        return $this->templateId;
    }

    public function workspaceId(): string
    {
        return $this->workspaceIdValue;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new SetWorkspaceContext];
    }

    public function handle(MetaCloudDriver $meta): void
    {
        $template = WaTemplate::withoutWorkspaceScope()->where('workspace_id', $this->workspaceIdValue)->find($this->templateId);
        $account = $template !== null ? ChannelAccount::withoutWorkspaceScope()->where('workspace_id', $this->workspaceIdValue)->find($template->channel_account_id) : null;
        if ($template === null || $account === null || $account->provider !== 'meta_cloud' || ! $account->isConnected()) {
            return;
        }
        // Si Meta no respondió, otra vez en un rato (hasta 3 veces); la sincronización de la cuenta la deja al día después.
        if (! $meta->refreshTemplate($account, $template) && $this->attempts() < $this->tries) {
            $this->release($this->backoff[min($this->attempts() - 1, count($this->backoff) - 1)]);
        }
    }
}
