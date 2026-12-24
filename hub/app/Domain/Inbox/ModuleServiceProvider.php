<?php

declare(strict_types=1);

namespace App\Domain\Inbox;

use App\Domain\Flows\Watches\WatchedMoment;
use App\Domain\Inbox\Console\InboxFinishInboundCommand;
use App\Domain\Inbox\Console\InboxIdleCommand;
use App\Domain\Inbox\Console\InboxLaterCommand;
use App\Domain\Inbox\Console\InboxRecoverMediaCommand;
use App\Domain\Inbox\Console\ReleaseHeldSendsCommand;
use App\Domain\Inbox\Console\VapidKeysCommand;
use App\Domain\Inbox\Console\WatchQueueCommand;
use App\Domain\Inbox\Contracts\ConversationAgent;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Events\InboundMessageReceived;
use App\Domain\Inbox\Listeners\OnInboundMessage;
use App\Domain\Inbox\Push\LogPushNotifier;
use App\Domain\Inbox\Push\PushNotifier;
use App\Domain\Inbox\Push\WebPushNotifier;
use App\Domain\Inbox\Quality\Console\ScorePeopleCommand;
use App\Domain\Inbox\Support\NullConversationAgent;
use App\Domain\Inbox\Tasks\ChatTaskInbound;
use App\Domain\Inbox\Tasks\ExpireChatTasksCommand;
use App\Domain\Inbox\Understanding\Transcription\ConfiguredTranscriber;
use App\Domain\Inbox\Understanding\Transcription\VoiceTranscriber;
use App\Domain\Inbox\Watches\ChatPending;
use App\Domain\Inbox\Watches\ChatUnanswered;
use App\Domain\Inbox\Watches\CustomerSilent;
use App\Domain\Intelligence\Ai\Features\Classifiers\AiInboundClassifier;
use App\Domain\Intelligence\Ai\Features\Classifiers\ClassifyInboundMessage;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/** M11 Bandeja: contratos por defecto (el agente de IA y el clasificador de IA los reemplazan) y el oyente de entrantes. */
final class ModuleServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bindIf(ConversationAgent::class, NullConversationAgent::class);
        // Fase 4 (fork N): con IA disponible clasifica Claude Haiku; si no, las palabras clave.
        $this->app->bindIf(InboundClassifier::class, AiInboundClassifier::class);
        // Web Push real con llaves VAPID; sin llaves, solo se registra en el log.
        $this->app->bindIf(PushNotifier::class, fn () => WebPushNotifier::configured() ? new WebPushNotifier : new LogPushNotifier);
        // Escucha (0.16.0): el proveedor de transcripción se lee en cada llamada (Plataforma → Ajustes → IA, en caliente).
        $this->app->bindIf(VoiceTranscriber::class, ConfiguredTranscriber::class);
        $this->app->tag([ChatUnanswered::class, CustomerSilent::class, ChatPending::class], WatchedMoment::TAG); // «Cuando algo no pasa» (0.93.0)
    }

    public function boot(): void
    {
        Event::listen(InboundMessageReceived::class, OnInboundMessage::class);
        Event::listen(InboundMessageReceived::class, ClassifyInboundMessage::class);
        // Acciones del chat (0.79.0): lo que responde la persona mientras corre una.
        Event::listen(InboundMessageReceived::class, ChatTaskInbound::class);
        if ($this->app->runningInConsole()) {
            $this->commands([VapidKeysCommand::class, InboxLaterCommand::class, InboxIdleCommand::class, ExpireChatTasksCommand::class, InboxRecoverMediaCommand::class, InboxFinishInboundCommand::class, WatchQueueCommand::class,
                ReleaseHeldSendsCommand::class, ScorePeopleCommand::class]);
        }
        // «Recuérdame» y «Enviar más tarde» (0.32.0, C7).
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('igr:inbox:later')->everyMinute()->withoutOverlapping()->onOneServer();
            // Cierre por inactividad (0.47.0, `CloseIdleChats`).
            $schedule->command('igr:inbox:idle')->everyTenMinutes()->withoutOverlapping()->onOneServer();
            // Acciones del chat sin respuesta (0.79.0).
            $schedule->command('igr:inbox:tasks')->everyFiveMinutes()->withoutOverlapping()->onOneServer();
            // Archivos que nunca se bajaron, como los enviados desde la app del celular antes de la 0.79.0 (`RecoverMissingMedia`).
            $schedule->command('igr:inbox:recover-media')->hourlyAt(27)->withoutOverlapping()->onOneServer();
            // Mensajes que se guardaron y se cortaron antes de quedar en la bandeja (0.84.0, `UnfinishedInbound`).
            $schedule->command('igr:inbox:finish-inbound')->everyFiveMinutes()->withoutOverlapping()->onOneServer();
            // «Avísame» de la pestaña «Ahora» (0.88.0, `WatchQueue`): solo los negocios donde alguien lo pidió.
            $schedule->command('igr:inbox:queue-watch')->everyFiveMinutes()->withoutOverlapping()->onOneServer();
            // «Deshacer un envío» (0.88.0, `HeldSends`): lo que nadie soltó a su hora.
            $schedule->command('igr:inbox:held')->everyMinute()->withoutOverlapping()->onOneServer();
            // De quién es la nota de los chats que se calificaron antes de la 0.88.0 (`ScorePeople`, sin IA).
            $schedule->command('igr:quality:people')->dailyAt('03:40')->withoutOverlapping()->onOneServer();
        });
    }
}
