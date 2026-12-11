<?php

declare(strict_types=1);

namespace App\Domain\Workspaces\Jobs;

use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Actions\DetectBrandKit;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\BrandKit;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/**
 * Toma la marca de la portada del sitio (`DetectBrandKit`) en la cola `default`, uno a la vez por espacio de trabajo. Lo
 * despachan la conexión del sitio (`ExchangeConnectCode`, si el kit nunca se leyó) y «Volver a leer de mi web».
 */
final class DetectBrandKitJob implements ShouldBeUniqueUntilProcessing, ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 90;

    public int $uniqueFor = 300;

    public function __construct(public string $workspaceIdValue, public string $siteId) {}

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

    public function handle(DetectBrandKit $detect): void
    {
        $workspace = Workspace::query()->find($this->workspaceIdValue);
        $site = Site::query()->find($this->siteId);
        if ($workspace === null || $site === null || ! is_string($site->url) || $site->url === '') {
            return;
        }
        $detect->handle($workspace, $site->url);
    }

    /** ¿Leer la marca al conectar? Solo si está encendido y el kit nunca se leyó (o la última lectura falló). */
    public static function shouldRunOnConnect(Workspace $workspace): bool
    {
        if (! (bool) config('igr.brand_kit.detect_on_connect', true)) {
            return false;
        }
        $detected = BrandKit::raw($workspace)['detected'] ?? null;

        return ! is_array($detected) || ($detected['status'] ?? null) === 'failed';
    }

    public function failed(?Throwable $e): void
    {
        // Sin contexto del espacio de trabajo (hub/CLAUDE.md §12): solo se quita la marca de «leyendo».
        $workspace = Workspace::query()->find($this->workspaceIdValue);
        if ($workspace === null) {
            return;
        }
        $kit = BrandKit::raw($workspace);
        if (is_array($kit['detected'] ?? null) && ($kit['detected']['running'] ?? false)) {
            $kit['detected']['running'] = false;
            $kit['detected']['status'] = 'failed';
            $workspace->forceFill(['brand_kit' => $kit])->save();
        }
    }
}
