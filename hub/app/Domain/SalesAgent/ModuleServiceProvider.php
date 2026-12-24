<?php

declare(strict_types=1);

namespace App\Domain\SalesAgent;

use App\Domain\Inbox\Contracts\ConversationAgent;
use App\Domain\Inbox\Events\InboundMessageReceived;
use App\Domain\Intelligence\Ai\Agent\Console\AgentActionsExpireCommand;
use App\Domain\Intelligence\Ai\Agent\Console\AgentEvalCommand;
use App\Domain\Intelligence\Ai\Agent\Console\AgentFollowUpsCommand;
use App\Domain\Intelligence\Ai\Agent\Console\AgentFrictionsCommand;
use App\Domain\Intelligence\Ai\Agent\Console\AgentOrganizeCommand;
use App\Domain\Intelligence\Ai\Agent\Console\AgentQuestionsCommand;
use App\Domain\Intelligence\Ai\Agent\Console\AgentReviewsCommand;
use App\Domain\Intelligence\Ai\Agent\Console\AgentScoreCommand;
use App\Domain\Intelligence\Ai\Agent\Console\OrderChecksCommand;
use App\Domain\Intelligence\Ai\Agent\Console\TeamQuestionsCommand;
use App\Domain\Intelligence\Ai\Agent\Listeners\ActionConfirmationReply;
use App\Domain\Intelligence\Ai\Agent\Models\AgentLesson;
use App\Domain\Intelligence\Ai\Agent\SalesAgent;
use App\Domain\Intelligence\Ai\Agent\Support\TaughtAnswers;
use App\Domain\Knowledge\Console\EmbedKnowledgeCommand;
use App\Domain\Knowledge\Console\RefreshWebPagesCommand;
use App\Domain\Knowledge\Contracts\KnowledgeRetriever;
use App\Domain\Knowledge\Contracts\TextEmbedder;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Knowledge\Support\HybridRetriever;
use App\Domain\Knowledge\Support\MlTextEmbedder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * Agente de ventas con IA (M11, inteligencia.md §6.7). El código vive en
 * `App\Domain\Intelligence\Ai\Agent`; este proveedor lo registra como el
 * `ConversationAgent` de la bandeja (reemplaza al `NullConversationAgent`) y liga
 * la búsqueda de su base de conocimiento (`App\Domain\Knowledge`, §6.8): híbrida,
 * por palabras y por significado (`HybridRetriever` con los vectores del servicio de
 * ML local, `MlTextEmbedder`; 0.7.0). Sin el servicio, es la búsqueda por palabras.
 * Desde la 0.22.0 escucha las confirmaciones de las acciones propias (`ActionConfirmationReply`) y vence las
 * confirmaciones y las revisiones que nadie respondió.
 */
final class ModuleServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(ConversationAgent::class, SalesAgent::class);
        $this->app->bind(KnowledgeRetriever::class, HybridRetriever::class);
        $this->app->singleton(TextEmbedder::class, MlTextEmbedder::class);
    }

    public function boot(): void
    {
        // El «Sí, confirmar» / «No» de una acción que cambia algo (0.22.0), en la cola `default`, fuera del webhook.
        Event::listen(InboundMessageReceived::class, ActionConfirmationReply::class);
        // Lo que el dueño le contestó y después corrigió en «Lo que sabe» (0.89.0): «Lo que más te frena» usa la de hoy.
        KnowledgeSource::updated(fn (KnowledgeSource $source) => TaughtAnswers::corrected($source));
        AgentLesson::updated(fn (AgentLesson $lesson) => TaughtAnswers::corrected($lesson));
        if ($this->app->runningInConsole()) {
            $this->commands([AgentEvalCommand::class, AgentFollowUpsCommand::class, AgentQuestionsCommand::class, AgentOrganizeCommand::class, AgentScoreCommand::class, EmbedKnowledgeCommand::class,
                AgentReviewsCommand::class, AgentActionsExpireCommand::class, RefreshWebPagesCommand::class]);
            $this->commands([TeamQuestionsCommand::class, OrderChecksCommand::class]);
            $this->commands([AgentFrictionsCommand::class]);
            // Seguimiento automático del agente (0.10.0).
            $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
                $schedule->command('igr:agent:follow-ups')->everyFifteenMinutes()->withoutOverlapping()->onOneServer();
                // «Te pregunta» (0.13.0): una vez al día por negocio, en su horario de oficina.
                $schedule->command('igr:agent:questions')->hourlyAt(17)->withoutOverlapping()->onOneServer();
                // «Ordena lo que sabe» (0.14.0): una vez al día como mucho y solo si algo de lo que sabe cambió.
                $schedule->command('igr:agent:organize')->hourlyAt(37)->withoutOverlapping()->onOneServer();
                // Las páginas web de la biblioteca (0.78.0): cada una se relee una vez a la semana, a las 9 de cada negocio.
                $schedule->command('igr:knowledge:refresh-web')->hourlyAt(27)->withoutOverlapping()->onOneServer();
                // «Calidad medible» (0.18.0): califica los chats que se cerraron o quedaron en calma.
                $schedule->command('igr:agent:score')->everyFifteenMinutes()->withoutOverlapping()->onOneServer();
                // «Acciones y revisor» (0.22.0): las revisiones vencidas y las confirmaciones sin respuesta.
                $schedule->command('igr:agent:reviews')->everyMinute()->withoutOverlapping()->onOneServer();
                // Lo que el agente le preguntó al equipo y nadie contestó a tiempo (0.87.0): el chat pasa a una persona.
                $schedule->command('igr:agent:team-questions')->everyMinute()->withoutOverlapping()->onOneServer();
                // Los pedidos de los que el agente quedó de avisar (0.87.0): si ya hay novedad, la cuenta.
                $schedule->command('igr:agent:order-checks')->everyTenMinutes()->withoutOverlapping()->onOneServer();
                $schedule->command('igr:agent:actions-expire')->everyFiveMinutes()->withoutOverlapping()->onOneServer();
                // «Lo que más te frena» (0.89.0): de madrugada en la hora de cada negocio, una vez por noche.
                $schedule->command('igr:agent:frictions')->hourlyAt(47)->withoutOverlapping()->onOneServer();
            });
        }
    }
}
