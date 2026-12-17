<?php

declare(strict_types=1);

namespace App\Domain\Capture\LeadAds;

use App\Domain\Capture\Models\LeadAdSource;
use App\Domain\Connections\Support\ConnectionError;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Revisa los leads nuevos de una cuenta publicitaria de LinkedIn (cola `default`, 0.66.0). Lo encola
 * `igr:lead-ads:linkedin` cada 10 minutos y «Revisar ahora» del panel. Uno a la vez por fuente (ShouldBeUnique). Una
 * falla pasajera de LinkedIn se reintenta; una que pide reconectar o un producto que falta deja la fuente en error con
 * el motivo en palabras (LinkedInLeads::sync).
 */
final class SyncLinkedInLeads implements ShouldBeUnique, ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = 120;

    public int $uniqueFor = 600;

    public function __construct(public string $workspaceIdValue, public string $sourceId)
    {
        $this->onQueue('default');
    }

    public function workspaceId(): string
    {
        return $this->workspaceIdValue;
    }

    public function uniqueId(): string
    {
        return $this->sourceId;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new SetWorkspaceContext];
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [60, 300];
    }

    public function handle(LinkedInLeads $leads): void
    {
        $source = LeadAdSource::query()->where('platform', LeadAdSource::LINKEDIN)->find($this->sourceId);
        if ($source === null || $source->status === 'disabled') {
            return;
        }
        try {
            $leads->sync($source);
        } catch (ConnectionError $e) {
            if (! $e->permanent) {
                throw $e; // pasajera: la cola reintenta
            }
        }
    }
}
