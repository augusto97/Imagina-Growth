<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Cases\Chat\OpenedCase;
use App\Domain\Commerce\Feed\Support\FeedLookup;
use App\Domain\Commerce\Models\ProductFeed;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Data\InboundClassification;
use App\Domain\Intelligence\Ai\Agent\FollowUp\FollowUpPlan;
use App\Domain\Intelligence\Ai\Agent\FollowUp\FollowUpRoute;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProcedure;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProfile;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\OrderCheck;
use App\Domain\Intelligence\Ai\Agent\Models\TeamQuestion;
use App\Domain\Intelligence\Ai\Agent\Orders\OrderNews;
use App\Domain\Intelligence\Ai\Agent\Orders\OrderState;
use App\Domain\Knowledge\Support\SendableFile;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\WebChat\ChatStore;
use App\Domain\Messaging\WebChat\Verify\ChatIdentity;
use App\Domain\Messaging\WebChat\Verify\CheckPerson;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\SalesQuotes\Chat\ReadyQuote;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\Workspace;

/**
 * Estado de un turno del agente: con quién habla (el contacto verificado del chat,
 * nunca un dato que la persona escriba), en qué sitio consulta y lo que las
 * herramientas dejaron hecho (traspaso pedido, carrito armado, opciones para tocar,
 * enlace que la respuesta debe llevar).
 */
final class AgentRun
{
    public ?string $handoffReason = null;

    /** Lo que la IA le deja al equipo al pasarle el chat (qué quiere el cliente y qué falta), 0.8.0. */
    public ?string $handoffSummary = null;

    /** Lo que la IA le avisó al equipo sin soltar el chat (0.14.0, `notify_team`): sale, order_details, callback u other. */
    public ?string $teamNotified = null;

    public ?string $cartId = null;

    /** @var list<string> lo que escribió el cliente en esta conversación (las respuestas se validan contra esto) */
    public array $customerTexts = [];

    /** @var array<string, mixed>|null botones o lista de WhatsApp que acompañan la respuesta (WhatsAppInteractive) */
    public ?array $interactive = null;

    /** Enlace que la respuesta debe llevar (derivación a la web de la calificación). */
    public ?string $requiredLink = null;

    /** ¿Puede decidir que no hace falta contestar? (0.96.2, `NoReply`): atendiendo sola un chat que ya venía, o en «Pruébalo». */
    public bool $mayStaySilent = false;

    /** Lo que llegó es solo una despedida (0.96.3): la primera vez que quiera pasar el chat, se le pregunta si de verdad falta algo. */
    public bool $saidBye = false;

    /** El enlace de cobro que va en la respuesta (0.80.0, `send_charge`): la burbuja dice si ya se pagó. */
    public ?PaymentLink $charge = null;

    /** La cotización que va en la respuesta (0.92.0, `prepare_quote`): se da por mandada justo antes de que salga. */
    public ?ReadyQuote $quote = null;

    /** El caso que quedó abierto y la persona todavía no sabe (0.93.0, `open_case`): la respuesta lleva su número, su fecha y su enlace. */
    public ?OpenedCase $openedCase = null;

    /** @var array{summary: string, what: string}|null lo que se va a registrar en un caso cuando la persona diga que sí (0.93.0): va debajo de la respuesta */
    public ?array $caseToConfirm = null;

    /** Lo que pidió el cliente según el agente (elige el juego de preguntas si todavía no hay lead). */
    public ?string $qualificationService = null;

    /** Búsquedas en la biblioteca del turno (`search_knowledge`) y si alguna encontró algo. */
    public int $knowledgeSearches = 0;

    public bool $knowledgeFound = false;

    /** @var array<string, string> fuentes de la biblioteca que leyó el turno (id público → título) */
    public array $knowledgeSources = [];

    /** @var array{facts: list<string>, pending: string|null, keys?: list<string>}|null lo que recuerda de la persona (0.12.0, `AgentMemory`) */
    public ?array $memory = null;

    /** @var list<string> lo que respondió en los formularios del sitio y de los anuncios (0.75.0, `FormAnswers::forAi`) */
    public array $formAnswers = [];

    /** @var list<AgentProcedure> los procedimientos que ve el turno (0.17.0): los activos y, en la prueba, el que se prueba */
    public array $procedures = [];

    /** ¿Ya se fijaron los procedimientos del turno? (la prueba del panel trae los del borrador, aunque sean ninguno) */
    public bool $proceduresLoaded = false;

    /** @var array<string, array{id: string, key: string, name: string}> los que abrió con `open_procedure` (clave → datos) */
    public array $openedProcedures = [];

    /** @var array<string, mixed>|null en la prueba del panel: la situación que se quiere probar (hours, customer, channel) */
    public ?array $situation = null;

    /** @var list<string> Lo que el equipo le pidió a la IA en este chat (0.16.0, notas «Para la IA» activas). */
    public array $chatInstructions = [];

    /** @var list<array{text: string, until: string}> los avisos del momento que valían al empezar esta respuesta (0.93.0, `AgentMoments`) */
    public array $moments = [];

    /** Un caso de prueba (0.93.0): comprueba lo que el agente sabe siempre, no lo de hoy. */
    public bool $withoutMoments = false;

    /** @var list<string> Lo que se lee en los comprobantes del cliente (0.16.0): sus cifras valen como hechos de `ReplyGuard`. */
    public array $mediaFacts = [];

    /** En lo que atiende hay un comprobante de pago (0.16.0): nunca se da por confirmado. */
    public bool $hasReceipt = false;

    /** Lo que se ve en la foto de un producto que mandó el cliente (0.16.0): se busca en el catálogo. */
    public ?string $productPhoto = null;

    /** El pedido que armó en el catálogo de WhatsApp y que nadie ha atendido (0.80.0): qué lleva y el total. */
    public ?string $catalogOrder = null;

    /** Título y texto del anuncio desde el que escribió esta semana (0.80.0). */
    public ?string $ad = null;

    /**
     * El mensaje que la persona citó al escribir (0.27.0, «Responder a este mensaje» en WhatsApp): quién lo escribió y su
     * texto, para que entienda «ese» o «eso». Va en `AgentContext`, nunca en el system.
     *
     * @var array{from: 'business'|'customer'|'other', text: string}|null
     */
    public ?array $quoted = null;

    /** El correo que se contesta (0.96.0, `MailContext::answering`): a quien lo escribió, y no al último que llegue, le sale la respuesta. */
    public ?Message $mail = null;

    /** En lo que lee del chat también respondió otro asistente conectado al número (0.87.0, `OtherAssistantWords`): no lo dijo el negocio. */
    public bool $otherAssistant = false;

    /** Respondió algo dudoso a una promoción (0.75.0, `OptOutWords`): se le pregunta si quiere dejar de recibirlas. */
    public bool $optOutDoubt = false;

    /** El turno que se está preparando (0.22.0): las ejecuciones de las acciones propias quedan ligadas a él. */
    public ?string $turnId = null;

    /** Un seguimiento (0.73.0): por dónde sale (el mismo chat, la plantilla de reactivación o el correo). */
    public ?FollowUpRoute $followUpRoute = null;

    /** Cuál de los seguimientos es (0.73.0). */
    public ?FollowUpPlan $followUpPlan = null;

    /** El seguimiento lleva la pregunta de permiso («Sí, quiero» o «No, gracias»): es el último que cabe en las 24 horas. */
    public bool $followUpAsks = false;

    /** @var array{topic: string, why: string}|null el tema delicado que el modelo pidió revisar (0.22.0, `request_review`) */
    public ?array $reviewRequest = null;

    /** Lo que dijo el clasificador del mensaje que se atiende (0.22.0: el revisor usa la queja con confianza alta). */
    public ?InboundClassification $classification = null;

    /**
     * Varios agentes (0.23.0): el agente que atiende el turno (null = el principal). `$settings` ya es su vista efectiva
     * (`AgentConfig::forAgent`); aquí queda lo que no es de los ajustes (sus acciones, a quién pasa, a quién asigna).
     */
    public ?AgentProfile $agent = null;

    /** ¿El espacio de trabajo tiene agentes además del principal? (lo que envía la IA guarda `payload.ai_agent`) */
    public bool $multiAgent = false;

    /** @var list<array{key: string, name: string, description: string}> a quién puede pasar el chat (`transfer_to_agent`) */
    public array $transferTargets = [];

    /** @var array{agent: string, reason: string, summary: string}|null el traspaso a otro agente que pidió el modelo */
    public ?array $transferRequest = null;

    /** Lo que el agente nuevo lee en el contexto del turno: quién le pasó el chat, por qué y lo que ya se sabe. */
    public ?string $transferNote = null;

    /**
     * Lo que llamaron los turnos que pasaron este mensaje a otro agente: sus resultados cuentan para `ReplyGuard` (el
     * resumen del traspaso no, porque no inventa hechos). Al pasar el chat, el turno suma aquí lo suyo.
     *
     * @var list<array{name: string, input: array<string, mixed>, output: array<string, mixed>|null, error: string|null}>
     */
    public array $transferCalls = [];

    /** @var list<array{from: string, to: string, reason: string}> los traspasos entre agentes de este mensaje, en orden */
    public array $transfers = [];

    /**
     * El agente ordena el chat (0.24.0): solo cuando atiende solo (no en una sugerencia ni en un seguimiento) o en
     * «Pruébalo». Lo fija `SalesAgent` antes de armar las herramientas.
     */
    public bool $organizing = false;

    /**
     * Lo que pidió ordenar en el turno (`Tools\OrganizeTools`), en orden: `{kind: label, label}`, `{kind: field, key,
     * label, value}`, `{kind: note, text}`, `{kind: close, reason}` y `{kind: stage, from, to, label, reason}` (0.46.0). Lo
     * aplica `Actions\ApplyChatOrganizing`.
     *
     * @var list<array<string, mixed>>
     */
    public array $organize = [];

    /**
     * Productos con foto (0.27.0, `send_product_photos`): los que pidió mandar en el turno, hasta `ProductPhotos::MAX`,
     * con la forma de `ProductPhotos::fromCatalog`. `SalesAgent` los manda después de la respuesta, cada uno con su foto.
     *
     * @var list<array<string, mixed>>
     */
    public array $productPhotos = [];

    /** Archivos de la biblioteca (0.87.0, `Tools\SendFileTools`): si el turno los puede mandar (en un seguimiento, no). Lo fija `SalesAgent`. */
    public bool $sendsFiles = false;

    /** @var list<SendableFile> los que el negocio marcó, como estaban al empezar el turno */
    public array $sendableFiles = [];

    /**
     * Los que pidió mandar, en orden y hasta `SendFileTools::MAX`: `Actions\SendTurnFiles` los manda después de la respuesta.
     *
     * @var array<string, array{source: string, name: string, status: string}> por el ID de la fuente
     */
    public array $files = [];

    /** @var list<array{source: string, version: string, name: string, minutes: int}>|null los que ya le llegaron en este chat (`SentFiles::for`) */
    public ?array $sentFiles = null;

    /**
     * El agente le pregunta al equipo (0.87.0, `TeamQuestions::prepare`): `live` si en este turno puede preguntar, `preview` si solo
     * se ve qué preguntaría (una sugerencia o «Pruébalo») y null si no pregunta.
     */
    public ?string $asksTeam = null;

    /** Con el negocio cerrado, cuándo contesta el equipo («mañana desde las 8:00 a. m.»); abierto o sin horario guardado, null. */
    public ?string $teamBack = null;

    /**
     * Lo que pregunta en este turno (`ask_team`) y lo que pide permiso para hacer (0.90.0, `Support\TeamApproval`): con `proposal` va lo
     * que quiere hacer y sus datos, y con `replaces`, la petición que reemplaza.
     *
     * @var list<array{question: string, context: string|null, options: list<string>, reusable: bool, proposal?: array<string, mixed>, replaces?: string|null}>
     */
    public array $teamAsks = [];

    /**
     * Pedirle permiso al equipo para hacer algo (0.90.0): `live` si en este turno le llega a alguien, `preview` si solo se ve qué pediría
     * y null si no puede (un seguimiento). No depende de «Le pregunta a tu equipo y sigue atendiendo»: lo decide el permiso de cada acción.
     */
    public ?string $asksPermission = null;

    /** @var list<TeamQuestion> lo que ya preguntó en el chat: sin contestar, sin decirle al cliente o contestado hace poco */
    public array $teamQuestions = [];

    /** La novedad con la que vuelve al chat sin que el cliente escriba (0.87.0, `SalesAgent::comeBack`). */
    public ?AgentNews $news = null;

    /** Puede quedar de avisar de un pedido de la tienda en este turno (0.87.0, `check_later`, `Orders\OrderChecks::prepare`). */
    public bool $checksOrders = false;

    /** @var list<OrderState> los pedidos que consultó en este turno, como están ahora */
    public array $ordersSeen = [];

    /** @var list<array{order: OrderState, waiting_for: string}> los pedidos de los que queda de avisar en este turno */
    public array $orderPromises = [];

    /** @var list<OrderCheck> los pedidos de los que ya quedó de avisar en el chat, o que revisa el equipo */
    public array $orderChecks = [];

    /** @var list<OrderNews> lo que ya se sabe de esos pedidos y la persona todavía no */
    public array $orderNews = [];

    /** El último mensaje que leyó el turno (para saber si alguien escribió mientras preparaba la respuesta). */
    public ?string $seenUntil = null;

    /** @var list<string> Las acciones que no se ofrecen porque su sistema está fallando (0.87.0, `ActionHealth`), por su nombre. */
    public array $restingActions = [];

    /** @var array<string, true> Las acciones que ya fallaron en este turno (0.87.0): varias fallas en la misma respuesta cuentan una vez. */
    public array $failedActions = [];

    /** En este turno le puede mostrar la tarjeta para comprobar quién es (0.90.0, `Tools\IdentityGate`): atiende sola y contesta un mensaje. */
    public bool $opensCheck = false;

    /** Le está pidiendo que compruebe quién es: apenas lo haga, le contesta sola (`Jobs\AnswerAfterCheck`). */
    public bool $askedIdentity = false;

    /** La clave del agente del turno (`main` para el principal). */
    public function agentKey(): string
    {
        return $this->agent->key ?? AgentProfile::MAIN;
    }

    public function __construct(
        public readonly Workspace $workspace,
        public readonly AgentSettings $settings,
        public readonly ?Site $site,
        public readonly ?Conversation $conversation,
        public readonly ?Contact $contact,
        public readonly bool $isTest = false,
    ) {}

    private ?Channel $channel = null;

    private ?Site $web = null;

    /** @var string|false|null `false`: todavía no se ha mirado */
    private string|false|null $identity = false;

    private ?bool $hidesProfile = null;

    /** `false`: todavía no se ha mirado. */
    private ProductFeed|false|null $productFile = false;

    /** El canal de la conversación; sin conversación (la prueba del panel), WhatsApp o un correo si es lo que se prueba (0.96.0). */
    public function channel(): Channel
    {
        if ($this->channel === null) {
            $account = $this->conversation !== null ? ChannelAccount::query()->find($this->conversation->channel_account_id) : null;
            $this->channel = $account !== null && $account->channel instanceof Channel ? $account->channel
                : (($this->situation['channel'] ?? null) === Channel::Email->value ? Channel::Email : Channel::WhatsApp);
        }

        return $this->channel;
    }

    /** La web en la que está la persona (0.95.0, `ChatStore`): la de su chat o la del negocio. Casi siempre es la misma desde la que se le vende (`$site`). */
    public function web(): ?Site
    {
        return $this->web ??= ($this->channel() === Channel::Web ? ChatStore::web($this->workspace->id, $this->conversation) : null) ?? $this->site;
    }

    /**
     * ¿Ya sabemos quién es? (0.90.0, `ChatIdentity::of`): `asks`, falta que lo compruebe; `proven`, lo comprobó; null, aquí no hay que
     * comprobarlo. La misma respuesta durante todo el turno.
     */
    public function identity(): ?string
    {
        if ($this->identity === false) {
            $this->identity = in_array($this->channel(), ChatIdentity::UNSURE, true) ? ChatIdentity::of($this->conversation) : null;
        }

        return $this->identity;
    }

    /**
     * ¿Detrás del chat hay una ficha de alguien y quien escribe todavía no comprobó que es esa persona? (0.90.0) Lo que dice esa ficha (el
     * nombre, las compras, lo que recuerda la IA) no sale de ahí. Si dejó sus datos en este mismo chat, la ficha es de quien escribe. En un
     * correo (0.96.0) la ficha siempre es de la dirección que alguien puso: sin comprobarla, nada de ella.
     */
    public function hidesProfile(): bool
    {
        return $this->hidesProfile ??= $this->contact !== null && $this->conversation !== null && $this->identity() === ChatIdentity::ASKS
            && ($this->conversation->isMail() || (CheckPerson::isSomeone($this->contact) && ! CheckPerson::metHere($this->contact, $this->conversation)));
    }

    /** El archivo de donde salen los productos de la tienda (0.95.0): no están en vivo y cada dato tiene su fecha. Null con nuestro plugin. */
    public function productFile(): ?ProductFeed
    {
        if ($this->productFile === false) {
            $this->productFile = FeedLookup::feed($this->site);
        }

        return $this->productFile;
    }

    /** ¿Quien escribe es esa persona y no alguien que escribió sus datos? En el chat de la web (0.90.0) y en un correo (0.96.0), solo si está comprobado. */
    public function knowsWho(): bool
    {
        return ! in_array($this->channel(), ChatIdentity::UNSURE, true) || $this->identity() === ChatIdentity::PROVEN;
    }
}
