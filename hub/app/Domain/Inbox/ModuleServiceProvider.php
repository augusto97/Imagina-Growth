<?php

declare(strict_types=1);

namespace App\Domain\Inbox;

use App\Domain\Inbox\Console\VapidKeysCommand;
use App\Domain\Inbox\Contracts\ConversationAgent;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Events\InboundMessageReceived;
use App\Domain\Inbox\Listeners\OnInboundMessage;
use App\Domain\Inbox\Push\LogPushNotifier;
use App\Domain\Inbox\Push\PushNotifier;
use App\Domain\Inbox\Push\WebPushNotifier;
use App\Domain\Inbox\Support\NullConversationAgent;
use App\Domain\Inbox\Understanding\Transcription\ConfiguredTranscriber;
use App\Domain\Inbox\Understanding\Transcription\VoiceTranscriber;
use App\Domain\Inbox\Understanding\Voice\ConfiguredSynthesizer;
use App\Domain\Inbox\Understanding\Voice\VoiceSynthesizer;
use App\Domain\Intelligence\Ai\Features\Classifiers\AiInboundClassifier;
use App\Domain\Intelligence\Ai\Features\Classifiers\ClassifyInboundMessage;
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
        // Voz del agente (0.24.0): el motor elegido en Plataforma → Ajustes → IA.
        $this->app->bindIf(VoiceSynthesizer::class, ConfiguredSynthesizer::class);
    }

    public function boot(): void
    {
        Event::listen(InboundMessageReceived::class, OnInboundMessage::class);
        Event::listen(InboundMessageReceived::class, ClassifyInboundMessage::class);
        if ($this->app->runningInConsole()) {
            $this->commands([VapidKeysCommand::class]);
        }
    }
}
