<?php

declare(strict_types=1);

namespace App\Domain\HelpPage;

use App\Domain\HelpPage\Support\HelpCache;
use App\Domain\HelpPage\Support\HelpSlug;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\ServiceProvider;

/**
 * La página de ayuda del negocio (0.91.0, docs/diseno/casos-pqr-ayuda.md §6). Lo que se pinta va en caché y aquí se vacía cuando cambia algo que se
 * ve ahí, lo cambie quien lo cambie: la biblioteca, la ficha del agente, los datos del negocio o un número conectado.
 */
final class ModuleServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        KnowledgeSource::saved(function (KnowledgeSource $source): void {
            if ($source->wasRecentlyCreated || $source->wasChanged(['title', 'question', 'body', 'from_chat', 'public_at', 'public_topic', 'public_slug', 'public_checked'])) {
                HelpCache::bump($source->workspace_id);
            }
        });
        KnowledgeSource::deleted(fn (KnowledgeSource $source) => HelpCache::bump($source->workspace_id));
        // «Deshacer» trae de vuelta una respuesta que se había borrado, con su dirección: si entretanto la tomó otra, estrena una.
        KnowledgeSource::creating(function (KnowledgeSource $source): void {
            if ($source->public_slug !== null && KnowledgeSource::query()->where('workspace_id', $source->workspace_id)->where('public_slug', $source->public_slug)->exists()) {
                $taken = KnowledgeSource::query()->where('workspace_id', $source->workspace_id)->whereNotNull('public_slug')->toBase()->pluck('public_slug')->map(strval(...))->all();
                $source->public_slug = HelpSlug::free($source->public_slug, array_values($taken));
            }
        });
        AgentSettings::saved(function (AgentSettings $settings): void {
            if ($settings->wasRecentlyCreated || $settings->wasChanged(['profile', 'policies', 'public_profile'])) {
                HelpCache::bump($settings->workspace_id);
            }
        });
        // El correo y los números del negocio dicen qué es suyo y qué parece de alguien del equipo.
        Workspace::updated(function (Workspace $workspace): void {
            if ($workspace->wasChanged(['settings', 'name', 'country'])) {
                HelpCache::bump($workspace->id);
            }
        });
        ChannelAccount::saved(function (ChannelAccount $account): void {
            if ($account->wasRecentlyCreated || $account->wasChanged(['identity', 'status', 'removed_at'])) {
                HelpCache::bump($account->workspace_id);
            }
        });
        ChannelAccount::deleted(fn (ChannelAccount $account) => HelpCache::bump($account->workspace_id));
    }
}
