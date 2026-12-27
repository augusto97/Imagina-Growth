<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Http;

use App\Domain\BankNotices\Models\BankPayment;
use App\Domain\Billing\Contracts\Entitlements;
use App\Domain\Capture\Forms\FormAnswers;
use App\Domain\Consent\Policy\PolicyDecision;
use App\Domain\Contacts\Http\ContactAccess;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Flows\Support\TemplateRef;
use App\Domain\Identity\IdentityResolver;
use App\Domain\Inbox\Actions\AssignConversation;
use App\Domain\Inbox\Actions\BlockChat;
use App\Domain\Inbox\Actions\BulkChats;
use App\Domain\Inbox\Actions\ChatReminders;
use App\Domain\Inbox\Actions\HeldSends;
use App\Domain\Inbox\Actions\InboxPresence;
use App\Domain\Inbox\Actions\MentionInNote;
use App\Domain\Inbox\Actions\RetryInboxMessage;
use App\Domain\Inbox\Actions\RunQuickReplySteps;
use App\Domain\Inbox\Actions\SendInboxMessage;
use App\Domain\Inbox\Actions\StartConversation;
use App\Domain\Inbox\Actions\UpdateConversation;
use App\Domain\Inbox\Contracts\ConversationAgent;
use App\Domain\Inbox\Models\ConversationNote;
use App\Domain\Inbox\Outcomes\ChatOutcome;
use App\Domain\Inbox\Outcomes\ClosedChats;
use App\Domain\Inbox\Outcomes\OutcomeStats;
use App\Domain\Inbox\Premium\InboxAccess;
use App\Domain\Inbox\Queries\ContactChats;
use App\Domain\Inbox\Queries\InboxMetrics;
use App\Domain\Inbox\Queries\InboxQuery;
use App\Domain\Inbox\Queries\ProductPicker;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Inbox\Support\ChatAccess;
use App\Domain\Inbox\Support\ChatTaken;
use App\Domain\Inbox\Support\InboxCursor;
use App\Domain\Inbox\Support\MetricsCsv;
use App\Domain\Inbox\Support\NamedPanel;
use App\Domain\Inbox\Support\NoteMentions;
use App\Domain\Inbox\Support\NotYet;
use App\Domain\Inbox\Support\SentAnswer;
use App\Domain\Intelligence\Ai\Agent\Actions\SendTurnFiles;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProfile;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Models\ContactMemory;
use App\Domain\Intelligence\Ai\Agent\Support\AgentMemory;
use App\Domain\Intelligence\Ai\Agent\Support\TeamQuestionCards;
use App\Domain\Intelligence\Ai\Exceptions\AiUnavailable;
use App\Domain\Intelligence\Ai\Support\AiFailureMessage;
use App\Domain\Loyalty\Models\LoyaltyProgram;
use App\Domain\Loyalty\Support\InStore;
use App\Domain\Messaging\Email\Mailbox\SuggestedReply;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Jobs\SyncImaginaWhatsReplies;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\WhatsAppSender;
use App\Domain\Payments\Support\PaymentLinks;
use App\Domain\SalesQuotes\Panel\QuoteStrip;
use App\Domain\Services\Leads\Brief\UpdateLeadBrief;
use App\Domain\Services\Leads\Http\LeadController;
use App\Domain\Services\Leads\Http\LeadPresenter;
use App\Domain\Templates\Models\Template;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\User;
use App\Support\Ids\PrefixedId;
use App\Support\Phone\Phone;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\WorkspaceLocale;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * API de la bandeja (M11) dentro de /api/w/{workspace}. Ver y responder pide
 * `useInbox`; quien no ve todos los contactos (rol agente) solo ve y toca las
 * conversaciones que tiene asignadas.
 */
final class InboxController
{
    /** Chats que se le devuelven a la IA de una vez (0.77.0). */
    private const MAX_GIVE_BACK = 50;

    /** Lo más largo que puede ser un periodo elegido en Métricas (0.81.0). */
    private const MAX_METRIC_DAYS = 400;

    public function __construct(private readonly CurrentWorkspace $current, private readonly InboxQuery $query) {}

    /** GET inbox/conversations */
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $f = $request->validate([
            'view' => ['nullable', Rule::in(['all', 'mine', 'unassigned', 'ai', 'needs_person', 'personal', 'mentioned'])],
            'status' => ['nullable', Rule::in(['open', 'pending', 'closed', 'all'])],
            'label' => ['nullable', 'string', 'max:32'],
            'intent' => ['nullable', 'string', 'max:16'],
            'q' => ['nullable', 'string', 'max:120'],
            // La página siguiente (0.26.1): `{fecha}|{id}` de `next_before` (o una fecha sola, como hasta la 0.26.0).
            'before' => ['nullable', 'string', 'max:'.InboxCursor::MAX_LENGTH],
            'channel' => ['nullable', Rule::in(['whatsapp', 'messenger', 'instagram', 'web', 'email'])],
            // La calidad (0.18.0): «Nota baja» y los chats de un tema.
            'quality' => ['nullable', Rule::in(['low'])],
            'topic' => ['nullable', 'string', 'max:40'],
            // Las respuestas que esperan la aprobación de una persona (0.22.0).
            'ai_review' => ['nullable', 'boolean'],
            // Lo que la IA le pregunta al equipo (0.87.0).
            'ai_question' => ['nullable', 'boolean'],
            // El agente que atiende (0.23.0): una clave o `main`.
            'ai_agent' => ['nullable', 'string', 'regex:'.AgentProfile::KEY],
            // El orden (C8, 0.27.0): lo más reciente primero o quién lleva más esperando.
            'sort' => ['nullable', Rule::in(['recent', 'waiting'])],
            // El equipo del chat (0.39.0).
            'team' => ['nullable', 'string', 'max:40'],
            // Solo los chats con mensajes sin leer (0.59.1), con cualquier vista y filtro.
            'unread' => ['nullable', 'boolean'],
            // Lo que abre «Ahora» (0.88.0): de quién es, los que esperan hace más de tantos minutos y los que la IA atiende sola.
            'assignee' => ['nullable', 'string', 'regex:/^(none|usr_[0-9A-Z]{26})$/'],
            'waited' => ['nullable', 'integer', 'min:1', 'max:1440'],
            'ai_alone' => ['nullable', 'boolean'],
            // Cómo terminaron (0.88.0): el resultado, quién lo cerró y entre qué días.
            ...ClosedChats::rules(),
            // «Ver los chats» de un problema por el que muchos escriben (0.93.0).
            'incident' => ['nullable', 'string', 'regex:/^inc_[0-9A-Z]{26}$/'],
        ]);

        return response()->json($this->query->list($this->current->get(), $this->userId($request), $this->seesAll(), $f));
    }

    /** GET inbox/labels: las etiquetas de los chats que la persona ve, para filtrar la lista (C8, 0.27.0) */
    public function labels(Request $request): JsonResponse
    {
        Gate::authorize('ws.useInbox');

        return response()->json(['data' => $this->query->labels($this->userId($request), $this->seesAll())]);
    }

    /** GET inbox/badge: chats con mensajes sin leer y los que esperan a una persona (la pestaña y el menú, 0.9.0) */
    public function badge(Request $request): JsonResponse
    {
        Gate::authorize('ws.useInbox');

        return response()->json($this->query->badge($this->userId($request), $this->seesAll()));
    }

    /** GET inbox/conversations/{id}/peek: nombre y comienzo del último mensaje, para el aviso con la app abierta */
    public function peek(Request $request, string $conversation): JsonResponse
    {
        return response()->json($this->query->peek($this->open($request, $conversation)));
    }

    /**
     * POST inbox/conversations {contact_id} o {phone, name?}, y `channel_account_id` opcional: abre el chat de esa
     * persona o lo crea vacío, sin enviar nada (C1, 0.27.0; «Nuevo chat», `bandeja?contacto=` y «Escribir»).
     */
    public function start(Request $request, StartConversation $start): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $data = $request->validate([
            'contact_id' => ['required_without:phone', 'nullable', 'string', 'max:40'],
            'phone' => ['required_without:contact_id', 'nullable', 'string', 'max:40'],
            'name' => ['nullable', 'string', 'max:120'],
            'channel_account_id' => ['nullable', 'string', 'max:40'],
            // Un correo (0.96.0): con asunto empieza un hilo nuevo.
            'subject' => ['sometimes', 'required', 'string', 'max:200'],
        ]);
        $workspace = $this->current->get();
        $contact = is_string($data['contact_id'] ?? null) ? ContactAccess::find($data['contact_id']) : null;
        $e164 = null;
        if ($contact === null) {
            $e164 = Phone::toE164((string) ($data['phone'] ?? ''), (string) ($workspace->country ?: 'CO'));
            if ($e164 === null) {
                $message = __('Escribe un número de WhatsApp válido, con el indicativo del país.');

                return response()->json(['message' => $message, 'errors' => ['phone' => [$message]]], 422);
            }
        }
        $account = null;
        if (is_string($data['channel_account_id'] ?? null)) {
            $accountId = PrefixedId::decode(ChannelAccount::ID_PREFIX, $data['channel_account_id']);
            $account = $accountId !== null ? ChannelAccount::query()->find($accountId) : null;
            abort_if($account === null, 404);
        }
        try {
            if (isset($data['subject'])) {
                abort_if($contact === null, 422);
                $chat = $start->mail($workspace, $contact, $data['subject'], $account, $this->userId($request), $this->seesAll());

                return response()->json(['conversation_id' => $chat->publicId(), 'created' => $chat->wasRecentlyCreated, 'contact_created' => false], $chat->wasRecentlyCreated ? 201 : 200);
            }
            $result = $start->handle($workspace, $contact, $e164, $data['name'] ?? null, $account, $this->userId($request), $this->seesAll());
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (ChatTaken) {
            return response()->json(['message' => __('Este chat lo atiende otra persona del equipo. Pídele que te lo asigne.')], 403);
        }

        return response()->json([
            'conversation_id' => $result['conversation']->publicId(),
            'created' => $result['created'],
            'contact_created' => $result['contact_created'],
        ], $result['created'] ? 201 : 200);
    }

    /** GET inbox/conversations/{id} */
    /**
     * GET inbox/contacts/{contact}/chat — el chat de una persona visto desde otro módulo (la cita; K2, 0.27.0): el más
     * reciente que quien mira puede abrir y sus últimos 3 mensajes, o si lo atiende otra persona o se puede empezar.
     */
    public function contactChat(Request $request, string $contact, ContactChats $chats): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $model = ContactAccess::find($contact);

        return response()->json($chats->peek([(string) $model->id], $this->userId($request), $this->seesAll())[(string) $model->id]);
    }

    public function show(Request $request, string $conversation): JsonResponse
    {
        $c = $this->open($request, $conversation);
        // Imagina Whats (0.8.1): al abrir el chat se trae lo que el equipo respondió desde la app de WhatsApp y no
        // llegó por webhook (como mucho una vez cada 90 s por chat; llega a la bandeja en tiempo real).
        if (ChannelAccount::query()->whereKey($c->channel_account_id)->value('provider') === ChannelAccount::IMAGINA_WHATS
            && Cache::add('igr:iw-sync:'.$c->id, 1, 90)) {
            SyncImaginaWhatsReplies::dispatch($c->workspace_id, $c->id);
        }

        // Lo que esta persona acaba de mandar y todavía puede deshacer, o no pudo salir (0.88.0, `HeldSends`), y las cotizaciones de quien escribe que
        // todavía piden algo (0.92.0, `QuoteStrip`).
        return response()->json($this->query->detail($c, $request->query('before') !== null ? (string) $request->query('before') : null) + ['held' => HeldSends::of($c, $this->userId($request)),
            'quotes' => app(QuoteStrip::class)->of($c->contact_id)]);
    }

    /**
     * GET inbox/conversations/{id}/history?before= — los mensajes anteriores de un chat (E2, 0.26.1): la página antes del
     * `next_before` que dio el chat o la página anterior, con sus notas y eventos. Con los permisos del chat.
     */
    public function history(Request $request, string $conversation): JsonResponse
    {
        $c = $this->open($request, $conversation);
        $data = $request->validate(['before' => ['required', 'string', 'max:'.InboxCursor::MAX_LENGTH]]);

        return response()->json($this->query->history($c, (string) $data['before']));
    }

    /** GET inbox/conversations/{id}/panel */
    public function panel(Request $request, string $conversation): JsonResponse
    {
        $c = $this->open($request, $conversation);
        $data = $this->query->panel($this->current->get(), $c);
        // A quien solo nombraron en el chat (0.88.0), lo que hace falta para responderle, sin el resto de su perfil.
        if (! ChatAccess::carries($c, $this->userId($request), $this->seesAll())) {
            return response()->json(NamedPanel::from($data));
        }
        // La ficha del lead que la IA llena con esta conversación (M18).
        if ($data !== [] && Gate::allows('ws.useLeads')) {
            $lead = UpdateLeadBrief::openLead($c->contact_id);
            $data['lead'] = $lead !== null ? LeadPresenter::panel($lead, LeadController::canOpen($lead, $this->userId($request))) : null;
            // «Agregar al embudo» (0.41.0): sin lead abierto, con el embudo en el plan.
            $data['lead_offer'] = $lead === null && ChatLeadController::offered(app(Entitlements::class), $this->current->get());
        }
        // Lo que el agente con IA recuerda de esta persona (0.12.0): se ve y se puede olvidar desde el chat.
        if ($data !== []) {
            $data['ai_memory'] = self::aiMemory($c->contact_id);
            // Lo que respondió en los formularios del sitio y de los anuncios (0.75.0).
            $data['form_answers'] = $c->contact_id !== null ? FormAnswers::forContact($c->contact_id, 3) : [];
            // Cobros (0.51.0): «Cobrar» con Mercado Pago o Wompi y los últimos enlaces de la persona.
            $contact = Contact::query()->find($c->contact_id);
            $data['charges'] = $contact !== null ? PaymentLinks::panel($contact) : null;
            // Avisos del banco (0.96.0): si hay alguno por confirmar, el perfil pide los que parecen ser de esta persona.
            $data['bank_payments'] = $contact !== null && BankPayment::query()->where('state', BankPayment::OPEN)->exists();
            // Todas sus cotizaciones (0.92.0): la franja de arriba lleva solo las que piden algo.
            $data['sales_quotes'] = app(QuoteStrip::class)->all($contact?->id);
            // «Sumar compra en el local» (0.56.0): con el programa activo y la opción encendida; null si no.
            $data['in_store'] = $contact !== null ? InStore::panel(LoyaltyProgram::query()->first(), $contact, $this->current->get()) : null;
        }

        return response()->json($data);
    }

    /**
     * DELETE inbox/conversations/{id}/ai-memory — la IA olvida lo que recordaba de la persona: un dato (`index`, en el
     * orden en que se muestran) o todo. Con los permisos del chat; queda en la auditoría sin el texto.
     */
    public function forgetAiMemory(Request $request, string $conversation, RecordAuditLog $audit): JsonResponse
    {
        $c = $this->find($request, $conversation);
        $data = $request->validate(['index' => ['nullable', 'integer', 'min:0', 'max:'.(ContactMemory::MAX_FACTS - 1)]]);
        $owner = AgentMemory::ownerId($c->contact_id);
        $memory = $owner !== null ? ContactMemory::query()->where('contact_id', $owner)->first() : null;
        if ($memory !== null) {
            if (isset($data['index'])) {
                $facts = array_values((array) $memory->facts);
                abort_unless(isset($facts[(int) $data['index']]), 404);
                array_splice($facts, (int) $data['index'], 1);
                $memory->forceFill(['facts' => $facts])->save();
            } else {
                $memory->delete();
            }
            $audit->handle('contact.ai_memory_forgotten', $memory, ['scope' => isset($data['index']) ? 'fact' : 'all', 'via' => 'inbox'], $c->workspace_id, null, $this->userId($request));
        }

        return response()->json(['ai_memory' => self::aiMemory($c->contact_id)]);
    }

    /** @return array{facts: list<string>, pending: string|null, updated_at: string|null}|null */
    private static function aiMemory(?string $contactId): ?array
    {
        $owner = AgentMemory::ownerId($contactId);
        $memory = $owner !== null ? ContactMemory::query()->where('contact_id', $owner)->first() : null;
        if ($memory === null || ($memory->texts() === [] && trim((string) $memory->pending) === '')) {
            return null;
        }

        return ['facts' => $memory->texts(), 'pending' => trim((string) $memory->pending) ?: null, 'updated_at' => $memory->updated_at?->toIso8601String()];
    }

    /** POST inbox/conversations/{id}/messages */
    public function send(Request $request, string $conversation, SendInboxMessage $send): JsonResponse
    {
        $c = $this->open($request, $conversation);
        $data = $request->validate([
            'type' => ['required', Rule::in(['text', 'template', 'product', 'products', 'cart_link', 'payment_link', 'pending_payment', 'coupon', 'media', 'location'])],
            'client_id' => ['required', 'uuid'],
            // Sin tope aquí: cuánto cabe depende del canal, y si se pasa lo dice `SendInboxMessage` (0.85.0).
            'text' => ['required_if:type,text', 'nullable', 'string'],
            'template_id' => ['required_if:type,template', 'nullable', 'string', 'max:40'],
            'variables' => ['nullable', 'array', 'max:20'],
            // 64 (0.95.0): el producto de un archivo lleva el código que le puso la tienda.
            'product_id' => ['required_if:type,product', 'nullable', 'string', 'max:64'],
            'note' => ['nullable', 'string', 'max:500'],
            // Productos con foto (0.27.0): de 1 a 3, cada uno con su foto si el canal manda imágenes.
            // Hasta 10 con carrusel (0.52.0); SendInboxMessage aplica el tope del número.
            'product_ids' => ['required_if:type,products', 'nullable', 'array', 'min:1', 'max:10'],
            'product_ids.*' => ['string', 'max:64'],
            'items' => ['required_if:type,cart_link', 'required_if:type,payment_link', 'nullable', 'array', 'max:20'],
            // El envío del enlace de pago (0.80.0): la dirección, la tarifa elegida y el total que se vio con ella.
            'shipping' => ['sometimes', 'nullable', 'array:address,rate_id,total'],
            ...self::addressRules('shipping.address', 'required_with:shipping'),
            'shipping.address.address_1' => ['required_with:shipping', 'string', 'max:200'],
            'shipping.address.city' => ['required_with:shipping', 'string', 'max:100'],
            'shipping.rate_id' => ['required_with:shipping', 'string', 'max:200'],
            'shipping.total' => ['required_with:shipping', 'numeric', 'min:0'],
            'coupon' => ['nullable', 'string', 'max:40'],
            'kind' => ['nullable', Rule::in(['percent', 'fixed_cart', 'free_shipping'])],
            'amount' => ['nullable', 'numeric', 'min:0'],
            'days' => ['nullable', 'integer', 'min:1', 'max:30'],
            'upload_id' => ['required_if:type,media', 'nullable', 'string', 'max:40'],
            // Un correo (0.96.0): más archivos y a quién va en copia. Lo revisa `MailDraft`, que dice cuál corregir.
            'files' => ['sometimes', 'nullable', 'array', 'max:10'],
            'files.*' => ['string', 'max:40'],
            'cc' => ['sometimes', 'nullable', 'array', 'max:10'],
            'cc.*' => ['array:email,name'],
            'cc.*.email' => ['required', 'string', 'max:254'],
            'cc.*.name' => ['nullable', 'string', 'max:200'],
            // El enlace para pagar un pedido pendiente (0.16.0) y «Responder yo» sin apagar la IA.
            'order_id' => ['required_if:type,pending_payment', 'nullable', 'string', 'max:40'],
            'keep_ai' => ['sometimes', 'boolean'],
            // «Responder a este mensaje» (0.27.0): el `msg_…` citado, de este chat.
            'reply_to' => ['sometimes', 'nullable', 'string', 'max:40'],
            // La ubicación del local de una respuesta rápida (0.32.0, C6).
            'location' => ['required_if:type,location', 'nullable', 'array'],
            'location.lat' => ['required_with:location', 'numeric', 'between:-90,90'],
            'location.lng' => ['required_with:location', 'numeric', 'between:-180,180'],
            'location.name' => ['nullable', 'string', 'max:200'],
            'location.address' => ['nullable', 'string', 'max:200'],
            // La respuesta rápida que se usó (0.88.0, docs/diseno/equipo-en-orden.md §2.3): lo que hace con el chat, si el mensaje sale.
            'quick_reply_id' => ['sometimes', 'nullable', 'string', 'max:40'],
            // El borrador de la IA que se manda tal cual en un correo (0.96.0): sale una sola vez.
            'draft_id' => ['sometimes', 'nullable', 'string', 'max:40'],
        ]);
        $draft = $data['draft_id'] ?? null;
        try {
            SuggestedReply::claim($c, $draft, (string) $data['client_id']);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        try {
            $result = $send->handle($c, $data, $this->userId($request));
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } finally {
            SuggestedReply::settled($c, $draft);
        }

        return $this->sent($c, $result + $this->replySteps($request, $c, $data, $result['status']));
    }

    /**
     * «Y además» de la respuesta rápida, después de que el mensaje salió (0.88.0, `RunQuickReplySteps`).
     *
     * @param  array<string, mixed>  $data
     * @return array{steps?: array{done: list<string>, missing: list<string>, undo: string|null, gone: bool}} `gone`: el chat ya no le aparece a quien la usó
     */
    private function replySteps(Request $request, Conversation $c, array $data, string $status): array
    {
        if (! isset($data['quick_reply_id']) || ! ChatAccess::carries($c, $this->userId($request), InboxAccess::seesAll())) {
            return []; // quien solo entró porque lo nombraron responde, y nada más: el chat lo mueve quien lo lleva
        }
        $steps = app(RunQuickReplySteps::class)->afterSend($this->current->get(), $c, (string) $data['quick_reply_id'], (string) $data['client_id'], $status, $this->userId($request));

        return $steps === null ? [] : ['steps' => $steps + ['gone' => ! app(InboxAccess::class)->sees($request, $c)]];
    }

    /** POST inbox/conversations/{id}/messages/{message}/retry: «Volver a enviar» uno que no salió (0.84.0, `RetryInboxMessage`). */
    public function retry(Request $request, string $conversation, string $message, RetryInboxMessage $retry): JsonResponse
    {
        $c = $this->open($request, $conversation);
        $id = PrefixedId::decode(Message::ID_PREFIX, $message);
        $row = $id !== null ? Message::query()->where('conversation_id', $c->id)->where('direction', 'out')->find($id) : null;
        abort_if($row === null, 404);
        try {
            $result = $retry->handle($c, $row, $this->userId($request));
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return $this->sent($c, $result);
    }

    /** @param  array{status: string, message_id: string|null, until: string|null, reason: string|null, ...}  $result */
    private function sent(Conversation $c, array $result): JsonResponse
    {
        [$body, $code] = SentAnswer::of($this->current->get(), $c, $result);

        return response()->json($body, $code);
    }

    /** POST inbox/conversations/{id}/assign {user_id|null, seen?}: `seen` al asignárselo uno mismo, como en `take` (0.81.0). */
    public function assign(Request $request, string $conversation, AssignConversation $assign): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $data = $request->validate(['user_id' => ['nullable', 'string', 'max:40'], 'seen' => ['sometimes', 'nullable', 'string', 'max:40']]);
        $check = array_key_exists('seen', $data);
        if ($check && $this->query->takenFromQueue($conversation, $this->userId($request), $this->seesAll())) {
            return self::taken();
        }
        $c = $this->find($request, $conversation);
        $userId = $data['user_id'] !== null ? PrefixedId::decode(User::ID_PREFIX, (string) $data['user_id']) : null;
        // Un agente solo puede soltar la suya; reasignar a otros es de quien ve todo.
        if (! $this->seesAll() && $userId !== null && $userId !== $this->userId($request)) {
            abort(403);
        }
        try {
            $userId !== null && $userId === $this->userId($request)
                ? $assign->claim($c, $userId, $check, PrefixedId::decode(User::ID_PREFIX, $data['seen'] ?? null))
                : $assign->assign($c, $userId, $this->userId($request));
        } catch (ChatTaken $e) {
            return self::taken($e->getMessage());
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($this->query->detail($c->refresh()));
    }

    /**
     * PATCH inbox/conversations/{id} {status?, labels?, labels_add?, labels_remove?, ai_mode?}. `labels` reemplaza todas;
     * `labels_add` y `labels_remove` (0.81.0) cambian solo esas, sin perder las que puso otra persona.
     */
    public function update(Request $request, string $conversation, UpdateConversation $update): JsonResponse
    {
        $c = $this->find($request, $conversation);
        $was = $c->status;
        $data = $request->validate([
            'status' => ['sometimes', Rule::in(UpdateConversation::STATUSES)],
            'labels' => ['sometimes', 'array', 'max:10'],
            'labels.*' => ['string', 'max:32'],
            'labels_add' => ['sometimes', 'array', 'max:10'],
            'labels_add.*' => ['string', 'max:32'],
            'labels_remove' => ['sometimes', 'array', 'max:20'],
            'labels_remove.*' => ['string', 'max:64'],
            'ai_mode' => ['sometimes', Rule::in(UpdateConversation::AI_MODES)],
            // Cómo terminó (0.88.0): con `status = closed`, el resultado con el que se cierra; solo, corrige el de un chat ya cerrado.
            'outcome' => ['sometimes', 'nullable', 'string', 'max:24'],
        ]);
        $actor = $this->userId($request);
        $status = $data['status'] ?? null;
        $closing = $status === 'closed' && $c->status !== 'closed';
        // Si alguien más lo cerró mientras tanto, «Cerrar sin resultado» no borra lo que dijo.
        $fixing = $c->status === 'closed' && ($status === null ? array_key_exists('outcome', $data) : $status === 'closed' && isset($data['outcome']));
        $outcome = $closing || $fixing ? ChatOutcome::chosen($c, $data['outcome'] ?? null) : null;
        try {
            if ($fixing) {
                $update->outcome($c, $outcome, $actor);
            }
            if ($status !== null) {
                $update->status($c, $status, $actor, outcome: $outcome);
            }
            if (array_key_exists('labels', $data)) {
                $update->labels($c, array_values((array) $data['labels']), $actor);
            }
            if (isset($data['labels_add']) || isset($data['labels_remove'])) {
                $update->changeLabels($c, array_values($data['labels_add'] ?? []), array_values($data['labels_remove'] ?? []), $actor);
            }
            if (isset($data['ai_mode'])) {
                $update->aiMode($c, $data['ai_mode'], $actor);
            }
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        if ($was !== 'pending' && $c->status === 'pending') {
            ChatReminders::endSnooze($c); // en espera a mano es sin hora: la de un «Posponer» que ya se abrió no vuelve a contar (0.88.0)
        }

        return response()->json($this->query->detail($c->refresh()));
    }

    /**
     * POST inbox/conversations/give-back {conversations}: «Devolver a la IA» varios chats a la vez (0.77.0), con lo mismo que
     * hacerlo en cada uno: solo los que la persona ve. Los cerrados, los que la IA ya atiende o a quienes no les responde
     * (familia, equipo, proveedores) y los que esperan que alguien apruebe una respuesta se quedan como están. Desde la 0.88.0 es
     * `BulkChats` (el panel pide `POST inbox/bulk`, con «Deshacer»); esta ruta sigue para quien ya la usa.
     */
    public function giveBack(Request $request, BulkChats $bulk): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $data = $request->validate([
            'conversations' => ['required', 'array', 'min:1', 'max:'.self::MAX_GIVE_BACK],
            'conversations.*' => ['string', 'max:40'],
        ]);
        if (! AgentSettings::current($this->current->id())->enabled) {
            return response()->json(['message' => __('El agente con IA está apagado. Préndelo y vuelve a intentar.')], 422);
        }
        $returned = $bulk->handle($this->current->get(), $this->userId($request), $this->seesAll(), 'give_back', array_values($data['conversations']))['done'];

        return response()->json(['returned' => $returned, 'skipped' => count($data['conversations']) - $returned]);
    }

    /** POST inbox/conversations/{id}/handoff {reason} */
    public function handoff(Request $request, string $conversation, UpdateConversation $update): JsonResponse
    {
        $c = $this->find($request, $conversation);
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:64']]);
        $update->handoff($c, (string) ($data['reason'] ?? 'manual'), $this->userId($request));

        return response()->json($this->query->detail($c->refresh()));
    }

    /**
     * POST inbox/conversations/{id}/take {seen?}: «Tomar el chat» (queda asignado a quien lo toma y la IA se pausa, 0.8.0).
     * `seen` (0.81.0) es a quién veía asignado (`usr_…` o null): si otra persona lo tomó un momento antes, 409 con su nombre.
     */
    public function take(Request $request, string $conversation, UpdateConversation $update): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $data = $request->validate(['seen' => ['sometimes', 'nullable', 'string', 'max:40']]);
        $check = array_key_exists('seen', $data);
        $userId = $this->userId($request);
        // Un chat de la cola de su equipo deja de verse cuando alguien lo toma: se le dice en vez de «no existe».
        if ($check && $this->query->takenFromQueue($conversation, $userId, $this->seesAll())) {
            return self::taken();
        }
        $c = $this->find($request, $conversation);
        try {
            $update->take($c, $userId, $check, PrefixedId::decode(User::ID_PREFIX, $data['seen'] ?? null));
        } catch (ChatTaken $e) {
            return self::taken($e->getMessage());
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($this->query->detail($c->refresh()));
    }

    private static function taken(string $name = ''): JsonResponse
    {
        return response()->json(['message' => $name !== '' ? __(':name acaba de tomar este chat.', ['name' => $name]) : __('Otra persona de tu equipo acaba de tomar este chat.')], 409);
    }

    /**
     * PATCH inbox/conversations/{id}/contact {first_name, last_name} (0.9.0): quien atiende el chat le pone nombre al
     * cliente (el que vino de WhatsApp suele ser un apodo o nada). Con los permisos del chat, no los de «Personas».
     */
    public function rename(Request $request, string $conversation, RecordAuditLog $audit): JsonResponse
    {
        $c = $this->find($request, $conversation);
        $data = $request->validate([
            'first_name' => ['required', 'string', 'max:120'],
            'last_name' => ['nullable', 'string', 'max:120'],
        ]);
        $contact = Contact::query()->find($c->contact_id);
        abort_if($contact === null, 404);
        $contact->fill(['first_name' => trim((string) $data['first_name']), 'last_name' => trim((string) ($data['last_name'] ?? '')) ?: null]);
        if ($contact->isDirty('first_name') || $contact->isDirty('last_name')) {
            $contact->setAttribute('name_prefix_bidx', IdentityResolver::namePrefixes($contact->workspace_id, ($contact->first_name ?? '').' '.($contact->last_name ?? '')));
            $contact->save();
            $audit->handle('contact.updated', $contact, ['fields' => ['first_name', 'last_name'], 'via' => 'inbox'], $contact->workspace_id);
            event(new InboxUpdated($c->workspace_id, $c->publicId(), 'contact', $c->assignee_id));
        }

        return response()->json($this->query->detail($c->refresh()));
    }

    /** POST inbox/conversations/{id}/read: `read` dice si quedó leído (no, si lo atiende otra persona). */
    public function read(Request $request, string $conversation, UpdateConversation $update): JsonResponse
    {
        $c = $this->open($request, $conversation);
        // A quien solo nombraron (0.88.0) no le toca: los mensajes sin leer son de quien lleva el chat o de quienes lo pueden tomar.
        if (ChatAccess::carries($c, $this->userId($request), $this->seesAll())) {
            $c = $update->markRead($c, $this->userId($request));
        }

        return response()->json(['ok' => true, 'read' => (int) $c->unread_count === 0]);
    }

    /** POST inbox/conversations/{id}/unread: «Marcar como no leído» (0.78.0) */
    public function unread(Request $request, string $conversation, UpdateConversation $update): JsonResponse
    {
        $c = $this->find($request, $conversation);
        HeldSends::flush($c, $this->userId($request), everyone: true); // si saliera después, se quitaría la marca (0.88.0)
        $update->markUnread($c);

        return response()->json(['ok' => true]);
    }

    /** POST inbox/conversations/{id}/block: «Bloquear» (0.80.0). `blocked.scope` dice si también quedó en el canal (`ChatBlock`). */
    public function block(Request $request, string $conversation, BlockChat $block): JsonResponse
    {
        return response()->json($this->query->detail($block->block($this->find($request, $conversation), $this->userId($request))->refresh()));
    }

    /** DELETE inbox/conversations/{id}/block: «Desbloquear» */
    public function unblock(Request $request, string $conversation, BlockChat $block): JsonResponse
    {
        try {
            $c = $block->unblock($this->find($request, $conversation), $this->userId($request));
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($this->query->detail($c->refresh()));
    }

    /** GET inbox/blocked: las personas bloqueadas que ve quien pregunta, la más reciente primero (0.80.0) */
    public function blocked(Request $request): JsonResponse
    {
        Gate::authorize('ws.useInbox');

        return response()->json(['data' => $this->query->blocked($this->userId($request), $this->seesAll())]);
    }

    /**
     * POST inbox/conversations/{id}/notes {body, for_ai?, mentions?}. En una nota interna (0.88.0), los «@Nombre» les avisan a esos
     * compañeros (`MentionInNote`): `mentions` es lo que se eligió en la lista, para no confundir a dos que se llamen igual. Las
     * instrucciones para la IA son de quien lleva el chat y no nombran a nadie.
     */
    public function note(Request $request, string $conversation, UpdateConversation $update, MentionInNote $mention): JsonResponse
    {
        $forAi = $request->boolean('for_ai');
        $c = $forAi ? $this->find($request, $conversation) : $this->open($request, $conversation);
        $data = $request->validate(['body' => ['required', 'string', 'max:4000'], 'for_ai' => ['sometimes', 'boolean'],
            'mentions' => ['sometimes', 'array', 'max:'.NoteMentions::MAX], 'mentions.*' => ['string', 'max:40']]);
        try {
            $done = $forAi ? ['note' => $update->note($c, (string) $data['body'], $this->userId($request), true), 'told' => [], 'which' => []]
                : $mention->handle($c, (string) $data['body'], $this->userId($request), array_values($data['mentions'] ?? []));
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        $note = $done['note'];

        return response()->json(['id' => $note->publicId(), 'body' => $note->body, 'for_ai' => (bool) $note->for_ai, 'at' => $note->created_at?->toIso8601String(),
            'told' => $done['told'], 'which' => $done['which']], 201);
    }

    /** DELETE inbox/conversations/{id}/ai-instructions/{note}: «Quitar» la instrucción para la IA de este chat (0.16.0) */
    public function clearInstruction(Request $request, string $conversation, string $note, UpdateConversation $update): JsonResponse
    {
        $c = $this->find($request, $conversation);
        $id = PrefixedId::decode(ConversationNote::ID_PREFIX, $note);
        abort_if($id === null || ! $update->clearInstruction($c, $id, $this->userId($request)), 404);

        return response()->json(['ok' => true]);
    }

    /**
     * POST inbox/conversations/{id}/suggest: sugerencia del agente de IA, para el último mensaje o para uno del cliente
     * (`message_id`, 0.16.0), con las fuentes que leyó («Según: …») y los archivos que mandaría (0.87.0).
     */
    public function suggest(Request $request, string $conversation, ConversationAgent $agent): JsonResponse
    {
        $c = $this->open($request, $conversation);
        $data = $request->validate(['message_id' => ['sometimes', 'nullable', 'string', 'max:40']]);
        $messageId = is_string($data['message_id'] ?? null) ? PrefixedId::decode(Message::ID_PREFIX, $data['message_id']) : null;
        $message = $messageId !== null ? Message::query()->where('conversation_id', $c->id)->where('direction', 'in')->find($messageId) : null;
        abort_if(is_string($data['message_id'] ?? null) && $message === null, 404);
        try {
            $suggestion = $agent->suggest($c, $message);
        } catch (AiUnavailable $e) {
            $admin = (bool) ($request->user()?->getAttributes()['is_platform_admin'] ?? false);
            $why = AiFailureMessage::for($e->reason, $e->errorCode, $e->detail, 'sales_agent', $admin, $c->workspace_id);

            return response()->json(['message' => $why['message'], 'reason' => $e->reason, 'fix' => $why['fix']], 503);
        }
        $turn = $suggestion !== null ? AgentTurn::query()->where('conversation_id', $c->id)->where('status', 'suggested')->where('is_test', false)->latest('id')->first() : null;

        return response()->json(['suggestion' => $suggestion, 'sources' => InboxQuery::sources($turn?->validation), 'files' => $turn !== null ? SendTurnFiles::shown($turn) : [],
            'asks' => TeamQuestionCards::wouldAsk($turn?->validation), 'wants' => TeamQuestionCards::wouldAsk($turn?->validation, 'approval')]);
    }

    /** GET inbox/products?q= (catálogo del hub; el precio y el stock en vivo se consultan al enviar) */
    public function products(Request $request): JsonResponse
    {
        Gate::authorize('ws.useInbox');

        return response()->json(ProductPicker::search($this->current->id(), trim((string) $request->query('q', ''))));
    }

    /** GET inbox/conversations/{id}/products/{product}/options: las opciones de un producto variable, en vivo (0.24.2). */
    public function productOptions(Request $request, string $conversation, string $product, SendInboxMessage $send): JsonResponse
    {
        $c = $this->open($request, $conversation);
        try {
            return response()->json(['data' => $send->options($c, $product)]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /**
     * GET inbox/conversations/{id}/direct-payment?items=88,77:78: ¿ese carrito se puede cobrar con un enlace directo?
     * (0.75.0) Solo si nada se envía; si no, la pantalla ofrece el carrito listo.
     */
    public function directPayment(Request $request, string $conversation, SendInboxMessage $send): JsonResponse
    {
        $c = $this->open($request, $conversation);
        $data = $request->validate(['items' => ['required', 'string', 'max:900', 'regex:/^\d{1,20}(:\d{1,20})?(,\d{1,20}(:\d{1,20})?){0,19}$/']]);
        $items = array_map(function (string $line): array {
            [$product, $variation] = array_pad(explode(':', $line, 2), 2, null);

            return ['product_id' => $product, 'variation_id' => $variation, 'qty' => 1];
        }, explode(',', (string) $data['items']));

        try {
            $direct = $send->directPayment($c, $items);

            return response()->json(['direct' => $direct, 'shipping' => ! $direct && $send->quotesShipping($c)]);
        } catch (InvalidArgumentException) {
            return response()->json(['direct' => false, 'shipping' => false]); // sin una tienda conectada
        }
    }

    /**
     * POST inbox/conversations/{id}/shipping-quote {items, address?}: las formas de envío de la tienda para esos productos y
     * esa dirección, cada una con su costo y el total (0.80.0). La dirección no se guarda en el hub: va en el pedido.
     */
    public function shippingQuote(Request $request, string $conversation, SendInboxMessage $send): JsonResponse
    {
        $c = $this->open($request, $conversation);
        $data = $request->validate(['items' => ['required', 'array', 'min:1', 'max:20'], ...self::addressRules('address', 'sometimes')]);
        try {
            return response()->json($send->shippingQuote($c, $data['items'], $data['address'] ?? null));
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /** @return array<string, list<string>> */
    private static function addressRules(string $key, string $when): array
    {
        return [
            $key => [$when, 'nullable', 'array:country,state,city,postcode,address_1,address_2'],
            $key.'.country' => ['nullable', 'string', 'size:2'],
            $key.'.state' => ['nullable', 'string', 'max:100'],
            $key.'.city' => ['nullable', 'string', 'max:100'],
            $key.'.postcode' => ['nullable', 'string', 'max:20'],
            $key.'.address_1' => ['nullable', 'string', 'max:200'],
            $key.'.address_2' => ['nullable', 'string', 'max:200'],
        ];
    }

    /** GET inbox/templates?conversation=: plantillas de WhatsApp listas; con el chat, solo las que se pueden enviar por su número (0.77.0) */
    public function templates(Request $request): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $data = $request->validate(['conversation' => ['sometimes', 'string', 'max:40']]);
        $account = isset($data['conversation']) ? ChannelAccount::query()->find($this->open($request, (string) $data['conversation'])->channel_account_id) : null;
        $sender = new WhatsAppSender($this->current->id());
        // La misma regla de las automatizaciones (0.59.0): lista, o enlazada con la que Meta aprobó. Las de la biblioteca
        // quedan en borrador con su aprobada y no salían en la bandeja («Todavía no tienes plantillas aprobadas»).
        // Sin las que leen datos de una automatización sin valor por defecto (el código del cupón, la fecha de la cita, el
        // enlace del carrito): desde el chat no hay de dónde sacarlos y el envío fallaba con «revisa sus variables».
        $rows = Template::query()->inLibrary()->where('channel', 'whatsapp')->where('status', '!=', 'archived')
            ->where(fn (EloquentBuilder $q) => TemplateRef::usableWhatsapp($q->getQuery()))->orderBy('name')->get()
            ->filter(fn (Template $t) => self::fillableHere((array) ($t->variables ?? [])) && ($account === null || $sender->sends($account, $t->id)));

        return response()->json(['data' => $rows->values()->map(fn (Template $t) => ['id' => $t->publicId(), 'name' => $t->name, 'category' => $t->category,
            'variables' => self::freeVariables((array) ($t->variables ?? []))])->all()]);
    }

    /** GET inbox/agents: quién atiende la bandeja y en qué anda (0.88.0: su estado y a qué hora vuelve) */
    public function agents(InboxPresence $presence): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $ids = AssignConversation::agents($this->current->id());
        $people = $presence->people($this->current->id(), $ids);
        $users = User::query()->whereIn('id', $ids)->orderBy('name')->get(['id', 'name']);

        return response()->json(['data' => $users->map(fn (User $u) => ['id' => $u->publicId(), 'name' => $u->name] + $people[$u->id])->all()]);
    }

    /** GET inbox/metrics?days= o ?from=Y-m-d&to=Y-m-d (0.81.0: fechas propias, con el día final incluido) */
    public function metrics(Request $request, InboxMetrics $metrics): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        [$days, $from, $to] = $this->metricsPeriod($request);

        return response()->json($metrics->handle($this->current->get(), $days, $from, $to));
    }

    /** GET inbox/metrics/export (0.81.0): un CSV con las mismas cifras de la pantalla y una fila por persona. */
    public function exportMetrics(Request $request, InboxMetrics $metrics): StreamedResponse
    {
        Gate::authorize('ws.useInbox');
        [$days, $from, $to] = $this->metricsPeriod($request);
        $workspace = $this->current->get();
        $data = $metrics->handle($workspace, $days, $from, $to);
        [$userId, $seesAll] = [$this->userId($request), $this->seesAll()];

        return response()->streamDownload(fn () => WorkspaceLocale::run($workspace, function () use ($workspace, $data, $days, $from, $to, $userId, $seesAll): void {
            $tz = (string) ($workspace->timezone ?: 'America/Bogota');
            [$first, $last] = [($from ?? CarbonImmutable::now($tz)->subDays($days))->toDateString(), $to !== null ? $to->subDay()->toDateString() : CarbonImmutable::now($tz)->toDateString()];
            // «Cómo terminaron los chats» (0.88.0) va al final, con lo que ve quien descarga.
            MetricsCsv::write($workspace, $data, $first, $last, app(OutcomeStats::class)->rows($workspace, $userId, $seesAll, $first, $last));
        }), 'atencion-'.now()->format('Ymd').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** @return array{0: int, 1: CarbonImmutable|null, 2: CarbonImmutable|null} los días, o las fechas elegidas en la hora del negocio */
    private function metricsPeriod(Request $request): array
    {
        $data = $request->validate([
            'days' => ['nullable', Rule::in(['7', '30', '90', 7, 30, 90])],
            'from' => ['nullable', 'date_format:Y-m-d', 'required_with:to'],
            'to' => ['nullable', 'date_format:Y-m-d', 'required_with:from', 'after_or_equal:from'],
        ]);
        $days = (int) ($data['days'] ?? 30) ?: 30;
        if (! isset($data['from'], $data['to'])) {
            return [$days, null, null];
        }
        $tz = (string) ($this->current->get()->timezone ?: 'America/Bogota');
        [$from, $to] = [CarbonImmutable::parse((string) $data['from'], $tz)->startOfDay(), CarbonImmutable::parse((string) $data['to'], $tz)->startOfDay()->addDay()];
        if ($from->diffInDays($to) > self::MAX_METRIC_DAYS) {
            throw ValidationException::withMessages(['from' => __('El periodo puede ser de hasta :days días.', ['days' => self::MAX_METRIC_DAYS])]);
        }

        return [$days, $from, $to];
    }

    private function find(Request $request, string $publicId): Conversation
    {
        return app(InboxAccess::class)->find($request, $publicId);
    }

    /** Leer el chat, dejar notas y responder: también quien nombraron en él (0.88.0, `InboxAccess`). */
    private function open(Request $request, string $publicId): Conversation
    {
        return app(InboxAccess::class)->open($request, $publicId);
    }

    private function userId(Request $request): string
    {
        return (string) $request->user()?->getAuthIdentifier();
    }

    private function seesAll(): bool
    {
        return Gate::allows('ws.viewAllContacts');
    }

    /**
     * Si la bandeja puede llenar todas las variables de una plantilla: las de la persona (`contacto.*`), las del negocio
     * (`tienda.*`), las que escribe quien la manda (`bandeja.*`) o cualquiera con `| default:`.
     *
     * @param  array<mixed>  $mapping
     */
    public static function fillableHere(array $mapping): bool
    {
        $ok = true;
        array_walk_recursive($mapping, function (mixed $v) use (&$ok): void {
            if (! $ok || ! is_string($v) || preg_match_all('/\{\{(.*?)\}\}/s', $v, $m) === 0) {
                return;
            }
            foreach ($m[1] as $expr) {
                if (str_contains($expr, 'default') || preg_match('/^\s*(contacto|tienda|bandeja)\./', $expr) === 1) {
                    continue;
                }
                $ok = false;
            }
        });

        return $ok;
    }

    /**
     * Las variables de una plantilla que escribe el agente (`{{ bandeja.<clave> }}`).
     *
     * @param  array<mixed>  $mapping
     * @return list<string>
     */
    public static function freeVariables(array $mapping): array
    {
        $keys = [];
        array_walk_recursive($mapping, function (mixed $v) use (&$keys): void {
            if (is_string($v) && preg_match_all('/bandeja\.([A-Za-z0-9_]+)/', $v, $m) > 0) {
                array_push($keys, ...$m[1]);
            }
        });

        return array_values(array_unique($keys));
    }

    /** El motivo de una negación del despachador en palabras del usuario (lo usa también «Hoy» de leads). */
    public static function denied(string $reason, ?Channel $channel = null): string
    {
        if ($reason === PolicyDecision::CONTACT_BLOCKED) {
            return __('Bloqueaste a esta persona: desbloquéala en su chat para volver a escribirle.');
        }
        if ($channel === Channel::Web) {
            return match ($reason) {
                'web_chat_service_only' => __('Por el chat de la web solo se responde a quien escribió: no salen campañas, automatizaciones ni avisos.'),
                'channel_unavailable' => __('El chat de la web de este sitio está en pausa: recibes los mensajes, pero no se envía nada.'),
                'no_address' => __('Este visitante no ha escrito por el chat de la web.'),
                default => self::denied($reason),
            };
        }
        if ($channel === Channel::Email) {
            return match ($reason) {
                PolicyDecision::EMAIL_NO_SENDER => __('Para responder correos, conecta el correo de tu negocio en Conexiones → Correo.'),
                PolicyDecision::EMAIL_CHAT_SERVICE_ONLY => __('Por aquí solo se le responde a quien ya te escribió un correo: no salen campañas ni promociones.'),
                PolicyDecision::CHANNEL_UNAVAILABLE => __('El correo de tu negocio está en pausa o desconectado, y por eso no sale nada. Revísalo en Conexiones.'),
                PolicyDecision::NO_ADDRESS => __('Este contacto no tiene un correo para escribirle.'),
                PolicyDecision::SUPPRESSED => __('A ese correo no se le puede escribir: un mensaje anterior volvió o la persona lo marcó como spam.'),
                PolicyDecision::UNSUBSCRIBED, PolicyDecision::EXCLUDED_REGISTRY => __('Este contacto pidió no recibir más mensajes.'),
                default => self::denied($reason),
            };
        }
        if ($channel !== null && $channel->isSocial()) {
            $name = $channel === Channel::Instagram ? 'Instagram' : 'Messenger';

            return match ($reason) {
                // Messenger e Instagram (0.69.9): una persona del equipo responde hasta 7 días con HUMAN_AGENT.
                'outside_24h_window' => __('Pasaron más de 24 horas desde el último mensaje del cliente: en :channel solo una persona del equipo puede responder, hasta 7 días después.', ['channel' => $name]),
                'outside_human_agent_window' => __('Pasaron más de 7 días desde el último mensaje del cliente: en :channel ya no se le puede escribir hasta que vuelva a hacerlo.', ['channel' => $name]),
                'channel_unavailable' => __('La cuenta de :channel está en pausa o desconectada, y por eso no sale nada. Revísala en Conexiones.', ['channel' => $name]),
                'no_address' => __('Este contacto no le ha escrito a esta cuenta de :channel.', ['channel' => $name]),
                'unsubscribed', 'suppressed', 'excluded_registry' => __('Este contacto pidió no recibir más mensajes.'),
                default => self::denied($reason),
            };
        }

        return match ($reason) {
            'channel_no_marketing' => __('Messenger e Instagram no permiten mensajes de marketing.'),
            'outside_24h_window' => __('Pasaron más de 24 horas desde el último mensaje del cliente: solo puedes enviar una plantilla aprobada.'),
            'no_consent' => __('El contacto no aceptó mensajes de marketing por WhatsApp: usa una plantilla de utilidad.'),
            'unsubscribed', 'suppressed', 'excluded_registry' => __('Este número pidió no recibir más mensajes.'),
            'channel_unavailable' => __('Este número está en pausa o desconectado, y por eso no sale nada. Revísalo en Conexiones.'),
            'quality_low' => __('La calidad del número está baja: Meta limita los envíos de marketing.'),
            'unofficial_marketing' => __('Este número no oficial no puede enviar marketing.'),
            'no_address' => __('El contacto no tiene un número válido.'),
            'template_error' => __('La plantilla no se pudo armar: revisa sus variables.'),
            'template_other_number' => __('Esa plantilla no está aprobada en el número de este chat: elige otra.'),
            // 0.84.0 (C22): antes estos llegaban con el código entre paréntesis.
            'billing_suspended' => __('Los mensajes comerciales están en pausa por un pago pendiente de la cuenta. Se arregla en Plan y facturación.'),
            'workspace_closed' => __('Este negocio está cerrado: ya no envía mensajes.'),
            'not_customer' => __('Marcaste a esta persona como familia, equipo o proveedor, y no recibe promociones. Usa una plantilla de utilidad o cambia «¿Quién es?» en su perfil.'),
            'open_complaint' => __('Esta persona tiene una queja sin resolver y no recibe promociones. Resuélvela en el chat o usa una plantilla de utilidad.'),
            'open_case' => __('Esta persona tiene un reclamo abierto y no recibe promociones hasta que se resuelva. Responde su caso o usa una plantilla de utilidad.'),
            'plan_no_platform_email' => __('Tu plan no incluye el envío de correos por la plataforma: conecta el correo de tu negocio en Conexiones.'),
            'no_account' => __('Este chat no tiene un canal conectado: conéctalo en Conexiones.'),
            // 0.87.0: solo le pasa a la IA y a las automatizaciones; una persona siempre puede intentarlo.
            'other_assistant' => __('Otro asistente está atendiendo este chat. Tu agente y tus automatizaciones no lo contestan.'),
            'duplicate' => __('Este mensaje ya se está enviando: espera un momento antes de repetirlo.'),
            'channel_reconnecting', 'channel_problem', 'channel_restricted', 'template_problem' => NotYet::why($reason),
            default => self::otherReason($reason),
        };
    }

    /** Un motivo sin frase propia: su etiqueta de siempre o, si es nuevo, una frase general. Nunca el código (0.84.0, C22). */
    private static function otherReason(string $reason): string
    {
        $label = PolicyDecision::label($reason);

        return $label !== $reason ? $label.'.' : __('No se pudo enviar el mensaje. Inténtalo de nuevo y, si sigue igual, revisa el canal en Conexiones.');
    }
}
