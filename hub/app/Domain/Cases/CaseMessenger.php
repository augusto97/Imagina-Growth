<?php

declare(strict_types=1);

namespace App\Domain\Cases;

use App\Domain\Cases\Models\SupportCase;
use App\Domain\Cases\Models\SupportCaseEvent;
use App\Domain\Cases\Support\CaseRoute;
use App\Domain\Cases\Support\CaseSettings;
use App\Domain\Cases\Support\CaseTexts;
use App\Domain\Commerce\Support\OrderChat;
use App\Domain\Consent\Policy\PolicyDecision;
use App\Domain\Consent\Policy\PolicyRequest;
use App\Domain\Consent\Policy\SendPolicy;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Models\Suppression;
use App\Domain\Messaging\Support\WhatsAppSender;
use App\Domain\Messaging\WebChat\WebChatPresence;
use App\Domain\Notices\Support\PlatformMail;
use App\Domain\Templates\Models\Template;
use App\Domain\Workspaces\Contracts\Branding;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Pii\BlindIndex;
use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * **La única que le escribe al cliente sobre su caso** (0.91.0, docs/diseno/casos-pqr-ayuda.md §2.4). Va por el primero que hoy se pueda: el
 * chat del caso u otro suyo que siga abierto, un WhatsApp que no necesita plantilla, la plantilla «Novedad de tu caso» o su correo. Si no
 * hay ninguno, lo ve en la página del caso, donde siempre queda todo.
 *
 * - `route` lo dice **antes** de mandarlo, con las mismas reglas que el envío (`SendPolicy`).
 * - Si un camino falla, sigue con el otro. Un paso de la historia sale una sola vez, por el camino que sea: esa es su clave.
 * - **A un teléfono escrito en un formulario no se le escribe** hasta que esa persona nos escriba (`SupportCase::$known`). El chat del caso
 *   sí: por ahí ya escribió (`CaseDesk::join`).
 * - Quien escribió en la web y ya no está ahí no ve el chat: primero su WhatsApp o su correo.
 * - Las novedades van al correo que la persona escribió al abrirlo, aunque su ficha tenga otro o no tenga.
 *
 * Nunca es publicidad: es lo que la persona pidió saber. Corre con el espacio de trabajo activo.
 */
final class CaseMessenger
{
    /** Cuántos chats de la persona se miran, del más reciente al más viejo. */
    private const CHATS = 5;

    public function __construct(
        private readonly OrderChat $chat,
        private readonly MessageDispatcher $dispatcher,
        private readonly SendPolicy $policy,
        private readonly Branding $branding,
    ) {}

    /** @param string|null $userId quién escribe: en Messenger e Instagram, solo una persona puede hacerlo después de 24 horas */
    public function route(Workspace $ws, SupportCase $case, ?string $userId = null): CaseRoute
    {
        $missing = [];
        foreach ($this->ways($ws, $case, $userId, $missing) as $route) {
            return $route;
        }

        return new CaseRoute('page', missing: array_values(array_unique($missing)));
    }

    /** Manda ese paso de la historia y anota por dónde salió. */
    public function send(Workspace $ws, SupportCase $case, SupportCaseEvent $event, ?string $userId = null): CaseRoute
    {
        $missing = [];
        foreach ($this->ways($ws, $case, $userId, $missing) as $route) {
            $result = $this->dispatch($ws, $case, $event, $route, $userId);
            if ($result->sent()) {
                $event->sentVia($result->status === DispatchResult::DUPLICATE ? self::went((string) $result->messageId, $route->via) : $route->via, $result->messageId);

                return $route;
            }
        }
        $event->sentVia('page', null);

        return new CaseRoute('page', missing: array_values(array_unique($missing)));
    }

    /**
     * Los caminos que hoy sirven, del mejor al último.
     *
     * @param  list<string>  $missing
     * @return Generator<int, CaseRoute>
     */
    private function ways(Workspace $ws, SupportCase $case, ?string $userId, array &$missing): Generator
    {
        $contact = $case->contact_id !== null ? Contact::query()->find($case->contact_id) : null;
        if ($contact === null) {
            $missing[] = 'address';

            return;
        }
        [$here, $away] = $this->chats($ws, $case, $contact, $userId, $missing);
        yield from $here;
        yield from $this->whatsApp($ws, $case, $contact, $missing);
        yield from $this->email($ws, $case, $contact, $missing);
        yield from $away;
    }

    /**
     * Los chats a los que hoy se les puede escribir: primero el del caso y, si sabemos que es esa persona, los demás que tenga. Aparte, los de
     * la web de quien ya no está en la página.
     *
     * @param  list<string>  $missing
     * @return array{0: list<CaseRoute>, 1: list<CaseRoute>}
     */
    private function chats(Workspace $ws, SupportCase $case, Contact $contact, ?string $userId, array &$missing): array
    {
        $here = $away = [];
        $chats = Conversation::query()->where(fn (Builder $q) => $q->where('id', $case->conversation_id ?? '')->when($case->known, fn (Builder $x) => $x->orWhere('contact_id', $contact->id)))
            ->orderByRaw('id = ? DESC', [$case->conversation_id ?? ''])->orderByDesc('last_message_at')->limit(self::CHATS)->get();
        $accounts = ChannelAccount::query()->whereIn('id', $chats->pluck('channel_account_id')->all())->get()->keyBy('id');
        foreach ($chats as $chat) {
            $account = $accounts->get($chat->channel_account_id);
            // El del caso puede ser de otro contacto: escribió desde otro número con la clave de su página.
            $who = $chat->contact_id === $contact->id ? $contact : Contact::query()->find($chat->contact_id);
            if ($account === null || $who === null || ! $account->channel->isConversational()) {
                continue;
            }
            $can = $this->policy->check(new PolicyRequest($ws, $who, $account->channel, MessageKind::Service, 'inbox', $account, CarbonImmutable::now(), humanAgent: $userId !== null));
            if (! $can->allowed()) {
                self::blocked($can, $missing);

                continue;
            }
            $route = new CaseRoute('chat', $chat, $account);
            if ($account->channel === Channel::Web && ! WebChatPresence::visitor($ws->id, $chat->id)['online']) {
                $away[] = $route;
            } else {
                $here[] = $route;
            }
        }

        return [$here, $away];
    }

    /**
     * Su WhatsApp sin un chat abierto: por un número no oficial, el texto; por uno oficial, solo la plantilla que Meta ya aprobó.
     *
     * @param  list<string>  $missing
     * @return Generator<int, CaseRoute>
     */
    private function whatsApp(Workspace $ws, SupportCase $case, Contact $contact, array &$missing): Generator
    {
        if ($contact->phone_bidx === null || $contact->phone_bidx === '') {
            return;
        }
        $main = ChannelAccount::defaultFor(Channel::WhatsApp);
        if ($main === null) {
            return;
        }
        if (! $case->known) {
            $missing[] = 'known';

            return;
        }
        if ($main->isUnofficial()) {
            $can = $this->policy->check(new PolicyRequest($ws, $contact, Channel::WhatsApp, MessageKind::Transactional, 'system', $main));
            if ($can->allowed()) {
                yield new CaseRoute('whatsapp', account: $main);
            }
            self::blocked($can, $missing);

            return;
        }
        $chosen = CaseSettings::for($ws)['template'];
        $template = $chosen !== null ? Template::findByPublicId($chosen) : null;
        $sender = new WhatsAppSender($ws->id);
        $number = $template !== null ? $sender->pick($contact->id, $template->id, false, 'system') : null;
        if ($template === null || $number === null || ! $sender->sends($number, $template->id)) {
            $missing[] = 'template';

            return;
        }
        $can = $this->policy->check(new PolicyRequest($ws, $contact, Channel::WhatsApp, MessageKind::Utility, 'system', $number));
        if ($can->allowed()) {
            yield new CaseRoute('template', account: $number, template: $template);
        }
        self::blocked($can, $missing);
    }

    /**
     * @param  list<string>  $missing
     * @return Generator<int, CaseRoute>
     */
    private function email(Workspace $ws, SupportCase $case, Contact $contact, array &$missing): Generator
    {
        $typed = self::typedEmail($ws, $case, $contact);
        if ($typed === null && ($contact->email_bidx === null || $contact->email_bidx === '')) {
            if ($contact->phone_bidx === null || $contact->phone_bidx === '') {
                $missing[] = 'address';
            }

            return;
        }
        $account = ChannelAccount::defaultFor(Channel::Email) ?? (PlatformMail::covers($ws, Channel::Email, MessageKind::Transactional) ? PlatformMail::account($ws) : null);
        if ($account === null) {
            $missing[] = 'email_account';

            return;
        }
        if ($typed !== null) {
            if (self::bounced($ws, $typed)) {
                $missing[] = 'blocked';
            } else {
                yield new CaseRoute('email', account: $account, to: $typed);
            }

            return;
        }
        $can = $this->policy->check(new PolicyRequest($ws, $contact, Channel::Email, MessageKind::Transactional, 'system', $account));
        if ($can->allowed()) {
            yield new CaseRoute('email', account: $account);
        }
        self::blocked($can, $missing);
    }

    private function dispatch(Workspace $ws, SupportCase $case, SupportCaseEvent $event, CaseRoute $route, ?string $userId): DispatchResult
    {
        $key = 'case:'.$event->id;
        if ($route->chat !== null) {
            return $this->chat->say($route->chat, CaseTexts::message($ws, $case, $event), null, $key, $userId ?? 'auto');
        }
        [$channel, $kind, $context] = match ($route->via) {
            'template' => [Channel::WhatsApp, MessageKind::Utility, ['caso' => CaseTexts::vars($ws, $case, $event->kind)]],
            'whatsapp' => [Channel::WhatsApp, MessageKind::Transactional, ['text' => CaseTexts::message($ws, $case, $event)]],
            default => [Channel::Email, MessageKind::Transactional, ['subject' => CaseTexts::subject($case, $event), 'text' => CaseTexts::message($ws, $case, $event),
                'html' => CaseTexts::mail($ws, $this->branding->for($ws)->primaryColor, $case, $event)]],
        };

        return $this->dispatcher->dispatch(new OutboundMessage(
            workspaceId: $ws->id, contactId: $case->contact_id, channel: $channel, kind: $kind, sourceType: 'system', sourceId: $case->publicId(),
            templateId: $route->template?->id, context: $context, idempotencyKey: $key,
            // El correo de la plataforma no es una cuenta guardada: lo encuentra quien envía.
            channelAccountId: $route->account?->exists === true ? $route->account->id : null,
            to: $route->to,
        ));
    }

    /**
     * A quien perdió el enlace de su página (`Jobs\SendLostCaseLink`): se le manda **por donde se le avisa**, nunca a lo que escribió ahora. No
     * queda en la historia. Primero por el lado que preguntó, si se puede; null si hoy no hay por dónde.
     *
     * @param  'email'|'phone'  $asked  lo que escribió para pedirlo
     */
    public function link(Workspace $ws, SupportCase $case, string $asked): ?string
    {
        $missing = [];
        $event = (new SupportCaseEvent)->forceFill(['id' => (string) Str::ulid(), 'workspace_id' => $ws->id, 'case_id' => $case->id, 'kind' => 'link', 'actor' => 'app', 'visible' => false]);
        // El chat de la web, de último: quien espera un correo o un WhatsApp no lo está mirando.
        $ways = collect(iterator_to_array($this->ways($ws, $case, null, $missing), false))
            ->sortBy(fn (CaseRoute $route): int => $route->account?->channel === Channel::Web ? 2 : (int) (($route->via === 'email') !== ($asked === 'email')));
        foreach ($ways as $route) {
            if ($this->dispatch($ws, $case, $event, $route, null)->sent()) {
                return $route->via;
            }
        }

        return null;
    }

    /**
     * El correo que escribió al abrirlo en el formulario, si la ficha a la que quedó unido tiene otro o no tiene: las novedades van a donde
     * dijo la persona, y la ficha no cambia por lo que alguien escriba en una página.
     */
    private static function typedEmail(Workspace $ws, SupportCase $case, Contact $contact): ?string
    {
        $email = $case->sender['email'] ?? null;

        return $email !== null && BlindIndex::email($ws->id, $email) !== $contact->email_bidx ? $email : null;
    }

    /** Ese correo rebotó, se quejó o alguien lo bloqueó: `SendPolicy` no lo mira cuando la dirección va escrita. */
    private static function bounced(Workspace $ws, string $email): bool
    {
        return Suppression::query()->where('workspace_id', $ws->id)->where('channel', Channel::Email->value)->where('value_bidx', BlindIndex::email($ws->id, $email))
            ->whereIn('reason', Suppression::HARD)->exists();
    }

    /** Por dónde había salido ya: el proceso se cayó antes de anotarlo, y hoy el primer camino puede ser otro. */
    private static function went(string $messageId, string $now): string
    {
        $message = Message::query()->find($messageId);

        return match (true) {
            $message === null => $now,
            $message->channel === Channel::Email => 'email',
            $message->template_id !== null => 'template',
            $message->conversation_id !== null => 'chat',
            default => 'whatsapp',
        };
    }

    /** @param list<string> $missing */
    private static function blocked(PolicyDecision $can, array &$missing): void
    {
        if (in_array($can->reason, [PolicyDecision::SUPPRESSED, PolicyDecision::CONTACT_BLOCKED], true)) {
            $missing[] = 'blocked';
        }
    }
}
