<?php

declare(strict_types=1);

namespace App\Domain\Capture;

use App\Domain\Capture\Console\MetaLeadCommand;
use App\Domain\Capture\Console\RecoverAdLeadsCommand;
use App\Domain\Capture\Console\SyncLinkedInLeadsCommand;
use App\Domain\Capture\Listeners\TeamOptInInbound;
use App\Domain\Capture\Listeners\WhatsAppLinkInbound;
use App\Domain\Capture\Listeners\WidgetClaimInbound;
use App\Domain\Inbox\Events\InboundMessageReceived;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * Captación sin tienda (rediseño v2 §11.3, modulos.md M12 y M18): páginas de captura alojadas en el hub (`/p/{slug}`),
 * QR para imprimir, chats de WhatsApp con atribución (`/p/w/{código}`) y leads de anuncios (Meta Lead Ads y
 * formularios de Google Ads y de LinkedIn, que se revisan cada 10 minutos). Rutas en routes/api/capture.php y routes/public/capture.php. «Recíbelo por WhatsApp» de los
 * popups y la ruleta (0.30.0, W3): `WidgetClaimInbound`, con la ruta en routes/public/onsite.php.
 */
final class ModuleServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Event::listen(InboundMessageReceived::class, WhatsAppLinkInbound::class);
        Event::listen(InboundMessageReceived::class, WidgetClaimInbound::class);
        Event::listen(InboundMessageReceived::class, TeamOptInInbound::class);

        if ($this->app->runningInConsole()) {
            $this->commands([SyncLinkedInLeadsCommand::class, MetaLeadCommand::class, RecoverAdLeadsCommand::class]);
        }
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('igr:lead-ads:linkedin')->everyTenMinutes()->withoutOverlapping()->onOneServer();
            // Los leads de Meta cuyo aviso se perdió (0.80.0): de día en Latinoamérica, que avisa al equipo.
            $schedule->command('igr:lead-ads:recover')->dailyAt('13:23')->withoutOverlapping()->onOneServer();
        });
    }
}
