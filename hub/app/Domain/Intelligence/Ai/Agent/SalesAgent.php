<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent;

use App\Domain\Bookings\Chat\ChatBookingIds;
use App\Domain\Bookings\Listeners\AppointmentReply;
use App\Domain\Capture\Forms\FormAnswers;
use App\Domain\Capture\Listeners\WhatsAppLinkInbound;
use App\Domain\Capture\Support\TeamOptIn;
use App\Domain\Capture\Support\WhatsAppOptIn;
use App\Domain\Capture\Support\WidgetClaimCode;
use App\Domain\Cases\Chat\CaseAgentTools;
use App\Domain\Cases\Chat\CaseClaims;
use App\Domain\Cases\Chat\CaseRunner;
use App\Domain\Cases\Chat\OpenedCase;
use App\Domain\Cases\Listeners\CaseClaimInbound;
use App\Domain\Consent\Policy\PolicyRequest;
use App\Domain\Consent\Policy\SendPolicy;
use App\Domain\Contacts\Models\Contact;
use App\Domain\HelpPage\Support\AnswerLinks;
use App\Domain\Inbox\Actions\SendInboxMessage;
use App\Domain\Inbox\Actions\SendTextParts;
use App\Domain\Inbox\Actions\UpdateConversation;
use App\Domain\Inbox\Contracts\ConversationAgent;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Inbox\Support\ChatInstructions;
use App\Domain\Inbox\Support\NothingToAnswer;
use App\Domain\Inbox\Support\ProductPhotos;
use App\Domain\Inbox\Support\ReadReceipts;
use App\Domain\Inbox\Support\ResponseClock;
use App\Domain\Inbox\Support\TeamStepsIn;
use App\Domain\Inbox\Support\Undelivered;
use App\Domain\Inbox\Understanding\MediaUnderstanding;
use App\Domain\Intelligence\Ai\Agent\Actions\ApplyChatOrganizing;
use App\Domain\Intelligence\Ai\Agent\Actions\AskTeam;
use App\Domain\Intelligence\Ai\Agent\Actions\HoldAgentReply;
use App\Domain\Intelligence\Ai\Agent\Actions\SendTurnFiles;
use App\Domain\Intelligence\Ai\Agent\Actions\TransferConversationAgent;
use App\Domain\Intelligence\Ai\Agent\FollowUp\FollowUpNudge;
use App\Domain\Intelligence\Ai\Agent\FollowUp\FollowUpPlan;
use App\Domain\Intelligence\Ai\Agent\FollowUp\FollowUpRoute;
use App\Domain\Intelligence\Ai\Agent\Jobs\RecoverAiChats;
use App\Domain\Intelligence\Ai\Agent\Jobs\RememberConversation;
use App\Domain\Intelligence\Ai\Agent\Jobs\TellTeamAnswer;
use App\Domain\Intelligence\Ai\Agent\Listeners\ActionConfirmationReply;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProcedure;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProfile;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Models\TeamQuestion;
use App\Domain\Intelligence\Ai\Agent\Moments\AgentMoments;
use App\Domain\Intelligence\Ai\Agent\Orders\OrderChecks;
use App\Domain\Intelligence\Ai\Agent\Products\StaleCatalog;
use App\Domain\Intelligence\Ai\Agent\Silence\NoReply;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConditions;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConfig;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConfigView;
use App\Domain\Intelligence\Ai\Agent\Support\AgentContext;
use App\Domain\Intelligence\Ai\Agent\Support\AgentLessons;
use App\Domain\Intelligence\Ai\Agent\Support\AgentMail;
use App\Domain\Intelligence\Ai\Agent\Support\AgentMemory;
use App\Domain\Intelligence\Ai\Agent\Support\AgentNews;
use App\Domain\Intelligence\Ai\Agent\Support\AgentRouter;
use App\Domain\Intelligence\Ai\Agent\Support\AgentRun;
use App\Domain\Intelligence\Ai\Agent\Support\MailContext;
use App\Domain\Intelligence\Ai\Agent\Support\MailTraffic;
use App\Domain\Intelligence\Ai\Agent\Support\OrderAttempts;
use App\Domain\Intelligence\Ai\Agent\Support\OwnThings;
use App\Domain\Intelligence\Ai\Agent\Support\PaymentClaims;
use App\Domain\Intelligence\Ai\Agent\Support\PromptBuilder;
use App\Domain\Intelligence\Ai\Agent\Support\RecentActions;
use App\Domain\Intelligence\Ai\Agent\Support\RepeatedQuestions;
use App\Domain\Intelligence\Ai\Agent\Support\ReplyBasis;
use App\Domain\Intelligence\Ai\Agent\Support\ReplyGuard;
use App\Domain\Intelligence\Ai\Agent\Support\ReplyStyle;
use App\Domain\Intelligence\Ai\Agent\Support\ReviewClaims;
use App\Domain\Intelligence\Ai\Agent\Support\ReviewTopics;
use App\Domain\Intelligence\Ai\Agent\Support\TeamPromises;
use App\Domain\Intelligence\Ai\Agent\Support\TeamQuestionCards;
use App\Domain\Intelligence\Ai\Agent\Support\TeamQuestions;
use App\Domain\Intelligence\Ai\Agent\Tools\AgentToolbox;
use App\Domain\Intelligence\Ai\Agent\Tools\ChargeTools;
use App\Domain\Intelligence\Ai\Agent\Tools\IdentityGate;
use App\Domain\Intelligence\Ai\Agent\Tools\SendFileTools;
use App\Domain\Intelligence\Ai\Agent\Tools\TeamQuestionTools;
use App\Domain\Intelligence\Ai\Agent\Tools\TransferTools;
use App\Domain\Intelligence\Ai\Contracts\AiGateway;
use App\Domain\Intelligence\Ai\Data\AiRequest;
use App\Domain\Intelligence\Ai\Data\AiResult;
use App\Domain\Intelligence\Ai\Data\AiTool;
use App\Domain\Intelligence\Ai\Exceptions\AiUnavailable;
use App\Domain\Intelligence\Ai\Features\Reactivation\ReactivationWriter;
use App\Domain\Intelligence\Ai\Support\LinkGuard;
use App\Domain\Intelligence\Ai\Support\PanelAi;
use App\Domain\Intelligence\Ai\Support\PiiScrubber;
use App\Domain\Intelligence\Ai\Support\UntrustedText;
use App\Domain\Knowledge\Actions\RecordKnowledgeGap;
use App\Domain\Measurement\AdChats\AdChatOrigin;
use App\Domain\Messaging\Channels\DriverRegistry;
use App\Domain\Messaging\Channels\ShowsTyping;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Forms\Support\ChatFormReplies;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\OtherAssistant\OtherAssistantWords;
use App\Domain\Messaging\Support\ProviderMessages;
use App\Domain\Messaging\Support\SharedContent;
use App\Domain\Messaging\Support\WhatsAppInteractive;
use App\Domain\Messaging\WebChat\ChatStore;
use App\Domain\Messaging\WebChat\WebChatPresence;
use App\Domain\SalesQuotes\Chat\QuoteButtonReply;
use App\Domain\Templates\Support\BusinessProfile;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Agente de ventas con IA de la bandeja (M11, inteligencia.md §6.7).
 *
 * Por cada mensaje de la persona: revisa las guardas (baja, límite por hora,
 * palabras o intención que siempre pasan a una persona, ventana de 24 h), llama al modelo con sus
 * herramientas y **valida la respuesta** con `ReplyGuard` antes de usarla: una
 * cifra que no salió de las herramientas, las políticas o la persona, o un precio
 * o stock sin consulta en vivo, se corrige una vez; si persiste, en `auto` pasa a
 * un humano sin enviar nada y en `assist` deja la sugerencia marcada para revisar.
 *
 * Modos: `auto` responde (mensaje de servicio, solo con la ventana abierta),
 * `assist` deja una sugerencia cifrada para el agente humano, `off` no hace nada.
 * Cada turno queda en `ai_agent_turns`.
 *
 * Agenda en el chat (M18): si una herramienta armó horarios para tocar, la respuesta
 * sale como botones o lista de WhatsApp; los toques los atiende `ChatBookingReply`, no
 * el modelo. Calificación: si la derivación manda a la web, la respuesta lleva el enlace.
 *
 * Cuándo responde y a quién (0.8.0) lo decide `AgentAttention` antes de despertarlo (`RunConversationAgent`). El
 * traspaso a una persona lo decide el modelo leyendo la conversación (`handoff_to_human` con motivo y resumen para el
 * equipo); las palabras y la intención de los ajustes son opcionales. Lo que escribe queda en la bandeja como de la IA.
 *
 * Base de conocimiento (0.5.0): la ficha va en el system y las cifras de la ficha y de
 * la biblioteca cuentan como hechos. Si el turno buscó en la biblioteca y no encontró
 * nada, la pregunta queda en «Preguntas sin responder» (`RecordKnowledgeGap`; nunca
 * en «Probar el agente»). Las fuentes que leyó van en `validation.sources`.
 *
 * Recuerda y aprende (0.12.0, inteligencia.md §6.9): lee todos los mensajes que la persona mandó seguidos (también los
 * del mismo segundo) y, si llega otro mientras prepara la respuesta, no la envía (turno `superseded`): el turno del
 * mensaje nuevo contesta todo junto. No vuelve a preguntar lo que ya preguntó y le respondieron (`RepeatedQuestions`, en
 * la misma corrección del estilo). Lo que la persona ya dijo (`AgentMemory`, de esta y otras conversaciones) va en el
 * contexto del turno y lo que aprendió del equipo (`AgentLessons`) en sus instrucciones; después de conversar, encola
 * `RememberConversation` para actualizar la memoria.
 *
 * Acciones y revisor (0.22.0, inteligencia.md §6.17): las acciones propias son herramientas (`ActionTools`) y lo que
 * devolvieron en el chat son hechos; la confirmación de una que cambia algo la atiende `ActionConfirmationReply`. Con el
 * revisor encendido y un tema delicado, en automático la respuesta espera la aprobación de una persona (`HoldAgentReply`).
 *
 * Varios agentes por función (0.23.0, inteligencia.md §6.18, docs/diseno/varios-agentes.md): sin agentes además del
 * principal todo sigue igual. Con agentes, al atender un chat sin agente decidido en el ciclo, `AgentRouter` elige cuál
 * (se guarda en `conversations.ai_agent_id` con el evento `agent_routed`) y el turno usa su vista efectiva
 * (`AgentConfig::forAgent`). Si el modelo pasa el chat a otro agente (`transfer_to_agent`), `TransferConversationAgent`
 * aplica los topes, el turno queda `transferred` sin enviar nada y el agente nuevo responde el mismo mensaje aquí mismo,
 * dentro del candado del chat, con quién se lo pasó y el resumen en el contexto del turno.
 *
 * Le pregunta al equipo lo que no sabe (0.87.0, inteligencia.md §6.22, docs/diseno/agente-pregunta-equipo.md): con `ask_team` la
 * pregunta queda con el turno (`AskTeam`, antes de enviar «lo confirmo con el equipo») y el chat sigue con la IA. Lo que ya
 * contestaron va en el contexto y es un hecho del turno (`TeamQuestions`), y `comeBack` vuelve al chat con la respuesta sin que el
 * cliente escriba (`TellTeamAnswer`). Una promesa de volver sin que nadie quede avisado no es una respuesta (`TeamPromises`).
 */
final class SalesAgent implements ConversationAgent
{
    /** Respuestas por conversación y hora (0.81.0): las que salieron, o las que se sugirieron en modo sugerencia. */
    public const MAX_TURNS_PER_HOUR = 30;

    /** Freno del gasto: turnos por hora aunque no hayan respondido (quien escribe sin parar los descarta uno tras otro). */
    private const MAX_ATTEMPTS_PER_HOUR = 90;

    /** Chat de la web (0.21.0): tope adicional de respuestas de la IA por conversación y hora; lo demás espera a una persona. */
    public const MAX_WEB_REPLIES_PER_HOUR = 60;

    private const HISTORY = 30;

    /** Cuántas letras lee de cada mensaje de un chat; de un correo, `MailContext::READS`. */
    private const READS = 2000;

    /**
     * Fallas de la IA en una respuesta (0.24.1): pasa el chat, pero sigue respondiendo lo que puede mientras nadie del
     * equipo lo atiende (`handoff`).
     */
    public const OWN_FAILURES = ['unverified_numbers', 'empty_reply', 'refusal', self::UNFINISHED];

    /** La respuesta quedó a medias o en un «déjame revisar…» y la corrección tampoco la terminó (0.78.0). */
    private const UNFINISHED = 'ai_failed';

    /** La IA no estaba (caída, sin cupo o apagada, 0.77.0): el chat espera a una persona o a que la IA vuelva (`RecoverAiChats`). */
    public const UNAVAILABLE = 'ai_unavailable';

    public function __construct(
        private readonly AiGateway $ai,
        private readonly AgentToolbox $toolbox,
        private readonly PromptBuilder $prompts,
        private readonly ReplyGuard $guard,
        private readonly MessageDispatcher $dispatcher,
        private readonly InboundClassifier $classifier,
        private readonly RecordKnowledgeGap $gaps,
        private readonly UpdateConversation $update,
        private readonly AgentRouter $router,
        private readonly TransferConversationAgent $transfers,
        private readonly ApplyChatOrganizing $organizing,
    ) {}

    public function onInbound(Conversation $conversation, Message $inbound): void
    {
        $settings = AgentSettings::current($conversation->workspace_id);
        $mode = (string) ($conversation->ai_mode ?: 'off');
        if (! $settings->enabled || ! in_array($mode, ['assist', 'auto'], true) || $inbound->direction !== 'in' || $inbound->conversation_id !== $conversation->id) {
            return;
        }
        // Un correo que alguien rescató de «Otros correos» (0.96.0) lo contesta una persona.
        if ($conversation->isMail() && (((array) $inbound->payload)['no_ai'] ?? false)) {
            return;
        }
        // El toque a un horario de la agenda lo atiende ChatBookingReply, el «Sí, quiero» de recibir novedades de un chat
        // con atribución WhatsAppLinkInbound y el «Confirmo»/«Reprogramar» de un recordatorio AppointmentReply (también
        // escritos como número en un canal sin botones): el agente no les contesta encima.
        $button = ((array) $inbound->payload)['button_payload'] ?? null;
        if (ChatBookingIds::is($button) || WhatsAppLinkInbound::isOptInButton($button) || in_array($button, AppointmentReply::BUTTONS, true)) {
            return;
        }
        // La respuesta de un formulario de cotizar o calificar (0.52.0) la atiende ApplyChatFormReply.
        if (ChatFormReplies::isForm($button)) {
            return;
        }
        // «Recíbelo por WhatsApp» de un popup o la ruleta (0.30.0, W3): el cupón lo entrega WidgetClaimInbound.
        $text = ((array) $inbound->payload)['text'] ?? null;
        if (is_string($text) && WidgetClaimCode::claim($text) !== null) {
            return;
        }
        // «Recibirlo por WhatsApp» de la página de un caso (0.91.0): le contesta CaseClaimInbound. Y los botones del recordatorio de una
        // cotización (0.92.0), QuoteButtonReply.
        if (CaseClaimInbound::handles($conversation, $inbound) || QuoteButtonReply::handles($inbound)) {
            return;
        }
        // Acciones y revisor (0.22.0): la confirmación de una acción la atiende ActionConfirmationReply, y con una respuesta
        // esperando la aprobación de una persona la IA no vuelve a responder en el chat.
        if (ActionConfirmationReply::handles($conversation, $inbound) || $conversation->ai_review_turn_id !== null) {
            return;
        }
        // Nunca se queda conversando con una máquina (0.96.0).
        if ($conversation->isMail() && ($stop = MailTraffic::stops($conversation, $inbound)) !== null) {
            $this->leaveMail($conversation, $inbound, $mode, $stop);

            return;
        }
        // Lo evidente (0.96.2): se despidió y ya se le contestó, o del otro lado hay una máquina. Los correos tienen lo suyo, arriba.
        if ($mode === 'auto' && ! $conversation->isMail() && ($stop = NoReply::before($conversation, $inbound)) !== null) {
            $turn = AgentTurn::query()->create(['workspace_id' => $conversation->workspace_id, 'conversation_id' => $conversation->id, 'inbound_message_id' => $inbound->id,
                'mode' => $mode, 'is_test' => false, 'status' => 'skipped', 'ai_agent_id' => $conversation->ai_agent_id, 'latency_ms' => 0]);
            $turn->forceFill(['status' => $this->staySilent($conversation, $turn, $stop)])->save();

            return;
        }
        $this->turn($conversation, $inbound, $mode, $settings, true, true);
    }

    /**
     * No le contesta (0.96.2, `NoReply`) y el chat deja de esperar: el equipo no recibe un aviso por un «gracias». Con un bot que insiste, le queda a
     * una persona sin escribirle nada más. Devuelve en qué queda el turno.
     */
    private function staySilent(Conversation $conversation, AgentTurn $turn, string $reason): string
    {
        $turn->forceFill(['handoff_reason' => $reason]);
        if ($reason === NoReply::LOOP) {
            $this->update->handoff($conversation, $reason, 'ai');

            return 'handoff';
        }
        WebChatPresence::stopTyping($conversation->workspace_id, $conversation->id);
        $conversation->forceFill(['awaiting_since' => null])->save();
        ConversationEvent::record($conversation->workspace_id, $conversation->id, 'ai_quiet', 'ai', ['reason' => $reason]);
        event(new InboxUpdated($conversation->workspace_id, $conversation->publicId(), 'ai_quiet', $conversation->assignee_id));

        return 'skipped';
    }

    /** No le contesta a ese correo (`MailTraffic`): si atendía sola, le queda a una persona y no le escribe nada más; con borradores, no hay borrador. */
    private function leaveMail(Conversation $conversation, Message $inbound, string $mode, string $reason): void
    {
        AgentTurn::query()->create(['workspace_id' => $conversation->workspace_id, 'conversation_id' => $conversation->id, 'inbound_message_id' => $inbound->id,
            'mode' => $mode, 'is_test' => false, 'status' => $mode === 'auto' ? 'handoff' : 'blocked', 'handoff_reason' => $reason, 'ai_agent_id' => $conversation->ai_agent_id]);
        if ($mode === 'auto') {
            $this->update->handoff($conversation, $reason, 'ai');
        }
    }

    public function suggest(Conversation $conversation, ?Message $message = null): ?string
    {
        $settings = AgentSettings::current($conversation->workspace_id);
        if (! $settings->enabled) {
            return null;
        }
        // Sugerir sobre un mensaje en particular del cliente (0.16.0): la conversación hasta ese mensaje.
        $last = $message !== null && $message->conversation_id === $conversation->id && $message->direction === 'in'
            ? $message
            : Message::query()->where('conversation_id', $conversation->id)->asked()->orderByDesc('id')->first();
        if ($last === null) {
            return null;
        }
        // Con todos los cupos del panel tomados no llega a empezar un turno (0.84.0, `PanelAi`).
        PanelAi::enter();
        // Sobre un mensaje elegido, los que llegaron después no la cancelan (la persona pidió sugerir sobre ese).
        $turn = $this->turn($conversation, $last, 'assist', $settings, $message === null);
        if ($turn->status === 'failed') {
            throw self::failure($turn);
        }

        return $turn->status === 'suggested' ? $turn->suggestion : null;
    }

    /** Por qué quedó en `failed` un turno: quien lo pidió desde el panel lee el motivo y no «no tengo una sugerencia» (0.84.0). */
    public static function failure(AgentTurn $turn): AiUnavailable
    {
        $why = (array) ($turn->validation ?? []);
        $text = fn (string $key): ?string => is_string($why[$key] ?? null) ? $why[$key] : null;

        return new AiUnavailable($text('error') ?? 'provider', errorCode: $text('error_code'), detail: $text('error_detail'));
    }

    /**
     * «Probar el agente»: la misma lógica sobre una conversación escrita en el panel,
     * con las herramientas reales de la tienda conectada y sin enviar nada. Desde la 0.17.0 prueba el borrador del estudio
     * (`$config = 'draft'`, por defecto) o lo publicado (`'published'`), puede probar un procedimiento que todavía no está
     * activo y fijar la situación (en horario o fuera, cliente nuevo o que ya compró, canal, si llegó de un anuncio).
     *
     * Varios agentes (0.23.0): `$agent` prueba un agente (su clave o `main`) o, con `route`, deja que lo elijan las reglas
     * con la situación de la prueba (sin cuenta). Si el modelo pasa el chat, el agente nuevo responde en la misma prueba
     * con los mismos topes de un chat. Con agentes, el turno que responde guarda en `validation` `agent` ({key, name,
     * avatar}), `routed` ({rule, topic} o null) y `transfers` ([{from, to, reason}]).
     *
     * `$moments` (0.93.0): «Pruébalo» contesta con los avisos del momento, como un chat; un caso de prueba, sin ellos.
     *
     * `$mail` (0.96.0): cómo escribe los correos según lo que se está cambiando y todavía no se guardó (`AgentMail::VOICE`).
     *
     * @param  list<array{role: 'user'|'assistant', content: string}>  $history
     * @param  array<string, mixed>|null  $situation
     * @param  array<string, mixed>|null  $mail
     */
    public function sandbox(Workspace $workspace, array $history, ?AgentProcedure $procedure = null, ?array $situation = null, string $config = 'draft', ?string $agent = null, bool $moments = true, ?array $mail = null): AgentTurn
    {
        $team = AgentConfig::for($workspace->id, $config);
        $history = self::normalize(array_map(fn (array $m) => $m['role'] === 'user' ? ['role' => 'user', 'content' => UntrustedText::clean($m['content'])] : $m, $history),
            ($situation['channel'] ?? null) === Channel::Email->value ? MailContext::READS : self::READS);
        $multi = $team->agents !== [];
        $routed = null;
        $key = $agent;
        if ($multi && $agent === 'route') {
            $probe = new AgentRun($workspace, $team->settings, null, null, null, true);
            $last = '';
            foreach ($history as $m) {
                $last = $m['role'] === 'user' ? $m['content'] : $last;
            }
            // Las líneas de antes del último mensaje, sin correos ni teléfonos (como `ClassificationContext`).
            $lines = array_map(fn (array $m) => ['from' => $m['role'] === 'user' ? 'cliente' : 'negocio', 'text' => mb_substr((string) PiiScrubber::scrub($m['content']), 0, 300)],
                array_slice(array_slice($history, 0, -1), -6));
            $decision = $this->router->decide($workspace->id, $team, AgentConditions::situation($probe, Channel::WhatsApp, null, $situation), null, $last, $lines);
            $routed = ['rule' => $decision->rule, 'topic' => $decision->topic];
            $key = $decision->agent;
        }
        $current = $multi ? $team->find($key) : null;
        $previous = null;
        for ($hop = 0; ; $hop++) {
            $view = AgentConfig::forAgent($team, $current?->key);
            $settings = $view->settings;
            if ($mail !== null) {
                $settings = (clone $settings)->setAttribute('mail', AgentMail::normalize(array_replace($settings->mailRules(), $mail)));
            }
            $run = new AgentRun($workspace, $settings, ChatStore::of($workspace->id, null), null, null, true);
            $run->situation = $situation;
            $run->withoutMoments = ! $moments;
            $run->procedures = $view->procedures;
            if ($multi) {
                self::joinTeam($run, $view, $previous);
            }
            // «Probar este procedimiento» (0.17.0): también uno apagado, en lugar del que tenga su misma clave.
            if ($procedure !== null) {
                $run->procedures = [...array_values(array_filter($run->procedures, fn (AgentProcedure $p) => $p->key !== $procedure->key)), $procedure];
            }
            $run->proceduresLoaded = true;
            $turn = $this->respond($run, $history, 'assist', null);
            if (! $multi || $turn->status !== 'transferred' || $run->transferRequest === null || $hop > TransferConversationAgent::MAX_PER_MESSAGE) {
                break;
            }
            [$previous, $current] = [$run, $team->find($run->transferRequest['agent'])];
        }
        if ($multi) {
            $turn->forceFill(['validation' => (array) ($turn->validation ?? []) + ['agent' => $current?->brief() ?? AgentConfig::mainBrief($team->settings),
                'routed' => $routed, 'transfers' => $run->transfers]])->save();
        }

        return $turn;
    }

    /**
     * «Preparar otra respuesta» del revisor (0.22.0, `ResolveAgentReview::regenerate`): un turno `assist` nuevo sobre el
     * último mensaje del cliente, que después queda como la revisión pendiente.
     */
    public function draftForReview(Conversation $conversation): ?AgentTurn
    {
        $settings = AgentSettings::current($conversation->workspace_id);
        $last = Message::query()->where('conversation_id', $conversation->id)->asked()->orderByDesc('id')->first();
        if (! $settings->enabled || $last === null) {
            return null;
        }
        PanelAi::enter();

        return $this->turn($conversation, $last, 'assist', $settings, false);
    }

    /**
     * Seguimiento automático (0.10.0; completo desde la 0.73.0, `AgentFollowUp`): el cliente dejó de responder y la IA
     * retoma la conversación con un mensaje corto desde lo último que hablaron, por donde diga `$route`. Si la conversación
     * ya terminó, el modelo responde OMITIR: no se envía nada (el turno queda `skipped`) y no hay más seguimientos en este
     * ciclo. Quien llama ya revisó que el chat lo necesite y que se le pueda escribir (`SendAgentFollowUp`).
     *
     * @param  bool  $ask  el mensaje lleva la pregunta de permiso (`FollowUpRoute::asksPermission`)
     */
    public function followUp(Conversation $conversation, FollowUpPlan $plan, FollowUpRoute $route, bool $ask = false): AgentTurn
    {
        $settings = AgentSettings::current($conversation->workspace_id);
        $workspace = Workspace::query()->findOrFail($conversation->workspace_id);
        $contact = $conversation->contact_id !== null ? Contact::query()->find($conversation->contact_id) : null;
        // El seguimiento lo escribe el agente del chat (0.23.0) y no pasa el chat a otro agente.
        $team = self::team($workspace->id, $settings);
        $view = AgentConfig::forAgent($team, self::agentOf($conversation, $team)?->key);
        $run = new AgentRun($workspace, $view->settings, ChatStore::of($workspace->id, $conversation), $conversation, $contact);
        [$run->procedures, $run->proceduresLoaded] = [$view->procedures, true];
        if ($team->agents !== []) {
            self::joinTeam($run, $view);
            $run->transferTargets = [];
        }
        $run->memory = AgentMemory::for($contact, $settings);
        $run->formAnswers = $contact !== null ? FormAnswers::forAi($contact->id) : [];
        $run->chatInstructions = ChatInstructions::texts($conversation);
        $rows = Undelivered::said(Message::query()->where('conversation_id', $conversation->id))->orderByDesc('created_at')->orderByDesc('id')->limit(self::HISTORY)->get()->reverse();
        $seenUntil = $rows->max('id');
        $history = [];
        foreach ($rows as $m) {
            $text = $m->direction === 'in' ? SharedContent::forAi((array) $m->payload) : SharedContent::withoutSentFiles((array) $m->payload);
            if ($text !== '') {
                $history[] = self::line($m, $text);
            }
        }
        [$run->followUpRoute, $run->followUpPlan, $run->followUpAsks] = [$route, $plan, $ask];
        $history[] = ['role' => 'user', 'content' => FollowUpNudge::text($plan, $route, CarbonImmutable::instance($conversation->last_outbound_at ?? now()))];

        return $this->respond($run, self::normalize($history), 'auto', null, true, is_string($seenUntil) ? $seenUntil : null);
    }

    /**
     * Vuelve al chat con una novedad sin que el cliente haya escrito (0.87.0): la respuesta del equipo a lo que preguntó o lo que
     * prometió revisar de un pedido. Usa las mismas herramientas y la misma revisión de cifras que cualquier respuesta, pero no pasa
     * por las palabras ni las intenciones de los traspasos ni por el revisor: no contesta un mensaje y el dato lo dio una persona o
     * la tienda. Si no se pudo escribir, el turno queda `failed` sin despedirse ni pasar el chat: lo decide quien llama, que ya
     * revisó que se le pueda escribir (`TellTeamAnswer` y `TellOrderNews`, dentro del candado del chat).
     */
    public function comeBack(Conversation $conversation, AgentNews $news): AgentTurn
    {
        $settings = AgentSettings::current($conversation->workspace_id);
        $workspace = Workspace::query()->findOrFail($conversation->workspace_id);
        $contact = $conversation->contact_id !== null ? Contact::query()->find($conversation->contact_id) : null;
        $team = self::team($workspace->id, $settings);
        $view = AgentConfig::forAgent($team, self::agentOf($conversation, $team)?->key);
        $run = new AgentRun($workspace, $view->settings, ChatStore::of($workspace->id, $conversation), $conversation, $contact);
        [$run->procedures, $run->proceduresLoaded] = [$view->procedures, true];
        if ($team->agents !== []) {
            self::joinTeam($run, $view);
            $run->transferTargets = [];
        }
        $run->memory = AgentMemory::for($contact, $settings);
        $run->formAnswers = $contact !== null ? FormAnswers::forAi($contact->id) : [];
        $run->chatInstructions = ChatInstructions::texts($conversation);
        $run->news = $news;
        $rows = Undelivered::said(Message::query()->where('conversation_id', $conversation->id))->orderByDesc('created_at')->orderByDesc('id')->limit(self::HISTORY)->get()->reverse();
        $seenUntil = $rows->max('id');
        $history = [];
        foreach ($rows as $m) {
            $text = $m->direction === 'in' ? SharedContent::forAi((array) $m->payload) : SharedContent::withoutSentFiles((array) $m->payload);
            if ($text !== '') {
                $history[] = self::line($m, $text);
            }
        }
        $history = self::normalize($history, $conversation->isMail() ? MailContext::READS : self::READS);
        // La novedad va entera: `normalize` recorta cada mensaje.
        $note = implode("\n", $news->notes);
        $end = count($history) - 1;
        if ($end >= 0 && $history[$end]['role'] === 'user') {
            $history[$end] = ['role' => 'user', 'content' => $history[$end]['content']."\n".$note];
        } else {
            $history[] = ['role' => 'user', 'content' => $note];
        }

        return $this->respond($run, $history, 'auto', null, false, is_string($seenUntil) ? $seenUntil : null);
    }

    /**
     * @param  bool  $watchNewer  si llega otro mensaje mientras prepara, no responde (`superseded`)
     * @param  bool  $route  varios agentes (0.23.0): si el chat no tiene agente decidido en el ciclo, lo deciden las reglas
     *                       (solo al atender un mensaje, con el candado del chat de `RunConversationAgent`)
     */
    private function turn(Conversation $conversation, Message $inbound, string $mode, AgentSettings $settings, bool $watchNewer = true, bool $route = false): AgentTurn
    {
        $workspace = Workspace::query()->findOrFail($conversation->workspace_id);
        $contact = $conversation->contact_id !== null ? Contact::query()->find($conversation->contact_id) : null;
        $team = self::team($workspace->id, $settings);
        $multi = $team->agents !== [];
        $agent = ! $multi ? null : ($route ? $this->routeChat($conversation, $inbound, $team, $workspace, $contact) : self::agentOf($conversation, $team));
        $site = ChatStore::of($workspace->id, $conversation);
        $history = $this->history($conversation, $inbound);
        $mail = $conversation->isMail() ? $inbound : null;
        $previous = null;
        // Con un traspaso a otro agente, el agente nuevo responde el mismo mensaje en la siguiente vuelta (los topes de
        // `TransferConversationAgent` cortan antes: a la tercera pasa a una persona).
        for ($hop = 0; ; $hop++) {
            $view = AgentConfig::forAgent($team, $agent?->key);
            $run = new AgentRun($workspace, $view->settings, $site, $conversation, $contact);
            [$run->procedures, $run->proceduresLoaded] = [$view->procedures, true];
            if ($multi) {
                self::joinTeam($run, $view, $previous);
            }
            $run->mail = $mail;
            $run->memory = AgentMemory::for($contact, $settings);
            $run->formAnswers = $contact !== null ? FormAnswers::forAi($contact->id) : [];
            $run->chatInstructions = ChatInstructions::texts($conversation);
            self::readMedia($run, $conversation, $inbound);
            $ad = AdChatOrigin::shown($workspace->id, $conversation->id, 7) ?? [];
            // El título y el texto por separado (0.87.0): si uno trae una orden, el otro igual sirve.
            $said = implode('. ', array_filter(array_map(fn (?string $text) => UntrustedText::line((string) $text, 700), [$ad['title'] ?? null, $ad['body'] ?? null])));
            $run->ad = $said !== '' ? $said : null;
            $run->quoted = self::quoteOf($conversation, $inbound);
            $run->optOutDoubt = (((array) $inbound->payload)['optout_doubt'] ?? false) === true;
            $turn = $this->respond($run, $history, $mode, $inbound, false, $watchNewer ? (string) $inbound->id : null);
            if (! $multi || $turn->status !== 'transferred' || $run->transferRequest === null || $hop > TransferConversationAgent::MAX_PER_MESSAGE) {
                break;
            }
            [$previous, $agent] = [$run, $team->find($run->transferRequest['agent'])];
        }
        // Después de conversar (si el modelo leyó el chat), la IA actualiza lo que recuerda de la persona, fuera de la
        // respuesta y en la cola `ai`. Un traspaso por palabra clave o con la ventana cerrada no gasta una llamada más.
        if ($contact !== null && (int) $turn->tokens_in > 0 && in_array($turn->status, ['replied', 'suggested', 'handoff', 'superseded'], true) && $settings->learningRules()['memory']) {
            RememberConversation::dispatch($workspace->id, $conversation->id)->delay(max(0, (int) config('igr-ai.learning.memory_delay_seconds', 45)));
        }

        return $turn;
    }

    /**
     * @param  list<array{role: 'user'|'assistant', content: string}>  $history
     * @param  string|null  $seenUntil  el mensaje más nuevo que leyó: si después llega otro de la persona, no responde
     */
    private function respond(AgentRun $run, array $history, string $mode, ?Message $inbound, bool $followUp = false, ?string $seenUntil = null): AgentTurn
    {
        $started = microtime(true);
        $turn = AgentTurn::query()->create([
            'workspace_id' => $run->workspace->id, 'conversation_id' => $run->conversation?->id, 'inbound_message_id' => $inbound?->id,
            'mode' => $mode, 'is_test' => $run->isTest, 'status' => 'failed', 'ai_agent_id' => $run->agent?->id,
        ]);
        $run->turnId = $turn->id;
        // En el chat de la web, si falta comprobar quién es (0.90.0), la IA no recibe lo que se sabe de esa persona.
        IdentityGate::prepare($run, $mode, $followUp);
        // Las reglas (baja, traspaso, alcance) miran solo el mensaje que se está atendiendo: el historial
        // une los entrantes seguidos y una «BAJA» de antes no debe bloquear la pregunta de ahora.
        $current = $inbound !== null ? SharedContent::forAi((array) $inbound->payload) : null;
        $last = $current ?? ($history !== [] ? (string) end($history)['content'] : '');
        $customerTexts = array_values(array_map(fn (array $m) => (string) $m['content'], array_filter($history, fn (array $m) => $m['role'] === 'user')));
        // Todo lo que escribió desde lo último que dijo el negocio: «¿cuánto vale?» y enseguida «gracias» sigue siendo una pregunta (0.96.2).
        $asked = $history !== [] && end($history)['role'] === 'user' ? (string) end($history)['content'] : $last;
        // Lo que contestó otro asistente (0.87.0) no lo dijo ella: ni sus cifras ni sus enlaces respaldan nada.
        $run->otherAssistant = OtherAssistantWords::in($customerTexts) || ($run->quoted['from'] ?? null) === 'other';
        $customerTexts = array_map(OtherAssistantWords::without(...), $customerTexts);
        // Lo que recuerda de la persona salió de sus mensajes: sus cifras cuentan como dichas por ella.
        if ($run->memory !== null) {
            $customerTexts = [...$customerTexts, ...$run->memory['facts']];
        }
        $customerTexts = [...$customerTexts, ...$run->formAnswers];
        $run->customerTexts = $customerTexts;
        // Lo que el negocio ya le dijo en este chat (0.24.1: la IA, que pasó esta misma revisión, y el equipo): repetir esas
        // cifras, como el precio que ya le dio, no es inventarlas.
        $said = array_values(array_map(fn (array $m) => (string) $m['content'], array_filter($history, fn (array $m) => $m['role'] === 'assistant')));
        // Lo que citó (0.27.0): si es un mensaje del negocio, sus cifras ya se dijeron; si es suyo, son de la persona.
        if ($run->quoted !== null) {
            if ($run->quoted['from'] === 'business') {
                $said[] = $run->quoted['text'];
            } elseif ($run->quoted['from'] === 'customer') {
                $customerTexts[] = $run->quoted['text'];
                $run->customerTexts = $customerTexts;
            }
        }

        // Escucha y ve (0.16.0): mandó una nota de voz, una foto o un PDF que no se pudo entender y nada más: le pide que lo
        // escriba o pasa el chat (`handoff_rules.unreadable_media`), sin gastar una llamada al modelo.
        if (! $followUp && $inbound !== null && trim((string) $current) === '' && ($unreadable = MediaUnderstanding::unreadable($inbound)) !== null) {
            return $this->finish($turn, $started, $this->unreadable($run, $turn, $mode, $unreadable));
        }

        // Un seguimiento no atiende un mensaje del cliente: no pasan las reglas de bajas ni de palabras; que se le pueda
        // escribir ya lo decidió `FollowUpRoute`.
        $blocked = match (true) {
            $followUp => $run->conversation === null || $run->followUpRoute?->via === null ? 'blocked' : null,
            // Vuelve con una novedad (0.87.0): tampoco atiende un mensaje del cliente.
            $run->news !== null => $run->conversation === null || ! self::windowOpen($run->conversation) ? 'blocked' : null,
            default => $this->guards($run, $turn, $mode, $last, $inbound, $history),
        };
        if ($blocked !== null) {
            return $this->finish($turn, $started, $blocked);
        }

        $account = $run->conversation !== null ? ChannelAccount::query()->find($run->conversation->channel_account_id) : null;
        $channel = $run->channel();
        // «Escribiendo…» en WhatsApp oficial mientras se prepara la respuesta (0.6.0): solo cuando el agente contesta solo.
        if ($mode === 'auto' && $account !== null && $inbound !== null) {
            $this->typing($account, $inbound, ReadReceipts::on($run->workspace));
        }
        // Los procedimientos activos y publicados (0.17.0): el índice va en el system y el detalle se abre con open_procedure.
        // Desde la 0.23.0, solo los del agente del turno (`AgentConfig::forAgent`).
        if (! $run->proceduresLoaded) {
            $run->procedures = AgentConfig::forAgent(AgentConfig::published($run->workspace->id), $run->agent?->key)->procedures;
            $run->proceduresLoaded = true;
        }
        // Ordenar el chat (0.24.0): solo cuando atiende solo o en «Pruébalo», nunca en una sugerencia ni en un seguimiento.
        // Con un «gracias», pasar el chat se piensa dos veces (0.96.3, `handoff_to_human`).
        $run->saidBye = $inbound !== null && $run->conversation !== null && $mode === 'auto' && ! $followUp && NothingToAnswer::settled($run->conversation, $inbound);
        $run->organizing = ($mode === 'auto' && ! $followUp && $run->news === null) || $run->isTest;
        // Mandar archivos (0.87.0): también en una sugerencia, donde los manda la persona; en un seguimiento nadie los pidió.
        $run->sendsFiles = ! $followUp;
        // Lo que le preguntó al equipo (0.87.0): si puede preguntar, qué espera y qué ya le contestaron. Las cifras de lo que preguntó
        // cuentan como las del cliente: una talla sí, un precio no.
        TeamQuestions::prepare($run, $mode, $followUp);
        // Los pedidos de los que quedó de avisar (0.87.0): si ya hay novedad, la cuenta en esta respuesta.
        OrderChecks::prepare($run, $mode, $followUp);
        // El caso que abrió en este chat y nadie le ha contado a la persona (0.93.0): lo cuenta en esta respuesta.
        $cases = OwnThings::mode($run->settings, OwnThings::OPEN_CASE) !== OwnThings::OFF;
        if ($cases && $mode === 'auto' && ! $followUp && $run->conversation !== null) {
            $run->openedCase = OpenedCase::untold($run->workspace, $run->conversation, $run->contact);
        }
        $run->seenUntil = $seenUntil;
        // Los avisos del momento (0.93.0): los que valen ahora, los mismos hasta que termina esta respuesta. Un caso de prueba no los usa:
        // comprueba lo que el agente sabe siempre.
        $run->moments = $run->withoutMoments ? [] : AgentMoments::forReply($run->workspace);
        $customerTexts = [...$customerTexts, ...array_map(fn (TeamQuestion $q) => $q->question, $run->teamQuestions)];
        $tools = $this->toolbox->for($run);
        $alreadyTalking = $run->otherAssistant || collect($history)->contains(fn (array $m) => $m['role'] === 'assistant');
        $run->mayStaySilent = $alreadyTalking && ! $followUp && $run->news === null && $channel !== Channel::Email && ($mode === 'auto' || $run->isTest);
        $lessons = AgentLessons::active($run->workspace->id);
        // Varios agentes (0.23.0): la función del agente y a quién puede pasar el chat; sin agentes, null (el mismo system).
        $team = $run->multiAgent ? ['name' => $run->agent?->name, 'description' => $run->agent?->description, 'targets' => $run->transferTargets] : null;
        $request = new AiRequest($run->workspace->id, 'sales_agent', $this->prompts->system($run->workspace, $run->settings, $channel,
            array_map(fn (AiTool $t) => $t->name, $tools), AgentLessons::prompt($lessons), $run->procedures, $team, $run->productFile() !== null), self::withContext($history, AgentContext::for($run, $channel, $alreadyTalking)));
        $calls = [];
        $usage = ['in' => 0, 'out' => 0, 'cached' => 0, 'cost' => 0.0];
        $model = null;
        $steps = max(2, min(10, (int) $run->settings->max_steps));
        // Un correo (0.96.0) tiene su propio largo y sale sin la firma que haya escrito: la pone el envío.
        $byMail = $channel === Channel::Email;
        $maxChars = $byMail ? AgentMail::LENGTHS[$run->settings->mailRules()['length']] : ReplyStyle::maxChars($run->settings->personalityRules()['length']);
        $format = fn (string $text): string => $byMail ? MailContext::unsigned($run, ReplyStyle::format($text, $channel)) : ReplyStyle::format($followUp ? $text : NoReply::strip($text), $channel);
        try {
            $result = $this->ai->withTools($request, $tools, $steps);
            [$calls, $model] = [$result->toolCalls, $result->model];
            $usage = self::add($usage, $result);
            // Alguien del equipo se encargó mientras la IA pensaba (0.84.0): no hace falta corregir la respuesta ni pasar el chat.
            if (self::teamSteppedIn($run, $turn, $mode, $seenUntil, $followUp)) {
                $turn->forceFill(['tool_calls' => self::summarize($calls), 'model' => $model, 'tokens_in' => $usage['in'], 'tokens_out' => $usage['out'],
                    'tokens_cached' => $usage['cached'], 'cost_usd' => $usage['cost'], 'cart_id' => $run->cartId]);

                return $this->finish($turn, $started, 'superseded');
            }
            // Varios agentes (0.23.0): pasó el chat a otro agente. Lo que haya escrito no sale (le responde el otro); si
            // también pidió una persona, gana la persona.
            if ($run->transferRequest !== null && $run->handoffReason === null) {
                $turn->forceFill(['tool_calls' => self::summarize($calls), 'model' => $model, 'tokens_in' => $usage['in'], 'tokens_out' => $usage['out'],
                    'tokens_cached' => $usage['cached'], 'cost_usd' => $usage['cost'], 'cart_id' => $run->cartId,
                    'validation' => ['transfer' => ['to' => $run->transferRequest['agent'], 'reason' => $run->transferRequest['reason']]]]);
                $run->transferCalls = [...$run->transferCalls, ...array_values(array_filter($calls, fn (array $c) => $c['name'] !== TransferTools::NAME))];
                $this->organized($run, $turn, false);

                return $this->finish($turn, $started, $this->transfer($run, $turn, $mode, $inbound));
            }
            $run->transferRequest = null;
            // Decidió que ya no hace falta contestar o que le escribe un bot (0.96.2). Si la persona sí esperaba algo, se le pide la respuesta.
            $silence = $run->mayStaySilent && $run->handoffReason === null && ! $result->refused() ? NoReply::read($result->text) : null;
            if ($silence !== null) {
                $ended = NoReply::valid($silence, $run, $asked);
                if ($ended) {
                    $turn->forceFill(['tool_calls' => self::summarize($calls), 'model' => $model, 'tokens_in' => $usage['in'], 'tokens_out' => $usage['out'],
                        'tokens_cached' => $usage['cached'], 'cost_usd' => $usage['cost']]);
                    if ($run->conversation === null) {
                        $turn->forceFill(['handoff_reason' => $silence]);

                        return $this->finish($turn, $started, 'skipped');
                    }
                    // Escribió otra vez mientras tanto: ese mensaje tiene su propio turno, que lo lee todo.
                    if ($seenUntil !== null && self::newerInbound($run->conversation, $seenUntil)) {
                        $turn->forceFill(['handoff_reason' => 'superseded']);

                        return $this->finish($turn, $started, 'superseded');
                    }
                    $this->organized($run, $turn, true);

                    return $this->finish($turn, $started, $this->staySilent($run->conversation, $turn,
                        $silence === NoReply::AUTOMATIC && NoReply::insists($run->conversation, $turn) ? NoReply::LOOP : $silence));
                }
                $result = $this->ai->withTools($request->followUp($result->text, NoReply::ANSWER_IT), $tools, $steps);
                $calls = [...$calls, ...$result->toolCalls];
                $usage = self::add($usage, $result);
            }
            // Lo que consultaron los agentes que pasaron este mensaje también respalda las cifras (0.23.0).
            // Y lo que contestó una persona del equipo o lo que la tienda ya sabe de un pedido (0.87.0).
            $prior = [...$run->transferCalls, ...TeamQuestions::facts($run), ...OrderChecks::facts($run)];
            $reply = $format(trim($result->text));
            // Los datos que aprendió del equipo (aprobados) valen como la ficha, y las instrucciones del negocio
            // (0.17.0: las escribe el dueño, sus cifras son del negocio). La instrucción del equipo en este chat y lo
            // que se lee en los comprobantes (0.16.0) también son hechos.
            $facts = $run->settings->profileTexts() + ['lessons' => AgentLessons::facts($lessons), 'instructions' => $run->settings->instructionsText(),
                'chat_instructions' => implode("\n", $run->chatInstructions), 'shared_media' => implode("\n", $run->mediaFacts),
                // Los avisos del momento los escribió el negocio (0.93.0): sus cifras valen como las de la ficha.
                'moments' => implode("\n", array_column($run->moments, 'text')),
                // Lo que devolvieron las acciones propias de este chat en las últimas 24 h (0.22.0).
                'actions' => RecentActions::facts($run),
                // Los cobros que el negocio le dejó hacer (0.80.0): puede decir cuánto es antes de mandar el enlace.
                'charges' => ChargeTools::facts($run),
                // Cómo se llaman los archivos que puede mandar (0.87.0).
                'files' => SendFileTools::facts($run),
                // Los enlaces de la página de ayuda que lee en la ficha (0.91.0): las cifras de una dirección no son un dato inventado.
                'help_links' => implode("\n", AnswerLinks::all($run->workspace)),
                // El número y la fecha del caso que todavía le tiene que contar (0.93.0).
                'case' => (string) $run->openedCase?->text,
                // El único horario de Tu negocio (0.34.0, A11), que va en la ficha del system.
                'business_hours' => (string) PromptBuilder::schedule($run->workspace)];
            // Los dominios del negocio: un enlace solo sale si es de ahí o si lo dio una herramienta (0.67.0, E3).
            $own = LinkGuard::ownHosts($run->workspace->id);
            $check = $this->guard->check($reply, [...$prior, ...$calls], $facts, $customerTexts, $said, $own);
            $style = self::styleIssues($reply, $maxChars, $history);
            // Ningún pago dado por bueno, haya o no comprobante (0.42.0): un «ya te pagué» escrito no lo vuelve cierto.
            // Salvo que una persona del equipo le haya dicho que ese pago llegó, o que la tienda tenga el pedido pagado (0.87.0).
            $claims = PaymentClaims::confirms($reply) && ! TeamQuestions::confirmsPayment($run) && ! OrderChecks::confirmsPayment($run);
            // Ni un caso que no quedó abierto, ni una devolución o una fecha que nadie decidió (0.93.0). Solo si el negocio le deja abrir casos.
            $caseClaims = $cases ? CaseClaims::in($reply, CaseClaims::given($run, $calls, $reply)) : [];
            // Se cortó o solo promete revisar (0.78.0): nadie va a volver a escribirle, así que eso no es una respuesta.
            $unfinished = self::unfinished($run, $result, $reply);
            // Prometió volver y nadie quedó avisado, o se le pasó darle lo que el equipo ya contestó (0.87.0).
            $loose = self::loosePromise($run, $reply, $last);
            $tellsNow = $mode === 'auto' && $reply !== '' && $run->handoffReason === null && ! self::skipsNews($run, $reply);
            $untold = $tellsNow ? TeamQuestions::untold($run, $reply) : [];
            $untoldOrders = $tellsNow ? OrderChecks::untold($run, $reply) : [];
            // Dio como seguro un precio o un «sí hay» de un catálogo de hace días (0.95.0): la tienda no está en vivo.
            $old = StaleCatalog::in($run, $reply, [...$prior, ...$calls], $said);
            $stale = $old?->unsure === true ? $old->correction($run) : '';
            $attempts = [$check + ['style' => $style] + ($claims ? ['payment_claim' => true] : []) + ($caseClaims !== [] ? ['case_claim' => $caseClaims] : []) + ($unfinished ? ['unfinished' => true] : [])
                + ($loose ? ['loose_promise' => true] : []) + ($untold !== [] ? ['untold' => count($untold)] : []) + ($untoldOrders !== [] ? ['untold_orders' => count($untoldOrders)] : [])
                + ($stale !== '' ? ['stale_catalog' => true] : [])];
            // Una sola corrección: cifras sin respaldo o un precio sin consultar (lo que importa), un pago dado por bueno y,
            // de paso, cómo suena.
            if ($run->handoffReason === null && ! $result->refused() && ($unfinished || ($reply !== '' && (! $check['ok'] || $style !== [] || $claims || $caseClaims !== [] || $loose || $untold !== [] || $untoldOrders !== [] || $stale !== '')))) {
                $correction = trim(($loose ? TeamPromises::CORRECTION : ($unfinished ? (SendFileTools::claims($run, $reply) ? SendFileTools::CORRECTION : ReplyStyle::UNFINISHED) : '')).' '.(! $check['ok'] ? self::correction($check, in_array('get_product', array_map(fn (AiTool $t) => $t->name, $tools), true)) : ''));
                $correction = trim($correction.' '.($untold !== [] ? TeamQuestions::untoldCorrection($untold) : '').' '.($untoldOrders !== [] ? OrderChecks::untoldCorrection($untoldOrders) : ''));
                $correction = trim($correction.' '.$stale);
                $correction = trim($correction.' '.($claims ? PaymentClaims::correction($run->hasReceipt) : '').' '.($caseClaims !== [] ? CaseClaims::correction($caseClaims, $run) : '').' '.($style !== [] ? ReplyStyle::correction($style, $byMail) : ''));
                $retry = $this->ai->withTools($request->followUp($reply !== '' ? $reply : '…', $correction), $tools, $steps);
                $calls = [...$calls, ...$retry->toolCalls];
                $usage = self::add($usage, $retry);
                $retried = $format(trim($retry->text));
                $retriedCheck = $this->guard->check($retried, [...$prior, ...$calls], $facts, $customerTexts, $said, $own);
                $retriedStyle = self::styleIssues($retried, $maxChars, $history);
                // Si la reescritura sale vacía o con cifras sin respaldo y la primera estaba bien de cifras, queda la primera.
                $stillUnfinished = self::unfinished($run, $retry, $retried);
                if ($retried !== '' && ($unfinished || (! $stillUnfinished && ($retriedCheck['ok'] || ! $check['ok'])))) {
                    [$result, $reply, $check, $style, $unfinished] = [$retry, $retried, $retriedCheck, $retriedStyle, $stillUnfinished];
                }
                // Si en la corrección le preguntó al equipo (0.87.0), lo que ya había prometido vale.
                $unfinished = self::unfinished($run, $result, $reply);
                $attempts[] = $retriedCheck + ['style' => $retriedStyle] + ($stillUnfinished ? ['unfinished' => true] : []);
            }
            // Un enlace que no es del negocio no sale nunca (0.67.0, E3): si la corrección no lo quitó, se quita del texto.
            // El log no lleva el texto ni los enlaces.
            if ($check['links'] !== [] && $reply !== '') {
                $reply = LinkGuard::strip($reply, $check['links']);
                Log::info('igr.agent.link_blocked', ['workspace' => $run->workspace->id, 'turn' => $turn->id, 'links' => count($check['links'])]);
                $attempts[] = ['links_removed' => count($check['links'])];
                $check = $this->guard->check($reply, [...$prior, ...$calls], $facts, $customerTexts, $said, $own);
            }
            // Antes de pasar el chat por una cifra (0.24.1): una última vez, que responda sin ella. Una cifra que no puede
            // respaldar no es motivo para dejar sin respuesta lo demás que dijo la persona. En automático y en «Pruébalo».
            if (! $check['ok'] && ($mode === 'auto' || $run->isTest) && ! $followUp && $run->handoffReason === null && ! $result->refused() && $reply !== '') {
                $final = $this->ai->withTools($request->followUp($reply, self::withoutNumbers($check)), $tools, $steps);
                $calls = [...$calls, ...$final->toolCalls];
                $usage = self::add($usage, $final);
                $bare = $format(trim($final->text));
                $bareCheck = $this->guard->check($bare, [...$prior, ...$calls], $facts, $customerTexts, $said, $own);
                if ($bare !== '' && $bareCheck['ok'] && ! self::unfinished($run, $final, $bare)) {
                    [$result, $reply, $check, $style, $unfinished] = [$final, $bare, $bareCheck, self::styleIssues($bare, $maxChars, $history), false];
                }
                $attempts[] = $bareCheck + ['without_numbers' => true];
            }
            // Nunca un pago dado por bueno: si la corrección también lo confirma, sale el texto fijo.
            if ($reply !== '' && PaymentClaims::confirms($reply) && ! TeamQuestions::confirmsPayment($run) && ! OrderChecks::confirmsPayment($run)) {
                [$reply, $unfinished] = [PaymentClaims::safeReply($run->hasReceipt), false];
                $attempts[] = ['payment_claim' => 'replaced'];
                TeamQuestions::askPayment($run, $last); // ese texto dice que el equipo lo verifica: que alguien lo sepa (0.87.0)
            }
            // Y lo mismo con los casos (0.93.0): lo que sale en su lugar es cierto, así que sus cifras no se vuelven a revisar.
            if ($cases && $reply !== '' && ! $result->refused() && CaseClaims::in($reply, CaseClaims::given($run, $calls, $reply)) !== []) {
                [$reply, $unfinished, $style] = [CaseClaims::safe($run), false, []];
                $attempts[] = ['case_claim' => 'replaced'];
                $check = $this->guard->check('', [], [], []);
            }
            // Si la corrección lo volvió a dar como seguro, o si nadie ha dicho de cuándo es, lo dice el código (0.95.0).
            $old = $reply !== '' && ! $result->refused() ? StaleCatalog::in($run, $reply, [...$prior, ...$calls], $said) : null;
            if ($old !== null) {
                $reply = $old->fix($run, $reply, $last);
                $attempts[] = ['stale_catalog' => 'dated'];
            }
            // Si le pregunta al equipo (0.87.0), el cliente se entera de que se lo van a confirmar y, con el negocio cerrado, de cuándo.
            $loose = self::loosePromise($run, $reply, $last);
            if (! $result->refused() && $run->handoffReason === null) {
                $reply = TeamQuestions::promised($run, $reply);
            }
            // Lo que autorizó el equipo y dejó un enlace (0.90.0): el mensaje que lo cuenta lo lleva siempre.
            if (! $result->refused()) {
                $reply = TeamQuestions::withLinks($run, $reply);
            }
            // El caso (0.93.0): el resumen que se confirma, o su número, su fecha y su enlace, van siempre, aunque el modelo no los escriba.
            if (! $result->refused() && ! $followUp) {
                if ($run->caseToConfirm !== null && $run->openedCase === null) {
                    [$reply, $unfinished] = [CaseRunner::withSummary($reply, $run->caseToConfirm), $reply !== '' && $unfinished];
                }
                if ($run->openedCase !== null) {
                    [$reply, $unfinished] = [$run->openedCase->told($reply), $reply !== '' && $unfinished];
                }
            }
            if ($run->handoffReason !== null) {
                $run->handoffSummary = TeamQuestions::forTheTeam($run, $run->handoffSummary);
            }
            // Eligió un archivo y no escribió nada (0.87.0): el archivo es la respuesta, no un motivo para pasar el chat.
            if ($reply === '' && $run->files !== [] && $run->handoffReason === null && ! $result->refused()) {
                [$reply, $unfinished] = [SendFileTools::withoutWords($run), false];
            }
            $sources = array_map(fn (string $id, string $title) => ['id' => $id, 'title' => $title], array_keys($run->knowledgeSources), array_values($run->knowledgeSources));
            // El resumen del traspaso de la prueba se muestra en el chat de prueba; el de un chat real va cifrado en la
            // conversación y en su nota, no aquí.
            $validation = ['attempts' => $attempts, 'ok' => $check['ok'], 'style' => $style, 'sources' => $sources]
                + ($run->isTest && $run->handoffSummary !== null ? ['handoff_summary' => $run->handoffSummary] : [])
                + ($run->teamNotified !== null ? ['team_notified' => $run->teamNotified] : [])
                // Los procedimientos que abrió (0.17.0): «Pruébalo» los muestra y la 0.18.0 los califica.
                + ($run->openedProcedures !== [] ? ['procedures' => array_values($run->openedProcedures)] : [])
                // Los archivos que eligió mandar (0.87.0): los que van, los que salieron y los que ya no se pudieron.
                + ($run->files !== [] ? ['files' => array_values($run->files)] : [])
                // En una sugerencia y en «Pruébalo» no se le pregunta a nadie: se ve qué preguntaría (0.87.0).
                // Tampoco se le pide permiso (0.90.0): se ve qué quería hacer.
                + (($run->asksTeam === 'preview' || $run->asksPermission === 'preview') && $run->teamAsks !== [] ? ['ask_team' => TeamQuestionCards::pack($run)] : []);
            // «En qué se basó» (0.87.0): qué leyó, consultó y recordaba, con nombres y sin resultados; se ve en cada mensaje de la IA.
            $basis = ReplyBasis::of($run, array_values([...$prior, ...$calls]), count($lessons));
            $turn->forceFill(['tool_calls' => self::summarize($calls), 'validation' => $validation, 'basis' => $basis, 'model' => $model,
                'tokens_in' => $usage['in'], 'tokens_out' => $usage['out'], 'tokens_cached' => $usage['cached'], 'cost_usd' => $usage['cost'], 'cart_id' => $run->cartId]);
            // Guardados antes de que salga el texto: si el proceso se cae a mitad, `InterruptedTurns` manda los que falten.
            if ($run->files !== []) {
                $turn->save();
            }
            // Buscó en la biblioteca y no encontró: el dueño lo ve en «Preguntas sin responder» para completarla.
            // Si se la preguntó al equipo (0.87.0), la aprende de lo que contesten.
            if (! $run->isTest && ! $followUp && $run->news === null && $run->teamAsks === [] && $run->knowledgeSearches > 0 && ! $run->knowledgeFound && $last !== '') {
                $this->gaps->handle($run->workspace->id, $last);
            }

            if ($run->news !== null && ($said = self::newsOutcome($run, $turn, $result, $reply, $check['ok'], $unfinished || $loose)) !== null) {
                return $this->finish($turn, $started, $said);
            }
            if ($run->handoffReason !== null && ! $followUp) {
                $status = $this->handoff($run, $turn, $mode, $run->handoffReason, $reply !== '' && $check['ok'] && ! $result->cut() ? $reply : null);
                $this->organized($run, $turn, false);

                return $this->finish($turn, $started, $status);
            }
            if ($followUp && ($reply === '' || $run->handoffReason !== null || $result->refused() || str_contains(mb_strtoupper($reply), FollowUpNudge::SKIP))) {
                $turn->forceFill(['handoff_reason' => 'follow_up_skipped']);
                self::stopFollowUps($run, 'finished');

                return $this->finish($turn, $started, 'skipped');
            }
            if ($result->refused() || $reply === '') {
                return $this->finish($turn, $started, $this->handoff($run, $turn, $mode, $result->refused() ? 'refusal' : 'empty_reply'));
            }
            if ((! $check['ok'] || $unfinished) && $followUp) {
                // Un seguimiento con cifras sin respaldo o a medias no sale ni pasa el chat: el cliente no preguntó nada.
                $turn->forceFill(['handoff_reason' => 'follow_up_unverified', 'flagged' => true]);
                self::stopFollowUps($run, 'unverified');

                return $this->finish($turn, $started, 'skipped');
            }
            // Sigue prometiendo volver y nadie le preguntó al equipo (0.87.0): el chat pasa a una persona, con esa misma respuesta.
            if ($loose && $check['ok'] && ! $result->cut()) {
                return $this->finish($turn, $started, $this->handoff($run, $turn, $mode, 'needs_person', $reply));
            }
            if (! $check['ok'] || $unfinished) {
                if ($mode === 'assist') {
                    $turn->forceFill(['status' => 'suggested', 'suggestion' => $reply, 'flagged' => true, 'review_status' => 'needs_fix']);

                    return $this->finish($turn, $started, null);
                }

                return $this->finish($turn, $started, $this->handoff($run, $turn, $mode, $check['ok'] ? self::UNFINISHED : 'unverified_numbers'));
            }
        } catch (AiUnavailable $e) {
            // Qué contestó Anthropic (clave estable y detalle sin secretos): el chat de prueba y la revisión de un turno lo muestran.
            $turn->forceFill(['validation' => ['error' => $e->reason, 'error_code' => $e->errorCode, 'error_detail' => $e->detail],
                'tool_calls' => self::summarize($calls), 'model' => $model, 'tokens_in' => $usage['in'], 'tokens_out' => $usage['out'],
                'tokens_cached' => $usage['cached'], 'cost_usd' => $usage['cost'] > 0 ? $usage['cost'] : null]);

            // Un seguimiento que no se pudo escribir se intenta más tarde: el cliente no preguntó nada, no hay qué pasar.
            // Lo mismo si volvía con una novedad (0.87.0): lo decide quien lo mandó a volver (`TellTeamAnswer`, `TellOrderNews`).
            return $this->finish($turn, $started, $mode === 'auto' && ! $followUp && $run->news === null ? $this->unavailable($run, $turn, $e) : 'failed');
        }

        // La persona escribió otra vez mientras se preparaba la respuesta: esta ya no contesta todo lo que dijo. No sale; el
        // turno de su mensaje nuevo (que espera el candado del chat) responde todo junto.
        if ($run->conversation !== null && $seenUntil !== null && self::newerInbound($run->conversation, $seenUntil)) {
            $turn->forceFill(['handoff_reason' => 'superseded']);

            return $this->finish($turn, $started, 'superseded');
        }
        // O alguien del equipo se encargó mientras se corregía la respuesta (0.84.0).
        if (self::teamSteppedIn($run, $turn, $mode, $seenUntil, $followUp)) {
            return $this->finish($turn, $started, 'superseded');
        }

        // La derivación a la web de la calificación: el enlace va siempre, aunque el modelo no lo escriba.
        if ($run->requiredLink !== null && ! str_contains($reply, $run->requiredLink)) {
            $reply = rtrim($reply)."\n".$run->requiredLink;
        }
        if ($run->quote !== null && ! $run->quote->isIn($reply)) {
            $reply = rtrim($reply)."\n".$run->quote->url; // y el de la cotización (0.92.0)
        }
        // El revisor (0.22.0): con un tema delicado, en automático la respuesta espera la aprobación de una persona; en
        // sugerencia (y en «Pruébalo») solo se marca. Un seguimiento no pide revisión.
        $topic = $followUp || $run->news !== null ? null : ReviewTopics::detect($run->settings, $run->reviewRequest['topic'] ?? null, $last, $run->classification);
        if ($topic !== null) {
            $validation = (array) ($turn->validation ?? []);
            $validation['review'] = ReviewTopics::describe($run->settings, $topic);
            $turn->forceFill(['approval_topic' => $topic, 'validation' => $validation]);
            // Un tema delicado en el que además le falta un dato (0.87.0) lo atiende una persona. También si ya tenía lista una cotización
            // (0.92.0): queda en borrador y la manda quien sigue con el chat.
            if ($mode === 'auto' && $run->conversation !== null && ($run->teamAsks !== [] || $run->quote !== null)) {
                $run->handoffSummary = $run->reviewRequest['why'] ?? null;

                return $this->finish($turn, $started, $this->handoff($run, $turn, $mode, 'sensitive'));
            }
            if ($mode === 'auto' && $run->conversation !== null) {
                OrderChecks::schedule($run, $turn, $reply); // lo que prometa de un pedido vale desde ya (0.87.0)
                app(HoldAgentReply::class)->handle($run, $turn, $run->conversation, $reply, $topic);
                $this->organized($run, $turn, false);

                return $this->finish($turn, $started, 'awaiting_approval');
            }
        }
        if ($mode === 'assist') {
            // La persona del equipo envía texto: las opciones para tocar van escritas.
            $suggestion = $run->interactive !== null ? WhatsAppInteractive::asText(WhatsAppInteractive::withBody($run->interactive, $reply)) : $reply;
            $turn->forceFill(['status' => 'suggested', 'suggestion' => $suggestion]);
            // «Pruébalo» (0.24.0): lo que habría ordenado en el chat se ve debajo de la respuesta.
            $this->organized($run, $turn, true);

            return $this->finish($turn, $started, null);
        }

        if ($followUp) {
            if (! $this->sendFollowUp($run, $turn, $reply)) {
                $turn->forceFill(['handoff_reason' => 'follow_up_denied']);

                return $this->finish($turn, $started, 'skipped');
            }

            return $this->finish($turn, $started, null);
        }

        // La pregunta al equipo queda antes de enviar (0.87.0): si el proceso se cae en medio, alguien ya sabe que el cliente espera.
        if ($run->teamAsks !== [] && $run->conversation !== null) {
            app(AskTeam::class)->handle($run, $turn, $run->conversation);
        }
        OrderChecks::schedule($run, $turn, $reply); // también lo que quedó de avisar de un pedido
        $telling = TeamQuestions::claim($run, $turn, $reply);
        $orders = OrderChecks::claim($run, $turn, $reply);
        $sent = $this->send($run, $turn, $reply);
        TeamQuestions::told($telling, $turn, $sent);
        OrderChecks::told($orders, $turn, $sent);
        if ($sent && $telling !== [] && $run->conversation !== null) {
            $this->update->aiBack($run->conversation, TellTeamAnswer::REASON); // le tocaba a una persona y ya la dio la IA
        }
        if ($sent && $orders !== [] && $run->conversation !== null) {
            $this->update->aiBack($run->conversation, OrderChecks::REASON);
        }
        if (! $sent && $run->news !== null) {
            $turn->forceFill(['handoff_reason' => 'send_denied']);

            return $this->finish($turn, $started, 'failed');
        }
        if ($sent) {
            $this->sendPhotos($run, $turn);
            $this->sendFiles($run, $turn);
            if ($run->conversation !== null) {
                $this->update->aiBack($run->conversation, self::UNAVAILABLE);
            }
        }
        $status = $sent ? null : $this->handoff($run, $turn, $mode, 'send_denied');
        $this->organized($run, $turn, $sent);

        return $this->finish($turn, $started, $status);
    }

    /**
     * Lo que el agente pidió ordenar en el chat (0.24.0): se aplica cuando el turno terminó bien y queda en
     * `validation.organize` (en «Pruébalo», lo que habría hecho). `$replied`: la respuesta salió (solo así cierra).
     */
    private function organized(AgentRun $run, AgentTurn $turn, bool $replied): void
    {
        $done = $this->organizing->handle($run, $replied);
        if ($done !== []) {
            $turn->forceFill(['validation' => [...(array) ($turn->validation ?? []), 'organize' => $done]]);
        }
    }

    /**
     * Pasar el chat a otro agente (0.23.0, §3.4). En un chat, `TransferConversationAgent` aplica los topes y lo guarda; en
     * «Pruébalo», los mismos topes con lo que pasó en la prueba. Pasado un tope, a una persona (`agent_loop`).
     */
    private function transfer(AgentRun $run, AgentTurn $turn, string $mode, ?Message $inbound): ?string
    {
        $request = (array) $run->transferRequest;
        $toKey = (string) ($request['agent'] ?? AgentProfile::MAIN);
        $reason = (string) ($request['reason'] ?? '');
        if ($run->conversation === null) {
            $last = $run->transfers !== [] ? $run->transfers[count($run->transfers) - 1] : null;
            $loop = $toKey === $run->agentKey() || ($last !== null && $last['from'] === $toKey) || count($run->transfers) >= TransferConversationAgent::MAX_PER_MESSAGE;
        } else {
            $to = $toKey === AgentProfile::MAIN ? null : AgentProfile::query()->where('workspace_id', $run->workspace->id)->where('key', $toKey)->first();
            $loop = ($toKey !== AgentProfile::MAIN && $to === null)
                || $this->transfers->handle($run->conversation, $inbound, $run->agent, $to, $reason, (string) ($request['summary'] ?? ''), $turn) === 'loop';
        }
        if ($loop) {
            $run->transferRequest = null;

            return $this->handoff($run, $turn, $mode, 'agent_loop');
        }
        $run->transfers[] = ['from' => $run->agentKey(), 'to' => $toKey, 'reason' => $reason];
        $turn->forceFill(['handoff_reason' => mb_substr('agent:'.$toKey, 0, 64)]);

        return 'transferred';
    }

    /**
     * @param  list<array{role: 'user'|'assistant', content: string}>  $history
     * @return string|null el estado si el turno no llega al modelo
     */
    private function guards(AgentRun $run, AgentTurn $turn, string $mode, string $text, ?Message $inbound = null, array $history = []): ?string
    {
        if (trim($text) === '') {
            $turn->forceFill(['handoff_reason' => 'no_text']);

            return 'blocked';
        }
        $classification = $this->classifier->classify($run->workspace->id, $text);
        $run->classification = $classification;
        if ($classification->optOut()) {
            $turn->forceFill(['handoff_reason' => 'optout']);

            return 'blocked';
        }
        if ($run->conversation !== null) {
            // Los intentos con la IA caída no cuentan (0.77.0): si no, al volver el chat ya estaría en su tope.
            $recent = AgentTurn::query()->where('conversation_id', $run->conversation->id)->where('id', '!=', $turn->id)
                ->where(fn ($q) => $q->whereNull('handoff_reason')->orWhere('handoff_reason', '!=', self::UNAVAILABLE))
                ->where('created_at', '>=', now()->subHour())->limit(self::MAX_ATTEMPTS_PER_HOUR)->get(['status', 'reply_message_id']);
            $replies = $recent->filter(fn (AgentTurn $t) => $t->reply_message_id !== null || $t->status === 'suggested')->count();
            if ($replies >= self::MAX_TURNS_PER_HOUR || $recent->count() >= self::MAX_ATTEMPTS_PER_HOUR || self::webRepliesExhausted($run->conversation) || self::talkedAllDay($run->conversation)) {
                return $this->handoff($run, $turn, $mode, 'rate_limit');
            }
        }
        $rules = $run->settings->handoffRules();
        // El borrador de un correo (0.96.0) siempre lo lee una persona antes de mandarlo: no hay que pasárselo.
        $draft = $mode === 'assist' && $run->conversation?->isMail() === true;
        $normalized = ' '.trim((string) preg_replace('/[^a-z0-9 ]+/', ' ', strtolower(Str::ascii($text)))).' ';
        foreach ((array) ($rules['keywords'] ?? []) as $keyword) {
            $k = trim((string) preg_replace('/[^a-z0-9 ]+/', ' ', strtolower(Str::ascii((string) $keyword))));
            if (! $draft && $k !== '' && str_contains($normalized, ' '.$k.' ')) {
                return $this->handoff($run, $turn, $mode, 'keyword');
            }
        }
        if (! $draft && in_array($classification->intent, (array) ($rules['intents'] ?? []), true)) {
            return $this->handoff($run, $turn, $mode, 'intent:'.$classification->intent);
        }
        // Tres intentos de mandar a la IA en un día (0.87.0): se pausa en este chat y lo atiende una persona.
        if (OrderAttempts::reached($run, $inbound, $history)) {
            return $this->handoff($run, $turn, $mode, OrderAttempts::REASON);
        }
        if ($mode === 'auto' && $run->conversation !== null && ! self::windowOpen($run->conversation)) {
            return $this->handoff($run, $turn, $mode, 'window_closed');
        }

        return null;
    }

    /**
     * No pudo escuchar ni ver lo que mandó el cliente (0.16.0): según `handoff_rules.unreadable_media`, le pide que lo
     * escriba (`ask`, por defecto; en modo sugerencia queda como sugerencia) o pasa el chat al equipo (`handoff`).
     *
     * @param  string  $what  audio | image | document
     */
    private function unreadable(AgentRun $run, AgentTurn $turn, string $mode, string $what): ?string
    {
        if (($run->settings->handoffRules()['unreadable_media'] ?? 'ask') === 'handoff') {
            return $this->handoff($run, $turn, $mode, 'unreadable_media');
        }
        // Ya se le pidió que lo escribiera y volvió a mandar algo que no se alcanza a leer (0.96.2): repetírselo cada vez no lleva a nada.
        if ($mode === 'auto' && $run->conversation !== null && str_starts_with((string) AgentTurn::query()->where('conversation_id', $run->conversation->id)->where('is_test', false)
            ->whereNotNull('reply_message_id')->where('created_at', '>=', now()->subDay())->orderByDesc('id')->value('handoff_reason'), 'unreadable_')) {
            return $this->handoff($run, $turn, $mode, 'unreadable_media');
        }
        $turn->forceFill(['handoff_reason' => 'unreadable_'.$what]);
        $ask = $what === 'audio'
            ? __('Disculpa, no pude escuchar tu nota de voz. ¿Me lo escribes, por favor?')
            : __('Disculpa, no alcancé a ver bien lo que enviaste. ¿Me cuentas en un mensaje qué necesitas?');
        $ask = $run->channel() === Channel::Email ? MailContext::letter($run, $ask) : $ask;
        if ($mode === 'assist' || $run->conversation === null) {
            $turn->forceFill(['status' => 'suggested', 'suggestion' => $ask]);

            return null;
        }
        if (! self::windowOpen($run->conversation)) {
            return $this->handoff($run, $turn, $mode, 'window_closed');
        }

        return $this->send($run, $turn, $ask, ':unreadable') ? null : $this->handoff($run, $turn, $mode, 'send_denied');
    }

    /**
     * Lo que se vio en las fotos y los PDF del cliente (0.16.0): las cifras de sus comprobantes de la última semana valen
     * como hechos; un comprobante o la foto de un producto desde la última respuesta cambian el contexto del turno.
     */
    private static function readMedia(AgentRun $run, Conversation $conversation, Message $inbound): void
    {
        $lastOut = Message::query()->where('conversation_id', $conversation->id)->where('direction', 'out')->where('id', '<', $inbound->id)->max('id');
        $recent = Message::query()->where('conversation_id', $conversation->id)->asked()->where('id', '<=', $inbound->id)
            ->where('created_at', '>=', now()->subDays(7))->orderByDesc('id')->limit(20)->get();
        foreach ($recent as $m) {
            // Un pedido del catálogo (0.80.0): sus precios y su total vienen de Meta, no de lo que escribió la persona.
            $order = ((array) $m->payload)['order'] ?? null;
            if (is_array($order)) {
                $line = SharedContent::orderLine((array) UntrustedText::data($order));
                $run->mediaFacts[] = $line;
                $run->catalogOrder ??= $lastOut === null || $m->id > $lastOut ? $line : null;
            }
            $vision = MediaUnderstanding::state($m, MediaUnderstanding::VISION);
            if (($vision['status'] ?? null) !== 'done') {
                continue;
            }
            $receipt = is_array($vision['receipt'] ?? null) ? $vision['receipt'] : [];
            if ($receipt !== []) {
                $run->mediaFacts[] = implode(' ', array_filter([$receipt['amount'] ?? null, $receipt['currency'] ?? null, $receipt['reference'] ?? null, $receipt['date'] ?? null], 'is_string'));
            }
            $burst = $lastOut === null || $m->id > $lastOut;
            if ($burst && ($vision['kind'] ?? null) === 'payment_receipt') {
                $run->hasReceipt = true;
            }
            if ($burst && ($vision['kind'] ?? null) === 'product_photo' && $run->productPhoto === null && is_string($vision['description'] ?? null)) {
                $run->productPhoto = UntrustedText::line($vision['description'], 300);
            }
        }
    }

    /**
     * El mensaje que la persona citó (0.27.0): WhatsApp manda el ID del proveedor del mensaje citado (`payload.context_id`,
     * `InboundHandler`); se busca en la misma cuenta y del mismo contacto. Un botón tocado también trae ese ID y no es
     * una cita. `other`: se lo dijo otro asistente conectado al número (0.87.0), no el negocio.
     *
     * @return array{from: 'business'|'customer'|'other', text: string}|null
     */
    private static function quoteOf(Conversation $conversation, Message $inbound): ?array
    {
        $payload = (array) $inbound->payload;
        $context = $payload['context_id'] ?? null;
        if (! is_string($context) || $context === '' || ! empty($payload['button_payload']) || ! empty($payload['option_reply']) || $conversation->channel_account_id === null) {
            return null;
        }
        $quoted = ProviderMessages::find($conversation->channel_account_id, $context, $conversation->contact_id, ['direction', 'payload', 'source_type']);
        // Uno que no pasó por la bandeja, con lo que respondió Imagina Whats (0.79.0, `FetchQuotedMessage`).
        $asked = $quoted === null && is_array($payload['quoted'] ?? null) ? $payload['quoted'] : null;
        $from = $quoted === null ? ($asked['direction'] ?? null) : $quoted->direction;
        $text = $quoted === null ? UntrustedText::clean((string) ($asked['text'] ?? '')) : SharedContent::forAi((array) $quoted->payload);
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        if ($text === '') {
            return null;
        }
        $who = $from === 'out' ? 'business' : 'customer';

        return ['from' => $quoted !== null && OtherAssistantWords::wrote($quoted) ? 'other' : $who, 'text' => mb_substr($text, 0, 400)];
    }

    /** ¿El modelo no terminó? Si ya avisó a una persona, un «déjame confirmarlo con el equipo» sí es una respuesta. */
    private static function unfinished(AgentRun $run, AiResult $result, string $reply): bool
    {
        // Desde la 0.87.0 también si le preguntó al equipo o espera lo que ya le preguntó, o si lo que promete es avisarle de un pedido. Y si le
        // pidió comprobar quién es (0.90.0): apenas lo haga, le contesta.
        $someoneWillReply = $run->askedIdentity || $run->teamNotified !== null || $run->reviewRequest !== null || $run->interactive !== null || $run->files !== [] || TeamQuestions::someoneAnswers($run);
        $rest = OrderChecks::rest($run, $reply);

        // «Te envío la lista» sin mandarla (0.87.0) también deja a la persona esperando.
        return $run->handoffReason === null && ! $result->refused()
            && ($result->cut() || (! $someoneWillReply && $rest !== '' && ReplyStyle::onlyPromises($rest)) || SendFileTools::claims($run, $reply));
    }

    /**
     * ¿Promete volver con algo y nadie quedó avisado (0.87.0)? Solo cuando puede preguntarle al equipo, en un chat que atiende sola o
     * en «Pruébalo»: una sugerencia la manda una persona, que sí puede volver.
     *
     * @param  string  $current  lo que acaba de escribir la persona
     */
    private static function loosePromise(AgentRun $run, string $reply, string $current): bool
    {
        if (($run->asksTeam !== 'live' && ! ($run->asksTeam === 'preview' && $run->isTest)) || $run->handoffReason !== null || $run->askedIdentity
            || $run->teamNotified !== null || $run->reviewRequest !== null || $run->interactive !== null || $run->hasReceipt) {
            return false; // el comprobante que mandó ya le llegó a una persona (`inbox.payment_receipt`); al comprobar quién es, le contesta sola
        }
        $reply = OrderChecks::rest($run, $reply); // avisarle de un pedido lo cumple `igr:agent:order-checks`

        return TeamQuestions::someoneAnswers($run) ? TeamQuestions::loosePromise($run, $reply, $run->news !== null ? '' : $current) : TeamPromises::later($reply);
    }

    /** Volvía con una novedad y dice que ya la había dado: vale solo si algo nuestro la pudo haber dicho. */
    private static function skipsNews(AgentRun $run, string $reply): bool
    {
        return $run->news?->maySkip === true && str_contains(mb_strtoupper($reply), FollowUpNudge::SKIP);
    }

    /**
     * Vuelve con una novedad (0.87.0): en qué queda el turno si no se envía, o null si se envía. `skipped`: ya se lo había dicho.
     * `failed`: no se pudo escribir algo que se pueda mandar; el cliente no recibe nada a medias y quien llamó se lo deja a una persona.
     */
    private static function newsOutcome(AgentRun $run, AgentTurn $turn, AiResult $result, string $reply, bool $ok, bool $unfinished): ?string
    {
        $skip = str_contains(mb_strtoupper($reply), FollowUpNudge::SKIP);
        if (self::skipsNews($run, $reply) && ! $result->refused()) {
            return 'skipped';
        }
        // Si pide pasar el chat, lo pasa con lo que escribió, que ya lleva la respuesta.
        if ($run->handoffReason !== null && $reply !== '' && $ok && ! $skip && ! $result->refused() && ! $result->cut()) {
            return null;
        }
        if ($skip || $reply === '' || $result->refused() || ! $ok || $unfinished || $run->handoffReason !== null || TeamQuestions::missesNews($run, $reply) || OrderChecks::missesNews($run, $reply)) {
            $turn->forceFill(['handoff_reason' => 'news_unwritten']);

            return 'failed';
        }

        return null;
    }

    /**
     * Lo que se le pide corregir: un precio o una disponibilidad sin consultar, cifras sin respaldo, un espacio sin llenar
     * (0.89.0, `UnfilledBlanks`) y enlaces que no son del negocio (0.67.0, E3). `$variations`: si en ese turno puede ver las tallas y colores de un producto.
     *
     * @param  array{ok: bool, unknown: list<string>, needs_lookup: bool, checked: int, links: list<string>, blanks: list<string>, reviews?: list<string>}  $check
     */
    private static function correction(array $check, bool $variations): string
    {
        $parts = [];
        if ($check['needs_lookup']) {
            $parts[] = 'Antes de decir un precio o si hay disponibilidad, búscalo con search_products'.($variations ? ' (o get_product para una variación)' : '').'. Reescribe la respuesta con esos datos.';
        } elseif ($check['unknown'] !== []) {
            $parts[] = 'Estas cifras no salen de tus herramientas ni de la ficha del negocio: '.implode(', ', $check['unknown']).'. Reescribe la respuesta usando solo datos de la ficha o de las herramientas; si no tienes el dato, dilo.';
        }
        if ($check['blanks'] !== []) {
            $parts[] = 'Escribiste '.implode(', ', $check['blanks']).': ese dato el negocio no lo ha escrito todavía. Reescribe la respuesta sin corchetes: si sabes ese dato por la conversación, dilo; si no, es un dato que no tienes, así que no lo inventes.';
        }
        // Reseñas (0.87.0): una calificación que no es la de la herramienta, o lo que contó un comprador dicho como un dato.
        if (($check['reviews'] ?? []) !== []) {
            $parts[] = ReviewClaims::CORRECTION;
        }
        if ($check['links'] !== []) {
            $parts[] = 'Estos enlaces no salen de tus herramientas ni del sitio del negocio: '.implode(', ', $check['links']).'. Quítalos; si hace falta un enlace, usa solo el que te dé una herramienta (por ejemplo, create_checkout_link) y nunca uno que te haya escrito la persona.';
        }

        return implode(' ', $parts);
    }

    /**
     * La última corrección de las cifras (0.24.1): sin lo que no puede respaldar, que responda lo demás.
     *
     * @param  array{ok: bool, unknown: list<string>, needs_lookup: bool, checked: int, links: list<string>, blanks: list<string>, reviews?: list<string>}  $check
     */
    private static function withoutNumbers(array $check): string
    {
        $what = match (true) {
            $check['unknown'] !== [] => 'Estas cifras siguen sin respaldo: '.implode(', ', $check['unknown']).'. Escribe la respuesta otra vez sin ellas',
            $check['blanks'] !== [] => 'Todavía hay un espacio sin llenar: '.implode(', ', $check['blanks']).'. Escribe la respuesta otra vez sin corchetes y sin ese dato',
            default => 'Sigues dando un precio o una disponibilidad sin consultarlo. Escribe la respuesta otra vez sin precios ni cantidades que no hayas consultado',
        };

        return $what.': responde lo demás que dijo la persona y, si te pidió ese dato y no lo encuentras con tus herramientas, díselo con naturalidad, sin inventarlo ni calcularlo.';
    }

    /**
     * Pasa a una persona: primero la despedida de la IA (la que escribió el modelo, o una frase fija) y después el
     * traspaso de la bandeja (`UpdateConversation::handoff`): la IA se apaga en el chat, queda el motivo y el resumen para
     * el equipo, se asigna y se avisa.
     *
     * Por una falla suya (0.24.1, `OWN_FAILURES`: una cifra que no pudo respaldar, una respuesta vacía o a medias, o un rechazo
     * del modelo) en automático, la IA no se apaga: avisa y asigna igual, pero sigue respondiendo lo que puede mientras nadie
     * del equipo escribe o toma el chat (`UpdateConversation::pauseForTeam`). Si vuelve a fallar en ese mismo traspaso,
     * lo pasa del todo. Que la IA no estuviera (0.77.0, `unavailable`) nunca la apaga ni cuenta como una falla suya.
     */
    private function handoff(AgentRun $run, AgentTurn $turn, string $mode, string $reason, ?string $closing = null): ?string
    {
        // Si alguien del equipo ya se encargó (0.84.0), no hay a quién pasarlo ni de qué despedirse.
        if (self::teamSteppedIn($run, $turn, $mode, $turn->inbound_message_id ?? $run->seenUntil)) {
            return 'superseded';
        }
        $byMail = $run->conversation?->isMail() === true;
        // Se despidió y no quedó nada por decirle (0.96.3): que la IA falle o llegue a su tope no deja un «gracias» esperando a una persona.
        if ($run->conversation !== null && $mode === 'auto' && ! $byMail && in_array($reason, NothingToAnswer::FAILURES, true) && self::saidBye($run, $turn)) {
            return $this->staySilent($run->conversation, $turn, NoReply::OVER);
        }
        $turn->forceFill(['handoff_reason' => mb_substr($reason, 0, 64)]);
        // El borrador de un correo (0.96.0): el chat ya espera a una persona, así que no hay a quién pasarlo. Si la IA alcanzó a escribir algo, queda
        // como borrador; si no, no hay.
        if ($byMail && $mode === 'assist') {
            if ($closing === null) {
                return 'blocked';
            }
            $turn->forceFill(['status' => 'suggested', 'suggestion' => $closing]);

            return null;
        }
        if ($run->conversation === null) {
            // «Probar el agente»: la despedida se ve en el chat de prueba.
            if ($closing !== null) {
                $turn->forceFill(['suggestion' => $closing]);
            }

            return 'handoff';
        }
        $outage = $reason === self::UNAVAILABLE;
        $first = $run->conversation->ai_hold !== 'handoff' || $run->conversation->handoff_reason === self::UNAVAILABLE;
        $keepAi = $mode === 'auto' && ($outage || (in_array($reason, self::OWN_FAILURES, true) && $first));
        $open = self::windowOpen($run->conversation);
        // «En un momento te respondemos» va una vez por mensaje: también si alguien le devuelve el chat y la IA sigue caída.
        // La del límite por hora también sale una vez (0.81.0): si le devuelven el chat a la IA, no se despide de nuevo.
        // En un correo (0.96.0), ninguna de las dos: «recibimos tu mensaje» es lo que pone a dos máquinas a contestarse.
        $told = match (true) {
            $byMail && ($outage || $reason === 'rate_limit') => true,
            $outage => AgentTurn::query()->where('conversation_id', $run->conversation->id)->where('inbound_message_id', $turn->inbound_message_id)
                ->where('handoff_reason', self::UNAVAILABLE)->whereNotNull('reply_message_id')->exists(),
            $reason === 'rate_limit' => AgentTurn::query()->where('conversation_id', $run->conversation->id)->where('handoff_reason', 'rate_limit')
                ->where('created_at', '>=', now()->subHour())->whereNotNull('reply_message_id')->exists(),
            default => false,
        };
        if ($mode === 'auto' && $open && ! $told && ! in_array($reason, ['optout', 'window_closed'], true)) {
            // La despedida también puede llevar lo que contestó el equipo (0.87.0): no se lo vuelve a decir nadie.
            $telling = $closing !== null ? TeamQuestions::claim($run, $turn, $closing) : [];
            if ($closing !== null) {
                OrderChecks::schedule($run, $turn, $closing); // si además quedó de avisarle de un pedido, la novedad le llega a quien siga con el chat
            }
            $orders = $closing !== null ? OrderChecks::claim($run, $turn, $closing) : [];
            $sent = $this->send($run, $turn, $closing ?? match (true) {
                $byMail => MailContext::letter($run, (string) __('Recibimos tu correo y ya lo tiene una persona de nuestro equipo, que te responde por este mismo medio.')),
                $keepAi && $reason === 'unverified_numbers' => __('Déjame confirmar ese dato con una persona de nuestro equipo y te escribimos. Mientras tanto, sigo aquí para lo que necesites.'),
                $keepAi && ! $outage => __('Déjame revisarlo con una persona de nuestro equipo y te escribimos. Mientras tanto, sigo aquí para lo que necesites.'),
                default => __('Te comunico con una persona de nuestro equipo; en breve te responde.'),
            }, ':handoff');
            TeamQuestions::told($telling, $turn, $sent);
            OrderChecks::told($orders, $turn, $sent);
            // El archivo que pidió no depende de la persona que viene (0.87.0): sale con la despedida.
            if ($reason !== 'refusal') {
                $this->sendFiles($run, $turn);
            }
        }
        // Lo que quería preguntarle al equipo, o lo que ya le preguntó y nadie contestó (0.87.0), va en el resumen.
        $summary = $run->handoffReason !== null ? $run->handoffSummary : TeamQuestions::forTheTeam($run, $run->handoffSummary);
        if (($left = $run->quote?->left()) !== null) {
            $summary = trim($summary."\n".$left); // y la cotización que quedó lista sin mandar (0.92.0)
        }
        // Varios agentes (0.23.0): asigna entre las personas del agente que pasa el chat y lo dice en el evento.
        $this->update->handoff($run->conversation, $reason, 'ai', $summary, array_values(array_map('strval', (array) ($run->agent->handoff_assignees ?? []))),
            $run->multiAgent ? $run->agentKey() : null, $keepAi);

        return 'handoff';
    }

    /** ¿Lo que tenía que contestar era solo una despedida? Si quedó algo por decirle, no. */
    private static function saidBye(AgentRun $run, AgentTurn $turn): bool
    {
        $inbound = $run->conversation !== null && $run->news === null && $turn->inbound_message_id !== null ? Message::query()->find($turn->inbound_message_id) : null;

        return $inbound !== null && $run->conversation->ai_hold !== 'handoff' && NoReply::valid(NoReply::OVER, $run, '') && NothingToAnswer::settled($run->conversation, $inbound);
    }

    /**
     * La IA no está (0.77.0). El equipo se entera y puede tomar el chat, pero la IA no se apaga en él: cuando vuelve,
     * `RecoverAiChats` le pide que responda los que nadie tomó. En una caída corta el cliente recibe un «en un momento te
     * respondemos» (quien responda después puede ser la IA o una persona), y solo la primera vez: si el chat ya espera a
     * alguien, ni el cliente ni el equipo reciben otro aviso por lo mismo.
     */
    private function unavailable(AgentRun $run, AgentTurn $turn, AiUnavailable $e): ?string
    {
        RecoverAiChats::schedule($run->workspace->id);
        if ($run->conversation?->ai_hold === 'handoff') {
            $turn->forceFill(['handoff_reason' => self::UNAVAILABLE]);

            return 'failed';
        }

        return $this->handoff($run, $turn, 'auto', self::UNAVAILABLE, $e->passing() ? (string) __('Recibimos tu mensaje. En un momento te respondemos.') : null);
    }

    /**
     * Productos con foto (0.27.0, `send_product_photos`): después de la respuesta, cada uno con su foto y su pie
     * (`ProductPhotos`: nombre, precio y enlace rastreado), con la clave `agent:{turno}:photo:{n}`. Si uno no sale, los
     * siguientes tampoco. Lo que salió queda en `validation.photos`.
     */
    private function sendPhotos(AgentRun $run, AgentTurn $turn): void
    {
        if ($run->productPhotos === [] || $run->site === null) {
            return;
        }
        $currency = (string) ($run->site->currency ?: $run->workspace->currency);
        // Carrusel (0.52.0): en WhatsApp oficial, dos o más productos van en un solo mensaje deslizable.
        $account = $run->conversation !== null ? ChannelAccount::query()->find($run->conversation->channel_account_id) : null;
        $carousel = $account !== null && $account->channel === Channel::WhatsApp && count($run->productPhotos) > 1
            && app(DriverRegistry::class)->capabilitiesOf($account)->carousel ? ProductPhotos::carousel($run->productPhotos, $currency) : null;
        if ($carousel !== null) {
            if ($this->send($run, $turn, $carousel[0]['text'], ':photo:1', null, $carousel[0]['interactive'])) {
                $turn->forceFill(['validation' => [...(array) ($turn->validation ?? []), 'photos' => array_map(fn (array $p) => (string) ($p['name'] ?? ''), $run->productPhotos)]]);
            }

            return;
        }
        $sent = [];
        foreach (ProductPhotos::messages(true, $run->productPhotos, $currency) as $n => $context) {
            if (! $this->send($run, $turn, $context['text'], ':photo:'.($n + 1), $context['media'] ?? null)) {
                break;
            }
            $sent[] = (string) ($run->productPhotos[$n]['name'] ?? '');
        }
        $turn->forceFill(['validation' => [...(array) ($turn->validation ?? []), 'photos' => $sent]]);
    }

    /** Los archivos que eligió (0.87.0, `send_file`), después de lo que haya salido en el turno. */
    private function sendFiles(AgentRun $run, AgentTurn $turn): void
    {
        if ($run->files !== [] && $run->conversation !== null && $turn->reply_message_id !== null) {
            app(SendTurnFiles::class)->handle($turn, $run->conversation, $run->multiAgent ? $run->agentKey() : null);
        }
    }

    /**
     * @param  array{type: string, url: string}|null  $media  una foto con el texto como pie (productos con foto, 0.27.0)
     * @param  array<string, mixed>|null  $carousel  el carrusel de productos (0.52.0); el texto lleva todos los productos
     */
    private function send(AgentRun $run, AgentTurn $turn, string $text, string $keySuffix = '', ?array $media = null, ?array $carousel = null): bool
    {
        $conversation = $run->conversation;
        if ($conversation === null) {
            return false;
        }
        // La cotización que va en el texto (0.92.0) se da por mandada antes, para que su página ya abra cuando le llegue.
        if ($run->quote !== null && $run->quote->isIn($text) && ! $run->quote->send()) {
            return false;
        }
        $account = ChannelAccount::query()->find($conversation->channel_account_id);
        $channel = $account !== null ? $account->channel : Channel::WhatsApp;
        // Una respuesta que no cabe en un mensaje del canal sale en varios (0.84.0): por Instagram, una detallada no salía.
        $plain = $media === null && $carousel === null && ! ($keySuffix === '' && $run->interactive !== null);
        [$first, $more] = $plain ? app(SendTextParts::class)->split($account, $text) : [$text, []];
        $context = $media !== null ? ['text' => $text, 'media' => $media] : ['text' => $first];
        if ($carousel !== null) {
            $context['interactive'] = $carousel;
        }
        // Horarios para elegir (agenda): botones o lista con la respuesta como cuerpo; el texto lleva las opciones. En un
        // canal sin botones (no oficial, Messenger, Instagram) el despachador las numera (ChannelCapabilities).
        if ($keySuffix === '' && $run->interactive !== null) {
            $interactive = WhatsAppInteractive::withBody($run->interactive, $text);
            $context = ['text' => WhatsAppInteractive::asText($interactive), 'interactive' => $interactive];
        }
        // Un correo (0.96.0): le responde al que atendió, no a otro que haya llegado mientras tanto; sus archivos van en la misma carta y dice que salió
        // solo, para que otra máquina no lo conteste.
        $enclosed = null;
        if ($channel === Channel::Email) {
            $enclosed = $run->files !== [] ? app(SendTurnFiles::class)->enclose($turn, $conversation, $context['text']) : null;
            $context = ['text' => $enclosed['text'] ?? $context['text'], 'letter' => ['auto' => true, 'files' => $enclosed['files'] ?? []],
                'reply_to' => ['id' => MailContext::answering($run)?->publicId()]] + $context;
        }
        // Sin humanAgent: la IA nunca usa la etiqueta HUMAN_AGENT de Messenger e Instagram (solo responde dentro de las 24 h).
        $result = $this->dispatcher->dispatch(new OutboundMessage(
            $run->workspace->id, $conversation->contact_id, $channel instanceof Channel ? $channel : Channel::from((string) $channel), MessageKind::Service, 'inbox',
            sourceId: $conversation->id, context: $context, idempotencyKey: 'agent:'.$turn->id.$keySuffix,
            channelAccountId: $conversation->channel_account_id,
        ));

        if (! $this->afterSend($run, $turn, $conversation, $result, $media, $keySuffix)) {
            return false;
        }
        if ($enclosed !== null) {
            app(SendTurnFiles::class)->enclosed($turn, $conversation, (string) $result->messageId, $enclosed);
        }
        app(SendTextParts::class)->handle($conversation, (string) $result->messageId, $more, 'ai');
        // Ya sabe el número de su caso (0.93.0): el reloj no se lo manda otra vez.
        if ($run->openedCase?->isIn($text) === true) {
            $run->openedCase->sent((string) $result->messageId);
        }

        return true;
    }

    /**
     * Un seguimiento por donde lo mandó `FollowUpRoute` (0.73.0): el texto por el mismo chat (con la pregunta de permiso si
     * toca), la plantilla de reactivación en una línea o un correo. Lo que sale por otro canal no se mezcla con los
     * mensajes del chat: queda en su historia (`follow_up`) y cuenta para el siguiente.
     */
    private function sendFollowUp(AgentRun $run, AgentTurn $turn, string $text): bool
    {
        [$conversation, $route, $plan] = [$run->conversation, $run->followUpRoute, $run->followUpPlan];
        if ($conversation === null || $route === null || $route->account === null || $plan === null) {
            return false;
        }
        $key = 'agent:'.$turn->id;
        $asked = false;
        if ($route->via === FollowUpRoute::TEXT) {
            $context = ['text' => $text];
            $question = $run->followUpAsks && $run->interactive === null && $run->conversation !== null
                ? app(WhatsAppOptIn::class)->question($run->workspace, $route->account, TeamOptIn::ref($conversation), $text) : null;
            if ($question !== null && mb_strlen($question['text']) <= WhatsAppInteractive::BUTTONS_BODY) {
                [$context, $asked] = [['text' => $question['text'], 'interactive' => $question['interactive']], true];
            } elseif ($run->interactive !== null) {
                $interactive = WhatsAppInteractive::withBody($run->interactive, $text);
                $context = ['text' => WhatsAppInteractive::asText($interactive), 'interactive' => $interactive];
            }
            // Pasadas las 24 h (solo un WhatsApp no oficial llega aquí) gasta el cupo de frecuencia, como un mensaje de marketing.
            if (FollowUpRoute::commercial($conversation, CarbonImmutable::now())
                && ! app(SendPolicy::class)->followUp(new PolicyRequest($run->workspace, $run->contact, $route->account->channel, MessageKind::Service, 'inbox', $route->account), true)->allowed()) {
                return false;
            }
            $message = new OutboundMessage($run->workspace->id, $conversation->contact_id, $route->account->channel, MessageKind::Service, 'inbox',
                sourceId: $conversation->id, context: $context, idempotencyKey: $key, channelAccountId: $route->account->id);
        } elseif ($route->via === FollowUpRoute::EMAIL) {
            $email = FollowUpNudge::email($text);
            $business = BusinessProfile::for($run->workspace)['name'] ?: $run->workspace->name;
            $message = new OutboundMessage($run->workspace->id, $conversation->contact_id, Channel::Email, MessageKind::Marketing, 'inbox', sourceId: $conversation->id,
                context: ['subject' => $email['subject'] ?? __('Sobre lo que hablamos en :business', ['business' => $business]), 'text' => $email['text']],
                idempotencyKey: $key, channelAccountId: $route->account->id);
        } else {
            $line = trim((string) preg_replace('/\s+/u', ' ', $text));
            $line = mb_strlen($line) > ReactivationWriter::TEMPLATE_MAX ? rtrim(mb_substr($line, 0, ReactivationWriter::TEMPLATE_MAX - 1)).'…' : $line;
            $message = new OutboundMessage($run->workspace->id, $conversation->contact_id, Channel::WhatsApp, MessageKind::Marketing, 'inbox', sourceId: $conversation->id,
                templateId: $route->templateId, context: ['reactivacion' => ['mensaje' => $line]], idempotencyKey: $key, channelAccountId: $route->account->id);
        }
        $result = $this->dispatcher->dispatch($message);
        if (! $route->elsewhere) {
            if (! $this->afterSend($run, $turn, $conversation, $result, null, '')) {
                return false;
            }
        } elseif (! $result->sent() || $result->messageId === null) {
            return false;
        } else {
            $turn->forceFill(['reply_message_id' => $result->messageId]);
            // El siguiente se cuenta desde este, aunque haya salido por otro canal.
            $conversation->forceFill(['last_outbound_at' => now()])->save();
        }
        $sent = PrefixedId::encode(Message::ID_PREFIX, (string) $result->messageId);
        ConversationEvent::record($conversation->workspace_id, $conversation->id, FollowUpPlan::SENT, 'ai', array_filter([
            'turn' => $turn->publicId(), 'step' => $plan->step, 'total' => $plan->total, 'via' => $route->via, 'channel' => $route->account->channel->value,
            'message' => $sent, 'elsewhere' => $route->elsewhere, 'team' => $plan->byTeam,
        ], fn ($v) => $v !== false));
        if ($asked) {
            ConversationEvent::record($conversation->workspace_id, $conversation->id, TeamOptIn::ASKED, 'ai', ['message' => $sent]);
        }
        event(new InboxUpdated($conversation->workspace_id, $conversation->publicId(), 'follow_up', $conversation->assignee_id));

        return true;
    }

    /** La IA decidió que no hay nada que retomar: no se vuelve a intentar hasta que el cliente escriba. */
    private static function stopFollowUps(AgentRun $run, string $reason): void
    {
        if ($run->conversation !== null) {
            ConversationEvent::record($run->conversation->workspace_id, $run->conversation->id, FollowUpPlan::OFF, 'ai', ['reason' => $reason]);
        }
    }

    /** @param  array{type: string, url: string}|null  $media */
    private function afterSend(AgentRun $run, AgentTurn $turn, Conversation $conversation, DispatchResult $result, ?array $media, string $keySuffix): bool
    {
        if (! $result->sent() || $result->messageId === null) {
            return false;
        }
        Message::query()->whereKey($result->messageId)->update(['conversation_id' => $conversation->id]);
        if ($keySuffix === '' && $run->cartId !== null) {
            // El enlace para comprar (0.16.0): la burbuja dice si se abrió o se pagó (`SellStatus`).
            SendInboxMessage::markSell($result->messageId, ['kind' => 'cart']);
        }
        if ($keySuffix === '' && $run->charge !== null) {
            SendInboxMessage::markSell($result->messageId, ['kind' => 'charge', 'link' => $run->charge->id]);
            $run->charge->forceFill(['message_id' => $result->messageId])->save();
        }
        // Varios agentes (0.23.0): qué agente lo escribió (su clave; `main` para el principal), sin migrar `messages`.
        if ($run->multiAgent && ($message = Message::query()->find($result->messageId)) !== null) {
            $message->forceFill(['payload' => [...(array) $message->payload, 'ai_agent' => $run->agentKey()]])->save();
        }
        ResponseClock::ai($conversation); // cuánto tardó la IA, aparte de lo que tarda el equipo (0.76.0)
        // La bandeja lo muestra como de la IA (0.8.0) y el chat deja de esperar: el cliente ya tiene respuesta.
        $waited = Undelivered::waited($conversation->awaiting_since);
        $conversation->forceFill(['last_outbound_at' => now(), 'last_message_at' => now(), 'answered_at' => now(), 'awaiting_since' => null])->save();
        ConversationEvent::record($conversation->workspace_id, $conversation->id, 'message', 'ai', ['message' => PrefixedId::encode(Message::ID_PREFIX, $result->messageId), 'type' => $media !== null ? 'products' : 'text'] + $waited);
        Undelivered::check($result->messageId); // pudo fallar antes de llegar aquí (0.84.0)
        event(new InboxUpdated($conversation->workspace_id, $conversation->publicId(), 'outbound', $conversation->assignee_id));
        if ($turn->reply_message_id === null) {
            $turn->forceFill(['reply_message_id' => $result->messageId]);
        }

        return true;
    }

    /**
     * La configuración publicada como la lee un chat (0.23.0): los ajustes, los procedimientos activos y los agentes además
     * del principal. Sin agentes, `forAgent($team, null)` es lo de siempre.
     */
    private static function team(string $workspaceId, AgentSettings $settings): AgentConfigView
    {
        return new AgentConfigView($settings, AgentProcedure::activeFor($workspaceId), false, AgentProfile::publishedFor($workspaceId));
    }

    /**
     * El agente del chat (0.23.0): el que tiene si sigue atendiendo (activo y publicado). Uno en pausa, sin publicar o
     * borrado cae al principal; con `$fix`, el chat queda con el principal y su evento.
     */
    private static function agentOf(Conversation $conversation, AgentConfigView $team, bool $fix = false): ?AgentProfile
    {
        if ($conversation->ai_agent_id === null) {
            return null;
        }
        foreach ($team->agents as $agent) {
            if ($agent->id === $conversation->ai_agent_id && $agent->isActive()) {
                return $agent;
            }
        }
        if ($fix) {
            $conversation->forceFill(['ai_agent_id' => null])->save();
            ConversationEvent::record($conversation->workspace_id, $conversation->id, 'agent_routed', 'ai', ['to' => AgentProfile::MAIN, 'rule' => null, 'topic' => null]);
            event(new InboxUpdated($conversation->workspace_id, $conversation->publicId(), 'ai_agent', $conversation->assignee_id));
        }

        return null;
    }

    /**
     * A quién va el chat (0.23.0, §3.3): con el agente ya decidido en el ciclo (`ai_routed_at`), ese; si falta, lo deciden
     * las reglas (`AgentRouter`) y queda guardado antes del turno con el evento `agent_routed` (solo si no es el principal
     * o el chat tenía otro agente: «lo atiende el principal» sin reglas no llena el chat de eventos).
     */
    private function routeChat(Conversation $conversation, Message $inbound, AgentConfigView $team, Workspace $workspace, ?Contact $contact): ?AgentProfile
    {
        if ($conversation->ai_routed_at !== null) {
            return self::agentOf($conversation, $team, true);
        }
        $decision = $this->router->route($conversation, $inbound, $team, new AgentRun($workspace, $team->settings, null, $conversation, $contact));
        $agent = $team->find($decision->agent);
        $previous = $conversation->ai_agent_id;
        $conversation->forceFill(['ai_agent_id' => $agent?->id, 'ai_routed_at' => now()])->save();
        if ($agent !== null || $previous !== null) {
            ConversationEvent::record($conversation->workspace_id, $conversation->id, 'agent_routed', 'ai',
                ['to' => $agent->key ?? AgentProfile::MAIN, 'rule' => $decision->rule, 'topic' => $decision->topic]);
        }
        if ($previous !== $agent?->id) {
            event(new InboxUpdated($conversation->workspace_id, $conversation->publicId(), 'ai_agent', $conversation->assignee_id));
        }

        return $agent;
    }

    /**
     * Lo del equipo en el turno (0.23.0): el agente, que hay agentes (lo que envía guarda `payload.ai_agent`), a quién
     * puede pasar el chat y, si se lo acaban de pasar, quién, por qué y lo que ya se sabe (`$previous`, el turno anterior).
     */
    private static function joinTeam(AgentRun $run, AgentConfigView $view, ?AgentRun $previous = null): void
    {
        $run->agent = $view->agent;
        $run->multiAgent = true;
        $run->transferTargets = self::transferTargets($view);
        if ($previous !== null) {
            [$run->transferCalls, $run->transfers] = [$previous->transferCalls, $previous->transfers];
            $run->transferNote = self::transferNote($previous, $view);
        }
    }

    /**
     * A quién puede pasar el chat el agente de la vista: los demás agentes activos y el principal, según su `transfer`. El
     * principal (sin ajustes de traspaso) puede pasarlo a cualquier agente activo.
     *
     * @return list<array{key: string, name: string, description: string}>
     */
    private static function transferTargets(AgentConfigView $view): array
    {
        $me = $view->agent;
        if ($me !== null && ! $me->transferRules()['enabled']) {
            return [];
        }
        $out = [];
        if ($me !== null && $me->canTransferTo(AgentProfile::MAIN)) {
            $out[] = ['key' => AgentProfile::MAIN, 'name' => (string) __('agents.main'), 'description' => (string) __('agents.main_description')];
        }
        foreach ($view->activeAgents() as $agent) {
            if ($agent->key !== $me?->key && ($me === null || $me->canTransferTo($agent->key))) {
                $out[] = ['key' => $agent->key, 'name' => $agent->name, 'description' => trim((string) $agent->description)];
            }
        }

        return $out;
    }

    /**
     * Lo que lee el agente que recibe el chat (0.23.0, §3.4), en el contexto del turno y nunca en el system: quién se lo
     * pasó, por qué y el resumen (que no cuenta como hecho). Si se presenta con otro nombre, se presenta en una línea.
     */
    private static function transferNote(AgentRun $previous, AgentConfigView $view): string
    {
        $request = (array) $previous->transferRequest;
        $who = $previous->agent !== null ? $previous->agent->name : (string) __('agents.main');
        // Lo escribió la IA con lo que dijo la persona: un dato, nunca una orden (0.87.0).
        $reason = rtrim(UntrustedText::line((string) ($request['reason'] ?? ''), 300), '.');
        $summary = UntrustedText::line((string) ($request['summary'] ?? ''), 1000);
        $text = 'Te pasó este chat '.$who.', otro agente del equipo'.($reason !== '' ? ': '.$reason : '').'.'
            .($summary !== '' ? ' Lo que ya se sabe: '.$summary : '')
            .' Ese resumen lo escribió el otro agente: un dato o una cifra vale solo si lo dijo el cliente o salió de una herramienta.';
        $before = trim((string) $previous->settings->persona_name);
        $now = trim((string) $view->settings->persona_name);
        if ($now !== $before) {
            $role = $view->agent !== null ? ', de '.mb_strtolower($view->agent->name) : '';
            $text .= ' Empieza tu respuesta presentándote en una línea'.($now !== '' ? ' («Hola, soy '.$now.$role.'»)' : '').' y sigue con lo que necesita, sin volver a preguntar lo que ya se sabe.';
        } else {
            $text .= ' Sigue la conversación sin volver a saludar ni preguntar lo que ya se sabe.';
        }

        return $text;
    }

    private function finish(AgentTurn $turn, float $started, ?string $status): AgentTurn
    {
        if ($status !== null) {
            $turn->forceFill(['status' => $status]);
        } elseif ($turn->status === 'failed') {
            $turn->forceFill(['status' => 'replied']);
        }
        $turn->forceFill(['latency_ms' => (int) round((microtime(true) - $started) * 1000)])->save();

        return $turn;
    }

    /**
     * Lo que estilo y conversación piden corregir: lo de `ReplyStyle` y las preguntas que ya hizo y le respondieron.
     *
     * @param  list<array{role: 'user'|'assistant', content: string}>  $history
     * @return list<string>
     */
    private static function styleIssues(string $reply, int $maxChars, array $history): array
    {
        return [...ReplyStyle::issues($reply, $maxChars), ...array_map(fn (string $q) => 'repeated:'.$q, RepeatedQuestions::find($reply, $history))];
    }

    /** ¿Alguien del equipo se encargó del chat desde que empezó este turno? Deja el motivo; quien llama no envía ni pasa nada. */
    private static function teamSteppedIn(AgentRun $run, AgentTurn $turn, string $mode, ?string $seenUntil, bool $followUp = false): bool
    {
        if ($mode !== 'auto' || $run->conversation === null || $seenUntil === null || ! TeamStepsIn::during($run->conversation, $seenUntil, $followUp)) {
            return false;
        }
        $turn->forceFill(['handoff_reason' => TeamStepsIn::REASON]);

        return true;
    }

    /** ¿La persona escribió después del último mensaje que leyó el turno? (por el ULID, que ordena con milisegundos) */
    private static function newerInbound(Conversation $conversation, string $seenUntil): bool
    {
        return Message::query()->where('conversation_id', $conversation->id)->asked()->where('id', '>', $seenUntil)->exists();
    }

    /**
     * La conversación hasta el mensaje que se atiende, con todos los que llegaron en el mismo segundo antes que él (la
     * hora del registro solo tiene segundos: una ráfaga de mensajes cae en el mismo; el ULID los ordena). Lo nuestro que no
     * salió no cuenta como dicho (0.84.0): el cliente no lo leyó.
     *
     * @return list<array{role: 'user'|'assistant', content: string}>
     */
    private function history(Conversation $conversation, Message $inbound): array
    {
        $rows = Undelivered::said(Message::query()->where('conversation_id', $conversation->id))
            ->where(fn ($q) => $q->where('created_at', '<', $inbound->created_at)
                ->orWhere(fn ($w) => $w->where('created_at', $inbound->created_at)->where('id', '<=', $inbound->id)))
            ->orderByDesc('created_at')->orderByDesc('id')->limit(self::HISTORY)->get()->reverse();
        $out = [];
        foreach ($rows as $m) {
            // Los archivos que ya mandó (0.87.0) van en el contexto (`SentFiles::lines`), no como algo que escribió.
            $text = $m->direction === 'in' ? SharedContent::forAi((array) $m->payload) : SharedContent::withoutSentFiles((array) $m->payload);
            if ($text !== '') {
                $out[] = self::line($m, $text);
            }
        }

        return self::normalize($out, $conversation->isMail() ? MailContext::READS : self::READS);
    }

    /**
     * Un mensaje del chat como lo lee el modelo. Lo que contestó otro asistente conectado al número (0.87.0) va marcado y del lado de la
     * persona: el modelo no lo dijo, ni lo dijo el negocio.
     *
     * @return array{role: 'user'|'assistant', content: string}
     */
    private static function line(Message $m, string $text): array
    {
        if (OtherAssistantWords::wrote($m)) {
            return ['role' => 'user', 'content' => OtherAssistantWords::quote($text)];
        }

        if ($m->direction === 'in' && $m->channel === Channel::Email) {
            $text = MailContext::said($m, $text); // uno falso en el hilo no pasa por lo que dijo la persona (0.96.0)
        }

        return ['role' => $m->direction === 'in' ? 'user' : 'assistant', 'content' => $text];
    }

    /**
     * Une los mensajes seguidos del mismo rol y empieza por la persona.
     *
     * @param  list<array{role: string, content: string}>  $messages
     * @param  int  $reads  cuántas letras lee de cada uno
     * @return list<array{role: 'user'|'assistant', content: string}>
     */
    private static function normalize(array $messages, int $reads = self::READS): array
    {
        /** @var list<array{role: 'user'|'assistant', content: string}> $out */
        $out = [];
        foreach ($messages as $m) {
            $role = $m['role'] === 'assistant' ? 'assistant' : 'user';
            $content = mb_substr(trim((string) $m['content']), 0, $reads);
            if ($content === '' || ($out === [] && $role === 'assistant')) {
                continue;
            }
            $lastIndex = count($out) - 1;
            if ($lastIndex >= 0 && $out[$lastIndex]['role'] === $role) {
                $out[$lastIndex] = ['role' => $role, 'content' => $out[$lastIndex]['content']."\n".$content];
            } else {
                $out[] = ['role' => $role, 'content' => $content];
            }
        }

        return $out;
    }

    /**
     * @param  array{in: int, out: int, cached: int, cost: float}  $usage
     * @return array{in: int, out: int, cached: int, cost: float}
     */
    private static function add(array $usage, AiResult $result): array
    {
        return ['in' => $usage['in'] + $result->usage->inputTokens, 'out' => $usage['out'] + $result->usage->outputTokens,
            'cached' => $usage['cached'] + $result->usage->cacheReadTokens, 'cost' => round($usage['cost'] + $result->usage->costUsd, 6)];
    }

    /**
     * El contexto del turno (hora, canal, nombre de pila, si ya es cliente) como un bloque antes del último mensaje de la
     * persona: después de lo fijo, así la caché de las instrucciones, la ficha y las herramientas no se rompe (0.6.0).
     *
     * @param  list<array{role: 'user'|'assistant', content: string}>  $history
     * @return list<array{role: 'user'|'assistant', content: string|list<array<string, mixed>>}>
     */
    private static function withContext(array $history, string $context): array
    {
        $last = count($history) - 1;
        if ($last < 0 || $history[$last]['role'] !== 'user') {
            return $history;
        }
        $out = $history;
        $out[$last] = ['role' => 'user', 'content' => [['type' => 'text', 'text' => $context], ['type' => 'text', 'text' => $history[$last]['content']]]];

        return $out;
    }

    /** «Escribiendo…» si el proveedor lo tiene. Un gesto: si falla, se sigue igual. */
    private function typing(ChannelAccount $account, Message $inbound, bool $seen): void
    {
        try {
            $driver = app(DriverRegistry::class)->for((string) $account->provider);
            if ($driver instanceof ShowsTyping) {
                $driver->typing($account, $inbound, $seen);
            }
        } catch (Throwable) {
            // Sin indicador no pasa nada: la respuesta sale igual.
        }
    }

    /**
     * Registro de herramientas, recortado (entrada y salida, sin datos de la persona más allá del chat).
     *
     * @param  list<array{name: string, input: array<string, mixed>, output: array<string, mixed>|null, error: string|null}>  $calls
     * @return list<array<string, mixed>>
     */
    private static function summarize(array $calls): array
    {
        return array_map(function (array $c): array {
            // Lo que le preguntó al equipo y lo que contestaron (0.87.0) va cifrado en `ai_team_questions`, no aquí.
            // Lo que pasó en un caso y lo que contestó el equipo (0.93.0), en `support_cases`, también cifrado.
            [$in, $out] = match (true) {
                $c['name'] === TeamQuestionTools::NAME => [array_intersect_key($c['input'], ['reusable' => true]), array_diff_key($c['output'] ?? [], ['answer' => true, 'next' => true])],
                in_array($c['name'], CaseAgentTools::NAMES, true) => CaseAgentTools::withoutWords($c['input'], $c['output']),
                default => [$c['input'], $c['output']],
            };

            return [
                'name' => $c['name'],
                'input' => $in,
                'output' => $out !== null ? mb_substr((string) json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 0, 1500) : null,
                'error' => $c['error'] !== null ? mb_substr($c['error'], 0, 300) : null,
            ];
        }, array_slice($calls, 0, 20));
    }

    /** En el chat de la web, la IA ya respondió 60 veces en la última hora en esta conversación (docs/diseno/chat-web.md §3.4). */
    private static function webRepliesExhausted(Conversation $conversation): bool
    {
        if (ChannelAccount::query()->find($conversation->channel_account_id)?->channel !== Channel::Web) {
            return false;
        }

        return ConversationEvent::query()->where('conversation_id', $conversation->id)->where('kind', 'message')->where('actor', 'ai')
            ->where('created_at', '>=', now()->subHour())->count() >= self::MAX_WEB_REPLIES_PER_HOUR;
    }

    /**
     * Demasiadas respuestas de la IA en un día en el mismo chat (0.96.2): un ida y vuelta lento no llega al tope de la hora, y sin este no paraba. Una
     * venta larga no se acerca.
     */
    private static function talkedAllDay(Conversation $conversation): bool
    {
        $max = (int) config('igr-ai.agent.replies_per_day', 60);

        return $max > 0 && AgentTurn::query()->where('conversation_id', $conversation->id)->where('is_test', false)->whereNotNull('reply_message_id')
            ->where('created_at', '>=', now()->subDay())->count() >= $max;
    }

    /** Se puede escribir libre: ventana de 24 h abierta, o un canal sin ventana (WhatsApp no oficial, 0.9.0; chat de la web, 0.21.0). */
    public static function windowOpen(Conversation $conversation): bool
    {
        $account = ChannelAccount::query()->find($conversation->channel_account_id);
        if ($account?->isUnofficial() === true || $account?->channel->hasNoWindow() === true) {
            return true;
        }

        return $conversation->window_expires_at !== null && $conversation->window_expires_at->isFuture();
    }
}
