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
 * Le avisa al plugin que lea ya su configuración (`config.refresh`, api-connector.md §6, 0.75.0): sin el aviso la tomaría
 * en su lectura diaria. Un plugin sin actualizar no conoce el comando y la toma al otro día. Lo mandan la pantalla de los
 * estados del pedido y `igr:sites:push-config` (0.78.0), que avisa de cualquier otro ajuste que cambió.
 */
final class RefreshSiteConfig implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 4;

    public function __construct(public string $workspaceIdValue, public string $siteId)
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
        return [60, 600, 3600];
    }

    public function handle(SendSiteCommand $command): void
    {
        $site = Site::query()->find($this->siteId);
        if ($site === null || ! $site->isActive()) {
            return;
        }
        try {
            $answer = $command->handle($site, 'config.refresh', timeout: 20);
            // Recibió el aviso pero no pudo leer al hub en ese momento: se vuelve a intentar.
            if (($answer['refreshed'] ?? true) === false) {
                throw new RuntimeException('config.refresh: el plugin no pudo leer la configuración');
            }
        } catch (RuntimeException $e) {
            // Un plugin que no conoce el comando no lo va a conocer en un minuto: solo se repite si la tienda falló.
            if ($e instanceof SiteCommandRejected && $e->httpStatus < 500) {
                Log::info('igr.sites.config_refresh_rejected', ['site' => $site->id, 'code' => $e->errorCode ?? null]);

                return;
            }
            if ($this->attempts() >= $this->tries) {
                return; // La lectura diaria del plugin lo toma igual.
            }
            throw $e;
        }
    }
}
