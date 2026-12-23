<?php

declare(strict_types=1);

namespace App\Domain\Sites\Jobs;

use App\Domain\Sites\Actions\SendSiteCommand;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Support\SiteCommandRejected;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Una orden al sitio desde la cola (0.84.0): si la tienda no contesta, se repite hasta un día después. Una orden que la tienda
 * rechaza (no la conoce o no puede) no se repite: volvería a decir lo mismo.
 */
final class SendSiteOrder implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    /** @param  array<string, mixed>  $args */
    public function __construct(public string $workspaceIdValue, public string $siteId, public string $command, public array $args = [])
    {
        $this->onQueue('default');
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

    /** @return list<int> */
    public function backoff(): array
    {
        return [60, 900, 7200, 86400];
    }

    public function handle(SendSiteCommand $command): void
    {
        $site = Site::query()->find($this->siteId);
        if ($site === null || ! $site->isActive()) {
            return;
        }
        try {
            $command->handle($site, $this->command, $this->args, timeout: 20);
        } catch (SiteCommandRejected $e) {
            if ($e->httpStatus >= 500) {
                throw $e;
            }
            Log::info('igr.sites.order_rejected', ['site' => $site->id, 'command' => $this->command, 'code' => $e->errorCode]);
        } catch (RuntimeException $e) {
            if ($this->attempts() >= $this->tries) {
                Log::warning('igr.sites.order_failed', ['site' => $site->id, 'command' => $this->command]);

                return;
            }
            throw $e;
        }
    }
}
