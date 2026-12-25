<?php

declare(strict_types=1);

namespace App\Domain\Messaging\WebChat;

use App\Domain\Commerce\Support\ProductPage;
use App\Domain\Contacts\Actions\CaptureContact;
use App\Domain\Contacts\Data\CaptureInput;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactIdentity;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Inbox\Support\ChatRating;
use App\Domain\Intelligence\Ai\Agent\Jobs\AnswerAfterCheck;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Messaging\Channels\Data\InboundMessage;
use App\Domain\Messaging\Inbound\InboundHandler;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\WebChat\Verify\ChatChecks;
use App\Domain\Messaging\WebChat\Verify\ChatIdentity;
use App\Domain\Messaging\WebChat\Verify\ChatPass;
use App\Domain\Messaging\WebChat\Verify\CheckPerson;
use App\Domain\Messaging\WebChat\Verify\CheckRules;
use App\Domain\Messaging\WebChat\Verify\TypedCheck;
use App\Domain\Onsite\Models\OnsiteWidget;
use App\Domain\Recommendations\Support\VisitorResolver;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use App\Support\Phone\Phone;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\RedisKey;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * El chat de la web visto desde el navegador (docs/diseno/chat-web.md §3.2 y §4): enviar un mensaje, consultar los
 * nuevos y dejar el WhatsApp o el correo. Corre dentro del espacio de trabajo del sitio. Lo que sale hacia el navegador
 * son solo los mensajes del visitante y los que se le enviaron: nunca notas, eventos del sistema, instrucciones para la
 * IA ni borradores (esos no son mensajes de la conversación).
 */
final class WebChat
{
    public const TEXT_MAX = 1000;

    public const PAGE_SIZE = 50;

    /** Mensajes del visitante por conversación en 24 h. */
    public const DAILY_MAX = 300;

    public const POLL_WAITING = 2000;

    public const POLL_OPEN = 8000;

    public const POLL_CLOSED = 30000;

    /** Con la conexión abierta (0.72.0): solo para seguir «en línea»; lo nuevo llega por el aviso. */
    public const POLL_LIVE = 60000;

    /** Con la conexión abierta y «escribiendo…»: por si la respuesta no llega a salir. */
    public const POLL_LIVE_TYPING = 5000;

    /** Con la conexión abierta y el visitante esperando respuesta: por si el aviso se pierde. */
    public const POLL_LIVE_WAITING = 15000;

    public function __construct(
        private readonly InboundHandler $inbound,
        private readonly VisitorResolver $visitors,
        private readonly CaptureContact $capture,
        private readonly TypedCheck $typed,
    ) {}

    /**
     * POST /p/{clave}/chat/messages (§4.2).
     *
     * Los topes (0.67.0, B2, `WebChatGuard`): con `$network` (la red de la petición, `ClientIp::key`), una conversación
     * nueva cuenta por red y sitio; un mensaje de una conversación que ya existe, por conversación. Si el sitio recibe más
     * chats nuevos de lo normal, o se pasó el tope diario de respuestas de la IA del chat, el mensaje entra sin la IA
     * (`no_ai`) y, en el primer caso, sin avisos push al equipo (`quiet`). Un 429 trae `retry_after`.
     *
     * Con «Comprobar quién es» prendido (0.90.0, `Verify\ChatPass`): un chat que ya es de alguien solo lo abre el navegador que lo
     * comprobó, y si escribió su código o su correo en el mensaje se usa ahí mismo, sin que la IA lo reciba (`Verify\TypedCheck`). El
     * chat que manda `v: 5` muestra la tarjeta: la respuesta trae `check`.
     *
     * @param  array<string, mixed>  $body
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function send(Workspace $workspace, Site $site, array $body, ?string $country, ?string $network = null): array
    {
        $aid = VisitorResolver::cleanAnonymousId($body['aid'] ?? null);
        $clientId = is_string($body['client_id'] ?? null) && preg_match('/^[A-Za-z0-9_-]{8,64}$/', $body['client_id']) === 1 ? $body['client_id'] : null;
        $text = is_string($body['text'] ?? null) ? trim($body['text']) : '';
        if ($clientId === null || $text === '' || mb_strlen($text) > self::TEXT_MAX) {
            return [422, ['error' => 'invalid_request', 'message' => $text === '' || $clientId === null
                ? __('Escribe un mensaje.') : __('El mensaje es muy largo: máximo :max caracteres.', ['max' => self::TEXT_MAX])]];
        }
        $widget = self::widget($site, $body['widget_id'] ?? null);
        if ($widget === null) {
            return [404, ['error' => 'unknown_widget']];
        }
        $account = WebChatAccounts::forSite($site);
        $card = is_int($body['v'] ?? null) && $body['v'] >= 5; // su chat sabe mostrar la tarjeta para comprobar quién es (0.90.0)

        // El mismo client_id devuelve el mismo mensaje (reintento del navegador), solo a quien lo escribió.
        $existing = Message::query()->where('channel_account_id', $account->id)->where('provider_message_id', 'web:'.$clientId)->where('direction', 'in')->first();
        $token = $pass = $again = null;
        if (($body['chat_token'] ?? null) !== null) {
            $token = ChatToken::verify($site, $body['chat_token']);
            $again = ChatPass::again($site, $account, $token, $clientId);
            $pass = $again ?? ChatPass::open($site, $account, $token);
            if ($pass === null || ($pass->locked && ! $card)) {
                return [401, ['error' => 'chat_expired']];
            }
        }
        if ($existing !== null) {
            $mine = $pass !== null ? $existing->conversation_id === $pass->chat->id
                : ($aid !== null && (($existing->payload ?? [])['aid'] ?? null) === $aid);
            $conversation = $mine ? Conversation::query()->find($existing->conversation_id) : null;
            if ($conversation === null) {
                return [409, ['error' => 'client_id_conflict']];
            }
            if ($existing->status === InboundHandler::RECEIVING) {
                $this->inbound->resume($account, $existing); // se guardó y se cortó antes de quedar en la bandeja (0.84.0)
                $conversation->refresh();
            }

            return [201, $this->sent($workspace, $site, $conversation, $existing, $clientId, $aid, $pass, $card)];
        }

        // Con «Comprobar quién es» (0.90.0) la sesión de la tienda no abre el chat de nadie: solo le cuenta al equipo con qué cuenta entró.
        $session = is_string($body['user_token'] ?? null) ? $body['user_token'] : null;
        $holder = $session !== null && ChatIdentity::required($workspace->id, $site->id) ? CheckPerson::live($this->visitors->fromToken($site, $session)) : null;
        $contact = $this->contact($workspace, $site, $account, $holder === null ? $session : null, $pass?->chat, $aid, $country);
        $conversation = Conversation::query()->where('channel_account_id', $account->id)->where('contact_id', $contact->id)->first();
        if ($conversation !== null && Message::query()->where('conversation_id', $conversation->id)->where('direction', 'in')
            ->where('created_at', '>=', now()->subDay())->count() >= self::DAILY_MAX) {
            return [429, ['error' => 'rate_limited', 'retry_after' => 3600]];
        }
        $wait = $conversation !== null ? WebChatGuard::conversation($conversation->id) : ($network !== null ? WebChatGuard::newConversation($network, $site, $body['human'] ?? null) : null);
        if ($wait !== null) {
            // `verify` (0.84.0): muchas personas comparten la red; el navegador le pide un toque y lo manda de vuelta en `human`.
            return [429, ['error' => 'rate_limited', 'message' => __('Demasiados intentos. Espera un momento e inténtalo de nuevo.'), 'retry_after' => $wait,
                'verify' => $conversation === null && $network !== null ? WebChatGuard::challenge($network, $site) : null]];
        }
        $page = self::page($body['page'] ?? null);
        $in = fn (Contact|string $from, string $said): InboundMessage => new InboundMessage(
            from: $aid ?? ($from instanceof Contact ? $from->id : $from),
            providerMessageId: 'web:'.$clientId,
            type: 'text',
            at: CarbonImmutable::now(),
            text: $said,
        );
        $typed = null;
        if ($again !== null) {
            $text = TypedCheck::masked($text); // repite el envío con el que lo comprobó, que no alcanzó a guardarse
        } elseif ($pass !== null) {
            $typed = $this->typed->read($workspace, $pass, $text, $card, $network,
                fn (Conversation $chat, string $shown): Message => $this->inbound->handleCheck($account, $chat, $in((string) $chat->contact_id, $shown), $aid, $page, $widget->publicId(), $card));
        }
        $proved = $typed !== null && $typed['pass'] !== $pass;
        if ($typed !== null) {
            if ($proved) {
                $typed['pass']->remember($site, $token, $clientId);
            }
            [$pass, $text] = [$typed['pass'], $typed['text']];
        }
        if ($pass?->locked === true) {
            // Su comprobación venció: no lee ni escribe hasta que la haga otra vez. El navegador guarda lo que escribió.
            return [401, ['error' => 'chat_expired', 'check' => $this->checkState($workspace, $pass, $typed['error'] ?? null)]];
        }
        if ($typed !== null && $pass !== null) {
            if ($typed['message'] !== null) {
                WebChatPresence::seen($workspace->id, $pass->chat->id, $page['url'] ?? null, $page['title'] ?? null, $page['type'] ?? null, $page['product_id'] ?? null, key: $page['key'] ?? null);

                return [201, $this->sent($workspace, $site, $pass->chat, $typed['message'], $clientId, $aid, $pass, $card, $typed['error'])];
            }
            $contact = Contact::query()->findOrFail($pass->chat->contact_id); // con el código, el chat pudo pasar a ser de otra persona
        }
        if (ChatIdentity::asked($widget)) {
            CheckRules::rememberNetwork($account, $contact, $network); // antes de que la IA conteste (0.90.0)
        }
        $quiet = $conversation === null && WebChatGuard::siteFlooded($site);
        $flags = array_filter(['quiet' => $quiet, 'no_ai' => $quiet || ! WebChatGuard::aiTurn($site, $account->id, $contact->id), 'card' => $card]);
        $message = $this->inbound->handleWeb($account, $contact, $in($contact, $text), $aid, $page, $widget->publicId(), $flags);
        $conversation = Conversation::query()->findOrFail($message->conversation_id);
        WebChatPresence::seen($workspace->id, $conversation->id, $page['url'] ?? null, $page['title'] ?? null, $page['type'] ?? null, $page['product_id'] ?? null, key: $page['key'] ?? null);
        if ($aid !== null && ! WebChatPresence::sourceKnown($workspace->id, $conversation->id)) {
            ResolveWebChatSource::dispatch($workspace->id, $conversation->id, $aid);
        }
        if ($holder !== null) {
            ChatChecks::account($conversation, $holder);
        }
        if ($proved && $pass?->check !== null) {
            AnswerAfterCheck::dispatch($workspace->id, $pass->check->id); // el código venía con algo más: por si su turno no le contesta
        }

        return [201, $this->sent($workspace, $site, $conversation, $message, $clientId, $aid, $pass, $card, $typed['error'] ?? null)];
    }

    /**
     * GET /p/{clave}/chat/messages (§4.3). `null` si el token no sirve (401). Con `$rich` (el chat de la 0.26.0 pide
     * `v=2`, §7.3) las opciones van aparte del texto y los enlaces traen sus tarjetas; sin él (el chat de los plugins
     * 0.1.6 y 0.1.7) el texto va completo, con la lista numerada, como siempre. Con `$media` (el chat del plugin 0.1.11
     * pide `v=3`, 0.32.0) la foto o el PDF que mandó el negocio va en `media` con un enlace firmado; sin él, el enlace va
     * en el texto. `$live`: el navegador tiene la conexión abierta (0.72.0, §9).
     *
     * Quien comprobó quién es (0.90.0) ve su chat desde donde le toca (`ChatPass::from`). Si su comprobación venció no ve ningún
     * mensaje: solo que tiene que hacerla otra vez.
     *
     * @param  array{url: string, title: string|null, type: string|null, product_id: string|null, key: string|null}|null  $page
     * @return array<string, mixed>
     */
    public function poll(Workspace $workspace, Site $site, ChatPass $pass, ?string $after, bool $seen, ?array $page, bool $rich = true, bool $media = false, bool $live = false): array
    {
        $conversation = $pass->chat;
        if ($pass->locked) {
            return ['messages' => [], 'cursor' => $after, 'typing' => false, 'status' => 'open', 'agent' => ['name' => self::agentName($workspace), 'kind' => 'ai'],
                'poll_ms' => self::POLL_CLOSED, 'rated' => false, 'known' => true];
        }
        $afterId = is_string($after) ? PrefixedId::decode(Message::ID_PREFIX, $after) : null;
        $from = $pass->from();
        $visible = fn ($q) => $q->where('direction', 'in')->orWhere(fn ($o) => $o->where('direction', 'out')->whereIn('status', ['sent', 'delivered', 'read']));
        $base = Message::query()->where('conversation_id', $conversation->id)->when($from !== null, fn ($q) => $q->where('id', '>=', $from))->where($visible);
        $messages = $afterId === null
            ? (clone $base)->orderByDesc('id')->limit(self::PAGE_SIZE)->get()->reverse()->values()
            // Lo posterior al cursor y lo que salió antes pero todavía no llegó (se envió después de que el navegador consultó).
            : (clone $base)->where(fn ($q) => $q->where('id', '>', $afterId)->orWhere(fn ($o) => $o->where('direction', 'out')->where('status', 'sent')))
                ->orderBy('id')->limit(self::PAGE_SIZE)->get();

        $this->markDelivered($conversation, $messages, $seen, $from);
        WebChatPresence::seen($workspace->id, $conversation->id, $page['url'] ?? null, $page['title'] ?? null, $page['type'] ?? null, $page['product_id'] ?? null, $live, $page['key'] ?? null);

        $agent = self::agent($workspace, $conversation);
        $typing = WebChatPresence::isTyping($workspace->id, $conversation->id);
        $last = Message::query()->where('conversation_id', $conversation->id)->where($visible)->orderByDesc('id')->first(['id', 'direction']);
        $pending = $last !== null && $last->direction === 'in' && $conversation->status !== 'closed';
        $maxId = $messages->max('id');

        return [
            'messages' => $this->present($conversation, $messages, $agent, $rich, $media),
            'cursor' => is_string($maxId) && ($afterId === null || strcmp($maxId, $afterId) > 0) ? PrefixedId::encode(Message::ID_PREFIX, $maxId) : $after,
            'typing' => $typing,
            'status' => $conversation->status === 'closed' ? 'closed' : 'open',
            'agent' => $agent,
            'poll_ms' => self::pace($typing, $pending, $seen, $live),
            // 0.26.0 (§7.4): si ya calificó este cierre y si ya dejó cómo seguir la conversación (no se le vuelve a pedir).
            'rated' => $conversation->status === 'closed' && self::rated($conversation),
            'known' => self::known($conversation),
        ];
    }

    /**
     * La misma respuesta de la consulta anterior (`WebChatPulse`): solo cambia «escribiendo…», que se apaga solo a los
     * 20 s o cuando sale la respuesta.
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    public function again(array $body, string $workspaceId, string $conversationId, bool $seen, bool $live, string $host): array
    {
        if (($body['typing'] ?? false) === true && ! WebChatPresence::isTyping($workspaceId, $conversationId)) {
            $body['typing'] = false;
            $body['poll_ms'] = self::pace(false, true, $seen, $live);
        }
        if (is_string($body['live'] ?? null)) {
            $body['live'] = WebChatLive::link(PrefixedId::encode(Conversation::ID_PREFIX, $conversationId), $host);
        }

        return $body;
    }

    /** Cada cuánto vuelve a consultar el navegador, en milisegundos. */
    public static function pace(bool $typing, bool $pending, bool $seen, bool $live): int
    {
        return match (true) {
            $live => $typing ? self::POLL_LIVE_TYPING : ($pending ? self::POLL_LIVE_WAITING : self::POLL_LIVE),
            $typing || $pending => self::POLL_WAITING,
            default => $seen ? self::POLL_OPEN : self::POLL_CLOSED,
        };
    }

    /**
     * POST /p/{clave}/chat/rating (0.26.0, §7.4): «¿Cómo te atendimos?» de 1 a 5 al cerrar el chat. Una por cierre: la
     * segunda del mismo cierre cambia la primera. Queda como evento de la conversación (la bandeja lo muestra) y cuenta en
     * los resultados del chat; no reabre la conversación ni despierta a la IA.
     *
     * @param  array<string, mixed>  $body
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function rate(Workspace $workspace, Conversation $conversation, array $body): array
    {
        $score = $body['score'] ?? null;
        if (! is_int($score) || $score < 1 || $score > 5) {
            return [422, ['ok' => false, 'error' => 'invalid_request', 'message' => __('Elige una calificación de 1 a 5.')]];
        }
        if ($conversation->status !== 'closed') {
            return [409, ['ok' => false, 'error' => 'not_closed']];
        }
        $previous = self::ratingEvent($conversation);
        // A quién se atribuye (0.47.0, `ChatRating::attribution`): la persona que atendió o la IA, para las métricas.
        $data = ['score' => $score] + ChatRating::attribution($conversation, ChatRating::closer($conversation)) + ['via' => 'web'];
        if ($previous !== null) {
            $previous->forceFill(['data' => $data])->save();
        } else {
            ConversationEvent::record($workspace->id, $conversation->id, 'visitor_rating', 'contact', $data);
        }
        WebChatPulse::touch($workspace->id, $conversation->id);
        event(new InboxUpdated($workspace->id, $conversation->publicId(), 'rating', $conversation->assignee_id));

        return [200, ['ok' => true]];
    }

    /** ¿Ya calificó desde el último cierre, o no hay que preguntarle porque se cerró junto con otros (0.88.0)? */
    private static function rated(Conversation $conversation): bool
    {
        return self::ratingEvent($conversation) !== null || ChatRating::unasked($conversation);
    }

    private static function ratingEvent(Conversation $conversation): ?ConversationEvent
    {
        $closedAt = $conversation->resolved_at;

        return ConversationEvent::query()->where('conversation_id', $conversation->id)->where('kind', 'visitor_rating')
            ->when($closedAt !== null, fn ($q) => $q->where('created_at', '>=', $closedAt))->latest('id')->first();
    }

    /**
     * ¿Ya dejó cómo seguir la conversación? El contacto tiene correo o teléfono, o lo escribió en este chat (aunque el dato
     * quedara en otro contacto, §4.4). Entonces no se le vuelve a ofrecer.
     */
    private static function known(Conversation $conversation): bool
    {
        return Contact::query()->whereKey($conversation->contact_id)->where(fn ($q) => $q->whereNotNull('email_bidx')->orWhereNotNull('phone_bidx'))->exists()
            || ConversationEvent::query()->where('conversation_id', $conversation->id)->where('kind', 'contact_details')->exists();
    }

    /**
     * POST /p/{clave}/chat/contact (§4.4): el dato se une al contacto de la conversación si nadie más lo tiene; si ya es
     * de otro contacto, el dato y los consentimientos quedan en ese contacto y la conversación no se fusiona (el agente
     * vería datos de otra persona con solo escribir su correo). La fusión la hace el equipo desde el perfil.
     *
     * @param  array<string, mixed>  $body
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function contactDetails(Workspace $workspace, Site $site, Conversation $conversation, array $body, ?string $ip, ?string $userAgent): array
    {
        $name = is_string($body['name'] ?? null) ? mb_substr(trim(strip_tags($body['name'])), 0, 80) : '';
        $emailRaw = is_string($body['email'] ?? null) ? trim($body['email']) : '';
        $phoneRaw = is_string($body['phone'] ?? null) ? trim($body['phone']) : '';
        if ($name === '' && $emailRaw === '' && $phoneRaw === '') {
            return [422, ['ok' => false, 'error' => 'invalid_request', 'message' => __('Escribe tu WhatsApp o tu correo.')]];
        }
        $email = $emailRaw !== '' && filter_var($emailRaw, FILTER_VALIDATE_EMAIL) !== false && mb_strlen($emailRaw) <= 190 ? mb_strtolower($emailRaw) : null;
        if ($emailRaw !== '' && $email === null) {
            return [422, ['ok' => false, 'error' => 'invalid_request', 'message' => __('Escribe un correo válido.')]];
        }
        $country = strtoupper((string) $workspace->setting('default_phone_country', $workspace->country ?: 'CO'));
        $phone = $phoneRaw !== '' ? Phone::toE164($phoneRaw, $country) : null;
        if ($phoneRaw !== '' && $phone === null) {
            return [422, ['ok' => false, 'error' => 'invalid_request', 'message' => __('Escribe un número de WhatsApp válido, con el indicativo si no es de :country.', ['country' => $country])]];
        }
        $contact = Contact::query()->findOrFail($conversation->contact_id);
        [$first, $last] = self::splitName($name);
        $named = $first !== null && trim((string) $contact->first_name) === '';
        if ($named) {
            $contact->forceFill(['first_name' => $first, 'last_name' => $last])->save();
        }
        if ($email !== null || $phone !== null) {
            $joins = $this->claimIdentities($workspace, $site, $contact, $email, $phone);
            $consents = [];
            foreach ((array) ($body['consents'] ?? []) as $channel => $checked) {
                if (in_array($channel, ['email', 'whatsapp'], true)) {
                    $consents[(string) $channel] = $checked === true;
                }
            }
            $widget = self::widgetOf($conversation);
            try {
                $this->capture->handle($workspace, $site, new CaptureInput(
                    source: 'web_chat:'.($widget ?? $conversation->publicId()),
                    email: $email,
                    phone: $phone,
                    firstName: $first,
                    lastName: $last,
                    // Solo con el dato unido a este contacto: si no, el navegador seguiría siendo de este visitante.
                    anonymousId: $joins ? VisitorResolver::cleanAnonymousId($body['aid'] ?? null) : null,
                    consents: $consents,
                    pageUrl: WebChatPresence::lastSeen($workspace->id, $conversation->id)['page']['url'] ?? null,
                    ip: $ip,
                    userAgent: $userAgent,
                ));
            } catch (InvalidArgumentException $e) {
                return [422, ['ok' => false, 'error' => 'invalid_request', 'message' => $e->getMessage()]];
            }
        }
        ConversationEvent::record($workspace->id, $conversation->id, 'contact_details', 'system', array_filter(['email' => $email !== null, 'phone' => $phone !== null, 'name' => $first !== null, 'named' => $named]));
        WebChatPulse::touch($workspace->id, $conversation->id);
        event(new InboxUpdated($workspace->id, $conversation->publicId(), 'contact', $conversation->assignee_id));

        return [200, ['ok' => true]];
    }

    /** La conversación del token en la cuenta del sitio (null: borrada o de otro sitio). */
    public static function conversation(ChannelAccount $account, string $publicId): ?Conversation
    {
        $id = PrefixedId::decode(Conversation::ID_PREFIX, $publicId);

        return $id === null ? null : Conversation::query()->whereKey($id)->where('channel_account_id', $account->id)->first();
    }

    /**
     * La página que manda el navegador: URL http(s) sin consulta ni fragmento (pueden llevar datos personales). De lo que se quita queda la huella
     * (`key`, 0.95.0): con ella se sabe qué producto es en una web que lo pone en la consulta (`producto.php?id=88`).
     *
     * @return array{url: string, title: string|null, type: string|null, product_id: string|null, key: string|null}|null
     */
    public static function page(mixed $page): ?array
    {
        if (! is_array($page) || ! is_string($page['url'] ?? null)) {
            return null;
        }
        $parts = parse_url(trim($page['url']));
        if (! is_array($parts) || ! in_array($parts['scheme'] ?? '', ['http', 'https'], true) || ! is_string($parts['host'] ?? null)) {
            return null;
        }
        $url = $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '').($parts['path'] ?? '/');
        $clean = fn (mixed $v, int $max): ?string => is_string($v) && trim($v) !== '' ? mb_substr(trim((string) preg_replace('/\s+/u', ' ', strip_tags($v))), 0, $max) : null;
        $type = $clean($page['type'] ?? null, 24);
        $product = is_scalar($page['product_id'] ?? null) && preg_match('/^[A-Za-z0-9_.:-]{1,64}$/', (string) $page['product_id']) === 1 ? (string) $page['product_id'] : null;

        return ['url' => mb_substr($url, 0, 500), 'title' => $clean($page['title'] ?? null, 200), 'type' => $type !== null && preg_match('/^[a-z_]+$/', $type) === 1 ? $type : null, 'product_id' => $product,
            'key' => ProductPage::key(trim($page['url']))];
    }

    /**
     * Quién atiende ahora: la IA con el nombre del agente, o la persona que tomó el chat (su nombre de pila). Sin la IA
     * y sin nadie asignado, el negocio.
     *
     * @return array{name: string, kind: string}
     */
    public static function agent(Workspace $workspace, Conversation $conversation): array
    {
        $settings = AgentSettings::current($workspace->id);
        // Un traspaso por una falla de la IA (0.24.1) la deja respondiendo (`ai_mode` sigue en auto) hasta que alguien escriba.
        $aiActive = $settings->enabled && $conversation->ai_mode === 'auto' && in_array($conversation->ai_hold, [null, 'handoff'], true);
        if (! $aiActive && $conversation->assignee_id !== null) {
            $name = self::firstName((string) User::query()->whereKey($conversation->assignee_id)->value('name'));
            if ($name !== '') {
                return ['name' => $name, 'kind' => 'person'];
            }
        }

        return ['name' => self::agentName($workspace), 'kind' => $aiActive ? 'ai' : 'person'];
    }

    /** El nombre con el que se presenta el agente, o el del negocio. */
    public static function agentName(Workspace $workspace): string
    {
        $persona = trim((string) AgentSettings::current($workspace->id)->getAttribute('persona_name'));

        return mb_substr($persona !== '' ? $persona : (string) $workspace->name, 0, 60);
    }

    /** @param  mixed  $publicId  `wg_…`: un `web_chat` activo del sitio, o null */
    private static function widget(Site $site, mixed $publicId): ?OnsiteWidget
    {
        $id = is_string($publicId) ? PrefixedId::decode(OnsiteWidget::ID_PREFIX, $publicId) : null;
        $widget = $id === null ? null : OnsiteWidget::query()->find($id);

        return $widget !== null && $widget->kind === 'web_chat' && $widget->isLive() && ($widget->site_id === null || $widget->site_id === $site->id) ? $widget : null;
    }

    /** El widget del último mensaje del visitante (origen del consentimiento). */
    private static function widgetOf(Conversation $conversation): ?string
    {
        $last = Message::query()->where('conversation_id', $conversation->id)->where('direction', 'in')->orderByDesc('id')->first();
        $widget = $last !== null ? (($last->payload ?? [])['widget'] ?? null) : null;

        return is_string($widget) ? $widget : null;
    }

    /**
     * El contacto del mensaje (§3.2), en orden: la sesión del sitio (`user_token`; con «Comprobar quién es» no cuenta), la
     * conversación del `chat_token`, el navegador conocido o un visitante nuevo con la identidad de su navegador.
     *
     * El navegador sin `chat_token` ni `user_token` es una pista débil (0.67.0, auditoría B1): cualquiera puede mandar el
     * `aid` de otro o unir su navegador a una persona con su correo. Solo se retoma un visitante anónimo que todavía no
     * tiene chat aquí (`resumable`); si el navegador es de una persona con correo, teléfono o cuenta, o ya tiene una
     * conversación, el chat empieza con un visitante nuevo: nunca abre la conversación ni le da a la IA los datos de otro.
     * El equipo los une desde el perfil si son la misma persona.
     */
    private function contact(Workspace $workspace, Site $site, ChannelAccount $account, mixed $userToken, ?Conversation $tokenConversation, ?string $aid, ?string $country): Contact
    {
        $id = is_string($userToken) ? $this->visitors->fromToken($site, $userToken) : null;
        $id ??= $tokenConversation?->contact_id;
        $contact = is_string($id) ? Contact::query()->find($id) : null;
        if ($contact !== null) {
            return $contact;
        }
        $known = $this->visitors->fromAnonymous($aid);
        $known = is_string($known) ? Contact::query()->find($known) : null;
        if ($known !== null && self::resumable($account, $known)) {
            return $known;
        }
        // El navegador ya es de otra persona: un visitante nuevo, sin quitarle el navegador.
        $claimAid = $known === null ? $aid : null;

        return Cache::lock('igr-webchat:visitor:'.$site->id.':'.($claimAid ?? Str::ulid()), 10)->block(5, function () use ($workspace, $site, $account, $claimAid, $country): Contact {
            $again = $this->visitors->fromAnonymous($claimAid);
            $known = is_string($again) ? Contact::query()->find($again) : null;
            if ($known !== null && self::resumable($account, $known)) {
                return $known;
            }
            $aid = $known === null ? $claimAid : null;
            $now = CarbonImmutable::now();

            return DB::transaction(function () use ($workspace, $site, $aid, $country, $now): Contact {
                $contact = new Contact(['workspace_id' => $workspace->id, 'lifecycle_stage' => 'lead', 'first_seen_at' => $now, 'last_seen_at' => $now]);
                $contact->forceFill(['country' => $country])->save();
                if ($aid !== null) {
                    ContactIdentity::query()->create([
                        'workspace_id' => $workspace->id, 'contact_id' => $contact->id, 'type' => 'anonymous_id', 'value' => $aid,
                        'site_id' => $site->id, 'first_seen_at' => $now, 'last_seen_at' => $now,
                    ]);
                    Cache::put(RedisKey::for($workspace->id, 'anon:'.$aid), $contact->id, now()->addDay());
                }

                return $contact;
            });
        });
    }

    /**
     * ¿Se puede retomar por el navegador, sin `chat_token`? Solo un visitante anónimo (sin correo, teléfono ni cuenta)
     * que no tiene una conversación en este chat.
     */
    private static function resumable(ChannelAccount $account, Contact $contact): bool
    {
        return ! CheckPerson::isSomeone($contact) && ! Conversation::query()->where('channel_account_id', $account->id)->where('contact_id', $contact->id)->exists();
    }

    /**
     * Une el correo y el teléfono al contacto de la conversación cuando nadie más los tiene (así `CaptureContact` los
     * resuelve a este contacto). Devuelve si quedaron unidos.
     */
    private function claimIdentities(Workspace $workspace, Site $site, Contact $contact, ?string $email, ?string $phone): bool
    {
        $emailBidx = $email !== null ? BlindIndex::email($workspace->id, $email) : null;
        $phoneBidx = $phone !== null ? BlindIndex::phone($workspace->id, $phone) : null;
        $wanted = array_filter(['email_hash' => $emailBidx, 'phone_hash' => $phoneBidx]);
        $owners = ContactIdentity::query()->whereIn('type', array_keys($wanted))->whereIn('value', array_values($wanted))->pluck('contact_id')->unique()->all();
        if (array_diff($owners, [$contact->id]) !== []) {
            return false;
        }
        // Si el contacto ya tiene otro correo u otro teléfono, el nuevo dato es de otra persona: no se mezcla.
        if (($emailBidx !== null && $contact->email_bidx !== null && $contact->email_bidx !== $emailBidx)
            || ($phoneBidx !== null && $contact->phone_bidx !== null && $contact->phone_bidx !== $phoneBidx)) {
            return false;
        }
        $now = CarbonImmutable::now();
        foreach ($wanted as $type => $value) {
            ContactIdentity::query()->firstOrCreate(['workspace_id' => $workspace->id, 'type' => $type, 'value' => $value],
                ['contact_id' => $contact->id, 'site_id' => $site->id, 'first_seen_at' => $now, 'last_seen_at' => $now]);
        }

        return true;
    }

    /**
     * `delivered` al llegar al navegador; `read` si lo recibió con el chat abierto y visible (`seen=1`): ahí también lo
     * anterior que seguía sin leer, si ese navegador lo puede ver (`$from`, 0.90.0).
     *
     * @param  Collection<int, Message>  $messages
     */
    private function markDelivered(Conversation $conversation, Collection $messages, bool $seen, ?string $from = null): void
    {
        $now = now();
        $outIds = $messages->filter(fn (Message $m) => $m->direction === 'out' && $m->status === 'sent')->pluck('id')->all();
        $changed = 0;
        if ($seen) {
            $unread = Message::query()->where('conversation_id', $conversation->id)->where('direction', 'out')->whereIn('status', ['sent', 'delivered'])->when($from !== null, fn ($q) => $q->where('id', '>=', $from))
                ->where(fn ($q) => $q->whereIn('id', $outIds)->orWhere('status', 'delivered'));
            (clone $unread)->whereNull('delivered_at')->update(['delivered_at' => $now]);
            $changed = $unread->update(['status' => 'read', 'read_at' => $now]);
        } elseif ($outIds !== []) {
            $changed = Message::query()->whereIn('id', $outIds)->where('status', 'sent')->update(['status' => 'delivered', 'delivered_at' => $now]);
        }
        foreach ($messages as $m) {
            if (in_array($m->id, $outIds, true)) {
                $m->status = $seen ? 'read' : 'delivered';
            }
        }
        if ($changed > 0) {
            event(new InboxUpdated($conversation->workspace_id, $conversation->publicId(), 'delivery', $conversation->assignee_id));
        }
    }

    /**
     * @param  Collection<int, Message>  $messages
     * @param  array{name: string, kind: string}  $agent
     * @return list<array{id: string, from: string, name: string|null, text: string, at: string|null}>
     */
    private function present(Conversation $conversation, Collection $messages, array $agent, bool $rich, bool $withMedia = false): array
    {
        $publicIds = $messages->filter(fn (Message $m) => $m->direction === 'out')->map(fn (Message $m) => $m->publicId())->values()->all();
        $authors = [];
        if ($publicIds !== []) {
            foreach (ConversationEvent::query()->where('conversation_id', $conversation->id)->where('kind', 'message')->orderBy('id')->get() as $e) {
                $authors[(string) ($e->data['message'] ?? '')] = $e->actor;
            }
        }
        $userIds = array_values(array_unique(array_filter($authors, fn ($a) => ! in_array($a, ['ai', 'system'], true) && strlen((string) $a) === 26)));
        $names = $userIds === [] ? [] : User::query()->whereIn('id', $userIds)->pluck('name', 'id')->map(fn ($n) => self::firstName((string) $n))->all();
        $agentName = $agent['kind'] === 'ai' ? $agent['name'] : null;
        $cards = $rich ? WebChatRich::cards((string) $conversation->workspace_id, $messages) : [];
        $files = WebChatMedia::files($messages);
        $out = [];
        foreach ($messages as $m) {
            $payload = (array) ($m->payload ?? []);
            $text = is_string($payload['text'] ?? null) ? $payload['text'] : '';
            // 0.32.0 (C9): la foto o el PDF del negocio. La foto de un producto que ya va en su tarjeta no se repite.
            $media = WebChatMedia::of($m, $files[$m->id] ?? null, $cards[$m->id] ?? []);
            if ($media !== null && ! $withMedia) {
                $text = WebChatMedia::asText($text, $media);
                $media = null;
            }
            if ($text === '' && $media === null) {
                continue;
            }
            $author = $authors[$m->publicId()] ?? null;
            $person = $m->direction === 'out' && is_string($author) && isset($names[$author]) && $names[$author] !== '';
            // 0.26.0 (§7.3): las opciones para tocar van aparte del texto, y los productos y el carrito como tarjetas.
            [$text, $options] = $rich && $m->direction === 'out' ? WebChatRich::options($payload, $text) : [$text, []];
            $out[] = array_filter([
                'id' => $m->publicId(),
                'from' => $m->direction === 'in' ? 'visitor' : ($person ? 'person' : 'agent'),
                'name' => $m->direction === 'in' ? null : ($person ? $names[(string) $author] : ($agentName ?? self::agentName(Workspace::query()->findOrFail($conversation->workspace_id)))),
                'text' => $text,
                'at' => ($m->sent_at ?? $m->created_at)?->toIso8601String(),
                'options' => $options !== [] ? $options : null,
                'cards' => $cards[$m->id] ?? null,
                'media' => $media,
            ], fn ($v, $k) => $v !== null || in_array($k, ['name', 'at'], true), ARRAY_FILTER_USE_BOTH);
        }

        return $out;
    }

    /**
     * @param  string|null  $error  lo que hay que decirle del código o del correo que escribió en el mensaje (0.90.0)
     * @return array<string, mixed> la respuesta del envío (§4.2)
     */
    private function sent(Workspace $workspace, Site $site, Conversation $conversation, Message $message, string $clientId, ?string $aid, ?ChatPass $pass, bool $card, ?string $error = null): array
    {
        return [
            'chat_token' => ChatToken::issue($site, $conversation->publicId(), $aid, check: $pass?->mark($conversation)),
            'message' => [
                'id' => $message->publicId(),
                'from' => 'visitor',
                'text' => (string) (($message->payload ?? [])['text'] ?? ''),
                'at' => $message->created_at?->toIso8601String(),
                'client_id' => $clientId,
            ],
            'cursor' => $message->publicId(),
        ] + ($card ? ['check' => $this->checkState($workspace, $pass?->mark($conversation) !== null ? $pass : ChatPass::visitor($conversation), $error)] : []);
    }

    /** @return array<string, mixed>|null lo que muestra la tarjeta para comprobar quién es (0.90.0), con lo que acaba de pasar */
    public function checkState(Workspace $workspace, ChatPass $pass, ?string $error = null): ?array
    {
        $state = ChatChecks::state($workspace, $pass);

        return $state === null || $error === null ? $state : $state + ['error' => $error];
    }

    /** @return array{0: string|null, 1: string|null} */
    private static function splitName(string $name): array
    {
        if ($name === '') {
            return [null, null];
        }
        $parts = preg_split('/\s+/u', $name, 2) ?: [$name];

        return [$parts[0], isset($parts[1]) && $parts[1] !== '' ? $parts[1] : null];
    }

    private static function firstName(string $name): string
    {
        return mb_substr(trim((string) (preg_split('/\s+/u', trim($name))[0] ?? '')), 0, 40);
    }
}
