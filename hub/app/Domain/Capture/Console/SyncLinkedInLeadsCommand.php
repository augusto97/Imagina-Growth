<?php

declare(strict_types=1);

namespace App\Domain\Capture\Console;

use App\Domain\Capture\LeadAds\SyncLinkedInLeads;
use App\Domain\Capture\Models\LeadAdSource;
use Illuminate\Console\Command;

/**
 * Cada 10 minutos encola la revisión de los leads de LinkedIn de cada cuenta publicitaria activa (0.66.0). Las que
 * quedaron en error (falta reconectar o un producto de la app) no se revisan hasta que alguien las arregle.
 */
final class SyncLinkedInLeadsCommand extends Command
{
    protected $signature = 'igr:lead-ads:linkedin {--workspace= : ID público de un espacio de trabajo}';

    protected $description = 'Encola la revisión de los leads nuevos de los formularios de anuncios de LinkedIn';

    public function handle(): int
    {
        $query = LeadAdSource::withoutWorkspaceScope()->where('platform', LeadAdSource::LINKEDIN)->where('status', 'active')->orderBy('id');
        if (is_string($this->option('workspace'))) {
            $query->where('workspace_id', (string) preg_replace('/^ws_/', '', $this->option('workspace')));
        }
        $count = 0;
        foreach ($query->lazyById(100) as $source) {
            SyncLinkedInLeads::dispatch($source->workspace_id, $source->id);
            $count++;
        }
        $this->info("Cuentas de LinkedIn en revisión: {$count}.");

        return self::SUCCESS;
    }
}
