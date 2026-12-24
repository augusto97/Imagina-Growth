<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Send;

use App\Domain\Consent\Policy\PolicyDecision;
use App\Domain\Consent\Policy\PolicyRequest;
use App\Domain\Consent\Policy\SendPolicy;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Actions\HeldSends;
use App\Domain\Inbox\Actions\SendInboxMessage;
use App\Domain\Inbox\Actions\StartConversation;
use App\Domain\Inbox\Http\InboxController;
use App\Domain\Inbox\Support\ChatAccess;
use App\Domain\Inbox\Support\ChatTaken;
use App\Domain\Inbox\Support\NotYet;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\WhatsAppSender;
use App\Domain\Messaging\WebChat\WebChatPresence;
use App\Domain\Notices\Support\PlatformMail;
use App\Domain\SalesQuotes\Exceptions\QuoteRefused;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\SalesQuotes\QuoteDesk;
use App\Domain\SalesQuotes\Support\QuoteFunnel;
use App\Domain\Templates\Support\NoticeTemplate;
use App\Domain\Workspaces\Contracts\Branding;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\WorkspaceLocale;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * **La que le manda al cliente la cotización que hizo el equipo, y se la recuerda** (0.92.0, docs/diseno/venta-en-el-chat.md §2.2 y §2.4).
 *
 * - `routes` dice **antes** por dónde sale, con las mismas reglas del envío (`SendPolicy`) y los permisos de quien la manda: su chat abierto, su
 *   WhatsApp, la plantilla aprobada si ya pasaron 24 horas, o su correo. Y qué falta para tener uno mejor.
 * - Quien la manda ve el camino y el texto. **Sale por ese o no sale**: si mientras tanto dejó de servir, vuelve con los de ahora.
 * - Queda mandada (con su número) en la misma transacción que deja el mensaje en la fila: si el mensaje no pasa, la cotización sigue como estaba.
 * - Repetir el mismo toque (`client_id`) no manda otro mensaje ni queda dos veces en la historia.
 *
 * Nunca es publicidad: es lo que la persona pidió. Corre con el espacio de trabajo activo.
 */
final class QuoteMessenger
{
    /** Cuántos chats de la persona se miran, del más reciente al más viejo. */
    private const CHATS = 5;

    public function __construct(
        private readonly CurrentWorkspace $current,
        private readonly QuoteDesk $desk,
        private readonly SendInboxMessage $inbox,
        private readonly StartConversation $start,
        private readonly MessageDispatcher $dispatcher,
        private readonly SendPolicy $policy,
        private readonly Branding $branding,
    ) {}

    /**
     * Si por cómo está no se puede mandar o recordar, dice por qué antes de buscar por dónde.
     *
     * @param  'send'|'remind'  $for
     *
     * @throws QuoteRefused
     */
    public static function check(SalesQuote $quote, string $for): void
    {
        $state = $quote->state();
        $refused = match (true) {
            $state === 'cancelled', $state === 'expired' => $state,
            $for === 'remind' && $state === 'draft' => 'draft',
            $for === 'remind' && ! $quote->waiting() => 'locked',
            default => null,
        };
        if ($refused !== null) {
            throw QuoteRefused::because($refused);
        }
    }

    /**
     * Los caminos que hoy sirven, del mejor al último, y lo que haría falta para otro mejor: `template` (no hay plantilla aprobada), `taken` (el chat lo
     * lleva otra persona del equipo), `social_closed` (Messenger o Instagram, más de 7 días sin escribir), `channel` (el número está en pausa o con un
     * problema), `whatsapp` y `email_account` (el negocio no lo tiene conectado), `blocked` (no recibe mensajes) o `address` (no dejó por dónde).
     *
     * @return array{0: list<QuoteRoute>, 1: list<string>}
     */
    public function routes(SalesQuote $quote, string $userId, bool $seesAll): array
    {
        $ws = $this->current->get();
        $contact = $quote->contact_id !== null ? Contact::query()->find($quote->contact_id) : null;
        if ($contact === null) {
            return [[], ['address']];
        }
        $missing = [];
        [$here, $away, $closed, $stuck] = $this->chats($ws, $quote, $contact, $userId, $seesAll, $missing);
        $ways = $here;
        if (! $stuck && ! array_any($here, fn (QuoteRoute $r): bool => $r->channel() === Channel::WhatsApp)) {
            $ways = [...$ways, ...$this->whatsApp($ws, $contact, $closed, $missing)];
        }
        $ways = [...$ways, ...$this->email($ws, $contact, $ways !== [], $missing), ...$away];

        return [$ways, $ways !== [] && $here !== [] ? [] : array_values(array_unique($missing))];
    }

    /**
     * La manda, o la recuerda, por ese camino.
     *
     * @param  'send'|'remind'  $for
     * @param  string  $way  `QuoteRoute::key`
     * @param  string|null  $text  lo que escribió; null: el propuesto. En la plantilla no cuenta
     * @return array{quote: SalesQuote, via: string, repeated: bool}
     *
     * @throws QuoteRefused|QuoteNotSent
     */
    public function send(SalesQuote $quote, string $for, string $way, ?string $text, string $clientId, string $userId, bool $seesAll): array
    {
        $lock = Cache::lock('igr:sales-quote-send:'.$quote->id, 60);
        try {
            $lock->block(20);
        } catch (LockTimeoutException) {
            throw new QuoteNotSent('not_sent', (string) __('La estamos mandando: espera unos segundos.'));
        }
        try {
            $before = $this->before($quote, $clientId);
            if ($before !== null) {
                return ['quote' => SalesQuote::query()->with('items')->findOrFail($quote->id), 'via' => $before, 'repeated' => true];
            }
            self::check($quote, $for);
            [$ways] = $this->routes($quote, $userId, $seesAll);
            $route = array_find($ways, fn (QuoteRoute $r): bool => $r->key() === $way);
            if ($route === null) {
                throw new QuoteNotSent('way', (string) ($ways === [] ? __('Ya no se le puede escribir por ahí. Copia el enlace y mándaselo por donde hablen.') : __('Ya no se le puede escribir por ahí. Mira por dónde sí.')));
            }
            if ($route->chat !== null) {
                HeldSends::flush($route->chat, $userId); // lo que escribió antes y todavía podía deshacer va primero
            }

            $sent = DB::transaction(fn (): array => $this->out($quote, $for, $route, $text, $clientId, $userId, $seesAll));
        } finally {
            $lock->release();
        }

        return ['quote' => $this->inFunnel($sent['quote'])] + $sent;
    }

    /** Copiaron su enlace para mandarlo por otro lado: la primera vez queda mandada, para que el enlace abra. */
    public function link(SalesQuote $quote, string $userId): SalesQuote
    {
        return $quote->sent_at !== null && $quote->status !== 'cancelled' ? $quote : $this->inFunnel($this->desk->sent($quote, 'link', $userId));
    }

    /** Ya salió: la persona queda en el embudo. Si eso falla, la cotización sigue mandada. */
    private function inFunnel(SalesQuote $quote): SalesQuote
    {
        rescue(fn () => QuoteFunnel::sent($this->current->get(), $quote));

        return $quote->refresh()->load('items');
    }

    /**
     * @param  'send'|'remind'  $for
     * @return array{quote: SalesQuote, via: string, repeated: bool}
     */
    private function out(SalesQuote $quote, string $for, QuoteRoute $route, ?string $text, string $clientId, string $userId, bool $seesAll): array
    {
        $ws = $this->current->get();
        $contact = Contact::query()->findOrFail($quote->contact_id);
        $text ??= WorkspaceLocale::run($ws, fn (): string => QuoteWords::message($ws, $quote, $contact, $for));
        $chat = $route->via === 'email' ? null : ($route->chat ?? $this->open($ws, $contact, $route->account, $userId, $seesAll));
        $channel = $route->channel()->value;
        $quote = $for === 'remind' ? $this->desk->reminded($quote, $channel, $userId) : $this->desk->sent($quote, $channel, $userId);
        if ($chat !== null && $quote->conversation_id !== $chat->id) {
            $quote->forceFill(['conversation_id' => $chat->id])->save(); // ahí se avisa y ahí le llega su copia
        }
        if ($chat === null) {
            $this->mail($ws, $quote, $contact, $route->account, $text, $clientId);

            return ['quote' => $quote, 'via' => 'email', 'repeated' => false];
        }
        try {
            $result = $this->inbox->handle($chat, ['type' => 'quote', 'quote_id' => $quote->publicId(), 'client_id' => $clientId, 'text' => $text]
                + ($route->template !== null ? ['template_id' => $route->template->publicId()] : []), $userId);
        } catch (InvalidArgumentException $e) {
            throw new QuoteNotSent('not_sent', $e->getMessage());
        }
        $this->must($ws, $result['status'], $result['reason'], $result['until'], $route->channel());

        return ['quote' => $quote, 'via' => $route->via, 'repeated' => false];
    }

    private function mail(Workspace $ws, SalesQuote $quote, Contact $contact, ChannelAccount $account, string $text, string $clientId): void
    {
        $result = $this->dispatcher->dispatch(new OutboundMessage(
            workspaceId: $ws->id, contactId: $contact->id, channel: Channel::Email, kind: MessageKind::Transactional, sourceType: 'system', sourceId: $quote->publicId(),
            context: WorkspaceLocale::run($ws, fn (): array => QuoteWords::mail($ws, $this->branding->for($ws)->primaryColor, $quote, $text)), idempotencyKey: self::mailKey($quote, $clientId),
            // El correo de la plataforma no es una cuenta guardada: lo encuentra quien envía.
            channelAccountId: $account->exists ? $account->id : null,
        ));
        $this->must($ws, $result->status, $result->reason, $result->until?->toIso8601String(), Channel::Email);
    }

    private function open(Workspace $ws, Contact $contact, ChannelAccount $account, string $userId, bool $seesAll): Conversation
    {
        try {
            return $this->start->handle($ws, $contact, null, null, $account, $userId, $seesAll)['conversation'];
        } catch (ChatTaken) {
            throw new QuoteNotSent('way', (string) __('Ese chat lo lleva otra persona de tu equipo. Mira por dónde sí se la puedes mandar.'));
        } catch (InvalidArgumentException $e) {
            throw new QuoteNotSent('not_sent', $e->getMessage());
        }
    }

    /** Si el mensaje no quedó en la fila, no se mandó nada: por qué, en palabras. */
    private function must(Workspace $ws, string $status, ?string $reason, ?string $until, Channel $channel): void
    {
        if ($status !== DispatchResult::QUEUED && $status !== DispatchResult::DUPLICATE) {
            throw new QuoteNotSent('not_sent', $status === DispatchResult::DEFERRED ? NotYet::message($ws, $reason, $until)
                : ($channel === Channel::Email && $reason === PolicyDecision::NO_ADDRESS ? (string) __('Ese correo no es válido. Corrígelo en su perfil.') : InboxController::denied((string) $reason, $channel)));
        }
    }

    /** Por dónde había salido ya con ese mismo toque: la respuesta se perdió por el camino. */
    private function before(SalesQuote $quote, string $clientId): ?string
    {
        $chats = Conversation::query()->where('contact_id', $quote->contact_id)->pluck('id')->all();
        $keys = [self::mailKey($quote, $clientId), ...array_map(fn ($id): string => 'inbox:'.$id.':'.$clientId, $chats)];
        $message = Message::query()->whereIn('idempotency_key', $keys)->first(['id', 'channel', 'template_id']);

        return match (true) {
            $message === null => null,
            $message->channel === Channel::Email => 'email',
            $message->template_id !== null => 'template',
            default => 'chat',
        };
    }

    private static function mailKey(SalesQuote $quote, string $clientId): string
    {
        return 'quote:'.$quote->id.':'.$clientId;
    }

    /**
     * Los chats de la persona que quien la manda puede abrir, el de la cotización primero: a los que hoy se les puede escribir, los de la web de quien ya no
     * está en la página y los de WhatsApp a los que ya solo se les puede mandar una plantilla. Y si por WhatsApp no hay cómo, ni con plantilla: lo lleva
     * otra persona del equipo, no recibe mensajes o el número tiene un problema.
     *
     * @param  list<string>  $missing
     * @return array{0: list<QuoteRoute>, 1: list<QuoteRoute>, 2: list<QuoteRoute>, 3: bool}
     */
    private function chats(Workspace $ws, SalesQuote $quote, Contact $contact, string $userId, bool $seesAll, array &$missing): array
    {
        [$here, $away, $closed, $stuck] = [[], [], [], false];
        $all = Conversation::query()->where('contact_id', $contact->id);
        $chats = ChatAccess::scope(clone $all, $userId, $seesAll)->orderByRaw('id = ? DESC', [$quote->conversation_id ?? ''])->orderByDesc('last_message_at')->limit(self::CHATS)->get();
        if ($chats->isEmpty() && $all->exists()) {
            $missing[] = 'taken'; // no se le escribe por el lado
            $stuck = true;
        }
        $accounts = ChannelAccount::query()->whereIn('id', $chats->pluck('channel_account_id')->all())->get()->keyBy('id');
        foreach ($chats as $chat) {
            $account = $accounts->get($chat->channel_account_id);
            if ($account === null || ! $account->channel->isConversational()) {
                continue;
            }
            $route = new QuoteRoute('chat', $account, $chat);
            $can = $this->policy->check(new PolicyRequest($ws, $contact, $account->channel, MessageKind::Service, 'inbox', $account, CarbonImmutable::now(), humanAgent: true));
            if ($can->allowed()) {
                $account->channel === Channel::Web && ! WebChatPresence::visitor($ws->id, $chat->id)['online'] ? $away[] = $route : $here[] = $route;
            } elseif ($account->channel === Channel::WhatsApp && $can->reason === PolicyDecision::OUTSIDE_24H_WINDOW) {
                $closed[] = $route;
            } else {
                $missing[] = self::why($can);
                $stuck = $stuck || $account->channel === Channel::WhatsApp;
            }
        }

        return [$here, $away, $closed, $stuck];
    }

    /**
     * Su WhatsApp sin una conversación abierta: por un número no oficial, el texto; por uno oficial, la plantilla que Meta aprobó, en el chat que ya tenía o en
     * uno nuevo.
     *
     * @param  list<QuoteRoute>  $closed  los chats de WhatsApp a los que ya no se les puede escribir libre
     * @param  list<string>  $missing
     * @return list<QuoteRoute>
     */
    private function whatsApp(Workspace $ws, Contact $contact, array $closed, array &$missing): array
    {
        if ($contact->phone === null || trim((string) $contact->phone) === '') {
            return [];
        }
        $main = ChannelAccount::defaultFor(Channel::WhatsApp);
        if ($main === null) {
            $missing[] = 'whatsapp';

            return [];
        }
        if ($main->isUnofficial() && $closed === []) {
            return $this->allowed($ws, $contact, new QuoteRoute('whatsapp', $main), MessageKind::Service, $missing);
        }
        $template = QuoteTemplate::find();
        $sender = new WhatsAppSender($ws->id);
        $chat = $template !== null ? array_find($closed, fn (QuoteRoute $r): bool => $sender->sends($r->account, $template->id)) : null;
        $account = $chat->account ?? ($template !== null ? $sender->pick($contact->id, $template->id, false, 'inbox') : null);
        if ($template === null || $account === null || ! WhatsAppSender::official($account) || ! $sender->sends($account, $template->id)) {
            $missing[] = 'template';

            return [];
        }

        return $this->allowed($ws, $contact, new QuoteRoute('template', $account, $chat?->chat, $template), MessageKind::Utility, $missing);
    }

    /**
     * @param  bool  $other  si ya hay otro camino: entonces no importa que falte el correo
     * @param  list<string>  $missing
     * @return list<QuoteRoute>
     */
    private function email(Workspace $ws, Contact $contact, bool $other, array &$missing): array
    {
        if ($contact->email === null || trim((string) $contact->email) === '') {
            if (! $other && ($contact->phone === null || trim((string) $contact->phone) === '') && $missing === []) {
                $missing[] = 'address';
            }

            return [];
        }
        $account = ChannelAccount::defaultFor(Channel::Email) ?? (PlatformMail::covers($ws, Channel::Email, MessageKind::Transactional) ? PlatformMail::account($ws) : null);
        if ($account === null) {
            if (! $other) {
                $missing[] = 'email_account';
            }

            return [];
        }

        return $this->allowed($ws, $contact, new QuoteRoute('email', $account), MessageKind::Transactional, $missing);
    }

    /**
     * @param  list<string>  $missing
     * @return list<QuoteRoute>
     */
    private function allowed(Workspace $ws, Contact $contact, QuoteRoute $route, MessageKind $kind, array &$missing): array
    {
        $can = $this->policy->check(new PolicyRequest($ws, $contact, $route->channel(), $kind, 'inbox', $route->account, CarbonImmutable::now(), humanAgent: true));
        if ($can->allowed()) {
            return [$route];
        }
        $missing[] = self::why($can);

        return [];
    }

    private static function why(PolicyDecision $can): string
    {
        return match ($can->reason) {
            PolicyDecision::SUPPRESSED, PolicyDecision::CONTACT_BLOCKED => 'blocked',
            PolicyDecision::OUTSIDE_24H_WINDOW, PolicyDecision::OUTSIDE_HUMAN_AGENT_WINDOW => 'social_closed',
            PolicyDecision::NO_ADDRESS => 'address',
            default => 'channel',
        };
    }

    /** ¿Hace falta mostrar en qué va la plantilla? Solo si el WhatsApp del negocio es oficial. */
    public static function needsTemplate(Workspace $ws): bool
    {
        return ! in_array(NoticeTemplate::status($ws, QuoteTemplate::find())['status'], ['none', 'unofficial'], true);
    }
}
