<?php

declare(strict_types=1);

namespace App\Domain\Capture\Console;

use App\Domain\Capture\LeadAds\RecoverAdLeads;
use App\Domain\Capture\Models\LeadAdSource;
use Illuminate\Console\Command;

/**
 * Una vez al día (0.80.0): revisa que no falte ningún lead de los formularios de cada página de Facebook conectada, también
 * las que están en error, por si ya se dejan leer (`RecoverAdLeads`).
 */
final class RecoverAdLeadsCommand extends Command
{
    protected $signature = 'igr:lead-ads:recover';

    protected $description = 'Encola la revisión diaria de los leads de anuncios de Meta que no llegaron';

    public function handle(): int
    {
        $count = 0;
        foreach (LeadAdSource::withoutWorkspaceScope()->where('platform', LeadAdSource::META)->whereIn('status', ['active', 'error'])->orderBy('id')->lazyById(100) as $source) {
            // Repartidas: con muchas páginas no salen todas a la vez.
            RecoverAdLeads::dispatch($source->workspace_id, $source->id)->delay(now()->addSeconds($count * 5));
            $count++;
        }
        $this->info("Páginas en revisión: {$count}.");

        return self::SUCCESS;
    }
}
