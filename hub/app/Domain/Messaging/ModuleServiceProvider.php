<?php

declare(strict_types=1);

namespace App\Domain\Messaging;

use App\Domain\Inbox\Events\InboundMessageReceived;
use App\Domain\Messaging\Calls\Console\SyncCallHoursCommand;
use App\Domain\Messaging\Calls\Listeners\ResyncCallHours;
use App\Domain\Messaging\Comments\Console\PollLinkedInCommentsCommand;
use App\Domain\Messaging\Console\CheckImaginaWhatsCommand;
use App\Domain\Messaging\Console\FillImaginaWhatsNamesCommand;
use App\Domain\Messaging\Console\MailSetupCommand;
use App\Domain\Messaging\Console\MailSilenceCommand;
use App\Domain\Messaging\Console\MailSweepCommand;
use App\Domain\Messaging\Console\PendingMailCommand;
use App\Domain\Messaging\Console\RecoverInboundCommand;
use App\Domain\Messaging\Console\RefreshSmsBalancesCommand;
use App\Domain\Messaging\Console\RefreshWhatsAppNumbersCommand;
use App\Domain\Messaging\Console\RepairSplitAccountsCommand;
use App\Domain\Messaging\Console\RequeueDeferredCommand;
use App\Domain\Messaging\Console\ResolveStuckMessagesCommand;
use App\Domain\Messaging\Console\SesSetupCommand;
use App\Domain\Messaging\Console\SubscribePageEchoesCommand;
use App\Domain\Messaging\Console\SyncImaginaWhatsRepliesCommand;
use App\Domain\Messaging\Console\SyncWhatsAppCostsCommand;
use App\Domain\Messaging\Console\SyncWhatsAppTemplatesCommand;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Email\Mailbox\GmailConfirmation;
use App\Domain\Messaging\Email\Mailbox\Mailboxes;
use App\Domain\Messaging\Email\Mailbox\MailTaker;
use App\Domain\Messaging\Email\Reception\ReceivingClients;
use App\Domain\Messaging\Email\Reception\Reception;
use App\Domain\Messaging\Forms\Listeners\ApplyChatFormReply;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Sending\DefaultMessageDispatcher;
use App\Domain\Messaging\Support\DnsResolver;
use App\Domain\Messaging\Support\SesClientFactory;
use App\Domain\Messaging\WebChat\WebChatPulse;
use App\Domain\Workspaces\Events\WorkspaceHoursChanged;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/** Mensajería (M07, hub/CLAUDE.md §8): despachador, drivers, webhooks y enlaces. */
final class ModuleServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(MessageDispatcher::class, DefaultMessageDispatcher::class);
        $this->app->singleton(SesClientFactory::class);
        $this->app->singleton(DnsResolver::class);
        // El código con el que Gmail confirma un reenvío (0.96.0): antes de que sea un correo más.
        $this->app->tag(GmailConfirmation::class, MailTaker::TAG);
    }

    public function boot(): void
    {
        // Llamadas de WhatsApp (0.35.0): si cambia el horario del negocio, el horario de llamadas se vuelve a mandar a Meta.
        Event::listen(WorkspaceHoursChanged::class, ResyncCallHours::class);
        // Formularios de WhatsApp (0.52.0): la respuesta de cotizar o calificar se aplica en la cola.
        Event::listen(InboundMessageReceived::class, ApplyChatFormReply::class);
        // Chat de la web (0.72.0, chat-web.md §9): el navegador se entera de lo nuevo sin preguntarle a la base cada vez.
        Message::saved(fn (Message $m) => WebChatPulse::messageSaved($m));
        Conversation::saved(fn (Conversation $c) => WebChatPulse::conversationSaved($c));
        if ($this->app->runningInConsole()) {
            $this->commands([RequeueDeferredCommand::class, ResolveStuckMessagesCommand::class, RecoverInboundCommand::class, SesSetupCommand::class, SyncImaginaWhatsRepliesCommand::class, CheckImaginaWhatsCommand::class, SyncCallHoursCommand::class, FillImaginaWhatsNamesCommand::class, PollLinkedInCommentsCommand::class, RefreshWhatsAppNumbersCommand::class, SyncWhatsAppTemplatesCommand::class, SyncWhatsAppCostsCommand::class, RefreshSmsBalancesCommand::class, RepairSplitAccountsCommand::class, SubscribePageEchoesCommand::class, PendingMailCommand::class]);
        }
        $this->receiveMail();
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('igr:messages:requeue')->everyMinute()->withoutOverlapping()->onOneServer();
            $schedule->command('igr:messages:stuck')->everyFiveMinutes()->withoutOverlapping()->onOneServer();
            // Mensajes que entraron y quedaron sin chat (0.75.0): la primera vez, toda la historia; después, los últimos días.
            $schedule->command('igr:messages:recover-inbound')->hourlyAt(7)->withoutOverlapping()->onOneServer();
            // Los correos que llegaron y no se terminaron de leer (0.96.0).
            $schedule->command('igr:mail:pending')->everyFiveMinutes()->withoutOverlapping()->onOneServer();
            // Los números y páginas que quedaron en dos cuentas al volver a conectarlos (0.77.0): por tandas hasta terminar.
            $schedule->command('igr:channels:repair-splits')->hourlyAt(41)->withoutOverlapping()->onOneServer();
            // Lo que el equipo responde desde Messenger (0.77.0): las páginas ya conectadas se suscriben una vez.
            $schedule->command('igr:messenger:echoes')->hourlyAt(53)->withoutOverlapping()->onOneServer();
            // Los comentarios de las páginas de LinkedIn (0.66.0): LinkedIn no avisa por webhook sin el ID de la app.
            $schedule->command('igr:linkedin:comments')->everyFiveMinutes()->withoutOverlapping()->onOneServer();
            // Lo que el equipo respondió desde la app de WhatsApp con Imagina Whats y no llegó por webhook (0.8.1).
            $schedule->command('igr:imagina-whats:sync-replies')->everyTenMinutes()->withoutOverlapping()->onOneServer();
            // Los números de Imagina Whats que se desvincularon del celular, y lo que faltó mientras tanto (0.77.0).
            $schedule->command('igr:imagina-whats:check')->everyFiveMinutes()->withoutOverlapping()->onOneServer();
            // El nombre de WhatsApp de quienes ya escribieron por Imagina Whats (0.36.3): solo los números pendientes.
            $schedule->command('igr:imagina-whats:names --pending')->hourlyAt(47)->withoutOverlapping()->onOneServer();
            // Los festivos del horario de llamadas de WhatsApp avanzan (Meta guarda hasta 20 y rechaza los pasados).
            // La calidad y el límite de los números oficiales de WhatsApp (0.69.9): el aviso de Meta ya no trae la calidad.
            $schedule->command('igr:whatsapp:numbers')->hourlyAt(17)->withoutOverlapping()->onOneServer();
            // Las plantillas de esos números, una vez al día (0.80.0): por si se perdió el aviso de Meta de una pausada o borrada.
            $schedule->command('igr:whatsapp:templates')->dailyAt('04:11')->withoutOverlapping()->onOneServer();
            // Lo que Meta dice que cobra por sus mensajes (0.80.0), con el día de ayer ya cerrado en Latinoamérica.
            $schedule->command('igr:whatsapp:costs')->dailyAt('10:43')->withoutOverlapping()->onOneServer();
            // El saldo de las cuentas de SMS (0.80.0), en la mañana de Latinoamérica: si queda poco, el aviso llega en horas de oficina.
            $schedule->command('igr:sms:balances')->dailyAt('13:27')->withoutOverlapping()->onOneServer();
            $schedule->command('igr:calls:sync-hours')->weeklyOn(1, '03:23')->withoutOverlapping()->onOneServer();
        });
    }

    /** Recibir correos (0.96.0, docs/diseno/correo-que-entra.md §6). */
    private function receiveMail(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([MailSetupCommand::class, MailSweepCommand::class, MailSilenceCommand::class]);
        }
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $amazon = fn (): bool => Reception::via() === Reception::AMAZON && Mailboxes::domain() !== null && app(ReceivingClients::class)->configured();
            $schedule->command('igr:mail:setup')->dailyAt('03:51')->when($amazon)->withoutOverlapping()->onOneServer();
            // Si algo faltó, cada hora hasta que esté: pudo ser Amazon, que no respondió.
            $schedule->command('igr:mail:setup')->hourlyAt(9)->when(fn (): bool => $amazon() && Reception::ready() && Reception::failing())->withoutOverlapping()->onOneServer();
            // Las direcciones a las que dejó de llegarles lo de siempre: el aviso sale de 9 a 18 en la hora de cada negocio.
            $schedule->command('igr:mail:silence')->hourlyAt(23)->withoutOverlapping()->onOneServer();
            $schedule->command('igr:mail:sweep')->everyTenMinutes()->when(fn (): bool => $amazon() && Reception::bucket() !== null)->withoutOverlapping()->onOneServer();
        });
    }
}
