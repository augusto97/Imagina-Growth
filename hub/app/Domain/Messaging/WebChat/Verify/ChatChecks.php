<?php

declare(strict_types=1);

namespace App\Domain\Messaging\WebChat\Verify;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Models\WebChatCheck;
use App\Domain\Messaging\Support\OpenChat;
use App\Domain\Messaging\Support\SecretText;
use App\Domain\Messaging\WebChat\WebChatPulse;
use App\Domain\Workspaces\Models\Workspace;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Comprobar quién es en el chat de la web, de principio a fin (0.90.0, docs/diseno/conexiones-abiertas.md §6): se le pide (`ask`),
 * escribe su correo o su WhatsApp (`request`), escribe el código (`verify`), prefiere no hacerlo (`close`) o sale (`leave`).
 *
 * Al navegador se le contesta lo mismo exista o no ese correo, con el mismo trabajo: buscar de quién es y mandarle el código pasa
 * después, en la cola (`SendCheckCode`). Los candados van siempre en el mismo orden: el chat y después sus códigos.
 */
final class ChatChecks
{
    public function __construct(private readonly HandOver $handOver, private readonly AfterCheck $after) {}

    /**
     * Le pide que compruebe quién es: su chat muestra la tarjeta. Con una ya abierta usa esa, y lo que se le contestará al terminar es lo
     * último que preguntó. Null si ya lo comprobó, si el chat está bloqueado o si el negocio no tiene por dónde mandar el código.
     *
     * @param  string|null  $userId  quién del equipo lo pidió; null: el agente
     */
    public function ask(Workspace $workspace, Conversation $chat, ?string $userId = null): ?WebChatCheck
    {
        if (CheckChannels::via($workspace) === []) {
            return null;
        }
        $check = DB::transaction(function () use ($workspace, $chat, $userId): ?WebChatCheck {
            $locked = Conversation::query()->whereKey($chat->id)->lockForUpdate()->first();
            if ($locked === null || $locked->isBlocked() || ChatIdentity::proof($locked) !== null) {
                return null;
            }
            $open = self::pending($locked);
            if ($open !== null) {
                $open->forceFill(['message_id' => self::lastQuestion($locked->id) ?? $open->message_id])->save();

                return $open;
            }

            return WebChatCheck::query()->create([
                'workspace_id' => $workspace->id, 'site_id' => self::siteOf($locked), 'conversation_id' => $locked->id,
                'asked_by' => $userId !== null ? 'team' : 'agent', 'asked_user_id' => $userId, 'message_id' => self::lastQuestion($locked->id),
            ]);
        }, 3);
        if ($check !== null && $check->wasRecentlyCreated) {
            ConversationEvent::record($workspace->id, $chat->id, 'identity_check', $userId ?? 'ai', ['state' => 'asked']);
            self::changed($chat);
        }

        return $check;
    }

    /**
     * Escribió su correo o su WhatsApp: le llega un código, si es de alguien. Hace falta que se lo hayan pedido (o que su comprobación
     * haya vencido): el chat no sirve para mandarle códigos a cualquiera.
     *
     * @param  mixed  $typed  lo que escribió; null: otro código al mismo correo o WhatsApp
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function request(Workspace $workspace, ChatPass $pass, mixed $typed, ?string $network): array
    {
        $open = self::pending($pass->chat);
        if ($pass->chat->isBlocked() || (! $pass->locked && ($open === null || ! ChatIdentity::asks($pass->chat)))) {
            return [409, ['ok' => false, 'error' => 'not_asked', 'message' => __('Por ahora no podemos mandarte un código. Sigue por aquí y te ayuda una persona.'), 'check' => self::state($workspace, $pass)]];
        }
        $last = $open ?? $pass->check;
        $address = $typed === null ? self::sameAddress($workspace, $last) : CheckAddress::parse($workspace, $typed);
        $via = CheckChannels::via($workspace);
        if ($address === null || ! in_array($address->channel, $via, true)) {
            return [422, ['ok' => false, 'error' => 'invalid_address', 'message' => self::badAddress($via, $address)]];
        }
        $wait = CheckRules::send($workspace, $pass->chat, $address->bidx, $network);
        if ($wait !== null) {
            return [429, ['ok' => false, 'error' => 'rate_limited', 'message' => self::waitText(),
                'retry_after' => $wait, 'check' => self::state($workspace, $pass)]];
        }
        // La tarjeta que esperaba su correo pasa a ser el primer código; cada código que pide después es otra fila.
        $check = $open !== null && $open->channel === null ? $open : new WebChatCheck([
            'workspace_id' => $workspace->id, 'site_id' => self::siteOf($pass->chat), 'conversation_id' => $pass->chat->id,
            'asked_by' => $open !== null ? $open->asked_by : 'visitor', 'asked_user_id' => $open?->asked_user_id,
            'message_id' => $open !== null ? $open->message_id : self::lastQuestion($pass->chat->id),
        ]);
        $check->fill(['channel' => $address->channel, 'to_bidx' => $address->bidx, 'to_mask' => $address->mask, 'expires_at' => now()->addMinutes(CheckRules::get('minutes', 10))])->save();
        // Para «Mandar otro»: el navegador no lo guarda y aquí solo queda, cifrado, mientras la tarjeta esté abierta.
        SecretText::seal($workspace->id, 'check:'.$check->id, $address->value, CheckRules::get('card_minutes', 60) * 60);
        SendCheckCode::dispatch($workspace->id, $check->id, $address->value)->afterCommit();
        self::changed($pass->chat);

        return [200, ['ok' => true, 'check' => self::state($workspace, $pass)]];
    }

    /**
     * Escribió un código. Se compara con todos los que ese chat pidió y siguen vivos (los correos llegan en desorden) y uno equivocado
     * les cuenta un intento a todos. Si es, el chat pasa a la persona (`HandOver`) y ese navegador queda con su permiso.
     *
     * @param  Closure(Conversation): void|null  $before  lo que va en su chat antes de contestarle (lo que escribió, ya tapado)
     * @return array{pass: ChatPass|null, left: int} `pass`: con lo que sigue, o null si no era; `left`: los intentos que le quedan
     */
    public function verify(Workspace $workspace, ChatPass $pass, string $code, ?Closure $before = null): array
    {
        $max = CheckRules::get('attempts', 5);
        /** @var array{check: WebChatCheck|null, moved: array{chat: string, from: string|null, left: string|null}|null, left: int} $result */
        $result = DB::transaction(function () use ($workspace, $pass, $code, $max): array {
            $chat = Conversation::query()->whereKey($pass->chat->id)->lockForUpdate()->firstOrFail();
            $alive = WebChatCheck::query()->where('conversation_id', $chat->id)->whereNotNull('channel')->whereNull('verified_at')->whereNull('ended_at')
                ->where('expires_at', '>', now())->where('attempts', '<', $max)->orderBy('id')->lockForUpdate()->get();
            $hit = null;
            foreach ($alive as $check) {
                $hit = CheckCode::matches($check, $code) ? $check : $hit; // todos, aunque ya se haya encontrado
            }
            $person = $hit !== null ? CheckPerson::live($hit->contact_id) : null;
            if ($hit === null || $person === null) {
                foreach ($alive as $check) {
                    $check->increment('attempts');
                }

                return ['check' => null, 'moved' => null, 'left' => $alive->isEmpty() ? 0 : max(0, $max - (int) $alive->min('attempts'))];
            }
            $before = $pass->check !== null ? CheckPerson::live($pass->check->contact_id)?->id : null;
            $same = $pass->check !== null && $before === $person->id;
            $moved = $this->handOver->handle($workspace->id, $chat, $person->id, $pass->check !== null && ! $same);
            WebChatCheck::query()->whereIn('id', $alive->modelKeys())->where('id', '!=', $hit->id)->update(['ended_at' => now()]);
            $hit->forceFill([
                'conversation_id' => $moved['chat'], 'contact_id' => $person->id, 'code_hash' => null, 'verified_at' => now(),
                'valid_until' => now()->addHours(CheckRules::get('valid_hours', 24)),
                // Si comprueba otra vez que es la misma, sigue viendo el chat desde donde lo veía.
                'from_message_id' => $same ? $pass->check?->from_message_id : $moved['from'],
            ])->save();

            return ['check' => $hit, 'moved' => $moved, 'left' => $max];
        }, 3);
        if ($result['check'] === null || $result['moved'] === null) {
            return ['pass' => null, 'left' => $result['left']];
        }
        SecretText::forget($workspace->id, 'check:'.$result['check']->id);

        return ['pass' => ChatPass::of($this->after->handle($workspace, $pass->chat, $result['check'], $result['moved'], $before), $result['check']), 'left' => $max];
    }

    /**
     * Entró con su cuenta de la tienda (`user_token`): el sitio ya sabe quién es y no hay nada que comprobar. Vale media hora y se
     * renueva con cada mensaje: si sale de su cuenta, en ese computador no queda abierto su chat.
     */
    public function session(Workspace $workspace, ChannelAccount $account, Contact $person, ?ChatPass $pass): ChatPass
    {
        $until = now()->addMinutes(CheckRules::get('session_minutes', 30));
        $check = $pass?->check;
        if ($pass !== null && $check !== null && $pass->chat->contact_id === $person->id && ($check->channel === WebChatCheck::SESSION || $check->isValid())) {
            if ($check->channel === WebChatCheck::SESSION && ($check->valid_until === null || $check->valid_until->lessThan($until->copy()->subMinute()))) {
                $check->forceFill(['valid_until' => $until])->save();
            }

            return ChatPass::of($pass->chat, $check);
        }
        $chat = OpenChat::for($account, $person->id);

        return ChatPass::of($chat, WebChatCheck::query()->create([
            'workspace_id' => $workspace->id, 'site_id' => self::siteOf($chat), 'conversation_id' => $chat->id, 'contact_id' => $person->id,
            'asked_by' => 'store', 'channel' => WebChatCheck::SESSION, 'verified_at' => now(), 'valid_until' => $until,
        ]));
    }

    /** Qué se le dice cuando ya pidió o probó demasiados. */
    public static function waitText(): string
    {
        return __('Espera unos minutos antes de intentarlo otra vez. También puedes seguir por aquí y te ayuda una persona.');
    }

    /** Qué se le dice cuando el código no es. */
    public static function wrongCode(int $left): string
    {
        return match (true) {
            $left <= 0 => __('Ese código ya no sirve. Pide otro.'),
            $left === 1 => __('Ese código no es. Te queda un intento.'),
            default => __('Ese código no es. Te quedan :left intentos.', ['left' => $left]),
        };
    }

    /** «Ahora no»: se cierra la tarjeta y sus códigos dejan de servir. La conversación sigue. */
    public function close(Workspace $workspace, ChatPass $pass): void
    {
        if ($pass->locked || self::finish($pass->chat->id) === 0) {
            return;
        }
        ConversationEvent::record($workspace->id, $pass->chat->id, 'identity_check', 'contact', ['state' => 'declined']);
        self::changed($pass->chat);
    }

    /** «No soy yo» o «Salir»: ese navegador deja de ver el chat y de poder pedir datos. Los demás donde lo comprobó siguen. */
    public function leave(Workspace $workspace, ChatPass $pass): void
    {
        if ($pass->check === null) {
            return;
        }
        $pass->check->forceFill(['ended_at' => now()])->save();
        self::finish($pass->chat->id);
        ConversationEvent::record($workspace->id, $pass->chat->id, 'identity_check', 'contact', ['state' => 'left', 'channel' => $pass->check->channel]);
        self::changed($pass->chat);
    }

    /**
     * Lo que muestra el navegador (api-connector.md §8.4), o null si no hay nada que comprobar. Nunca dice si ese correo es de alguien.
     *
     * - `to`: que escriba su correo o su WhatsApp. `code`: el código (`expires_in` y `left` en 0: ya no sirve, que pida otro).
     * - `done`: ya lo comprobó. `locked`: su comprobación venció y tiene que hacerla otra vez para seguir en este chat.
     *
     * @return array<string, mixed>|null
     */
    public static function state(Workspace $workspace, ChatPass $pass): ?array
    {
        if ($pass->check !== null && ! $pass->locked) {
            return $pass->check->isValid() ? ['step' => 'done', 'channel' => $pass->check->channel, 'to' => $pass->check->to_mask, 'until' => $pass->check->valid_until?->toIso8601String()] : null;
        }
        $open = self::pending($pass->chat);
        if (! $pass->locked && ($open === null || $pass->chat->isBlocked() || ! ChatIdentity::asks($pass->chat))) {
            return null;
        }
        $state = ['via' => CheckChannels::via($workspace)] + ($pass->locked ? ['locked' => true] : []);
        if ($open === null) {
            return ['step' => 'locked', 'channel' => $pass->check?->channel, 'to' => $pass->check?->to_mask] + $state;
        }
        if ($open->channel === null) {
            return ['step' => 'to'] + $state;
        }
        $left = max(0, CheckRules::get('attempts', 5) - $open->attempts);

        return ['step' => 'code', 'channel' => $open->channel, 'to' => $open->to_mask, 'left' => $left,
            'expires_in' => $left === 0 || $open->expires_at === null ? 0 : max(0, (int) now()->diffInSeconds($open->expires_at)),
            'resend_in' => CheckRules::resendIn($workspace, $pass->chat)] + $state;
    }

    /** La tarjeta que tiene abierta: lo último que se le pidió y todavía no termina. */
    public static function pending(Conversation $chat): ?WebChatCheck
    {
        return WebChatCheck::query()->where('workspace_id', $chat->workspace_id)->where('conversation_id', $chat->id)->whereNull('verified_at')->whereNull('ended_at')
            ->where('created_at', '>', now()->subMinutes(CheckRules::get('card_minutes', 60)))->orderByDesc('created_at')->orderByDesc('id')->first();
    }

    /**
     * ¿Su chat muestra la tarjeta? Lo dijo con su último mensaje (`v: 5`). Uno con un plugin de antes no: ahí todo se escribe en el
     * mensaje (`TypedCheck`).
     */
    public static function showsCard(Conversation $chat): bool
    {
        $last = Message::query()->where('conversation_id', $chat->id)->where('direction', 'in')->orderByDesc('id')->first(['id', 'payload']);

        return (((array) $last?->payload)['card'] ?? false) === true;
    }

    /** ¿Hay un código de este chat que todavía sirve? */
    public static function waitsForCode(Conversation $chat): bool
    {
        return WebChatCheck::query()->where('workspace_id', $chat->workspace_id)->where('conversation_id', $chat->id)->whereNotNull('channel')->whereNull('verified_at')
            ->whereNull('ended_at')->where('expires_at', '>', now())->where('attempts', '<', CheckRules::get('attempts', 5))->exists();
    }

    /** ¿Ese número es un código que se mandó desde este chat, aunque ya no sirva? */
    public static function sent(Conversation $chat, string $code): bool
    {
        return WebChatCheck::query()->where('workspace_id', $chat->workspace_id)->where('conversation_id', $chat->id)->whereNotNull('code_hash')->orderByDesc('id')->limit(20)->get()
            ->contains(fn (WebChatCheck $check): bool => CheckCode::matches($check, $code));
    }

    /** Lo último que escribió la persona: lo que se le contesta cuando compruebe quién es. */
    private static function lastQuestion(string $chatId): ?string
    {
        $id = Message::query()->where('conversation_id', $chatId)->where('direction', 'in')->where('kind', '!=', MessageKind::Authentication->value)->orderByDesc('id')->value('id');

        return is_string($id) ? $id : null;
    }

    private static function finish(string $chatId): int
    {
        return WebChatCheck::query()->where('conversation_id', $chatId)->whereNull('verified_at')->whereNull('ended_at')->update(['ended_at' => now()]);
    }

    /** El mismo correo o WhatsApp del último código: el que escribió, o el de la persona si su comprobación ya venció. */
    private static function sameAddress(Workspace $workspace, ?WebChatCheck $last): ?CheckAddress
    {
        if ($last === null || $last->to_bidx === null) {
            return null;
        }
        $typed = SecretText::open($workspace->id, 'check:'.$last->id);
        if ($typed === null && $last->verified_at !== null) {
            $person = CheckPerson::live($last->contact_id);
            $typed = $last->channel === WebChatCheck::WHATSAPP ? $person?->phone : $person?->email;
        }
        $address = CheckAddress::parse($workspace, $typed);

        return $address !== null && hash_equals($last->to_bidx, $address->bidx) ? $address : null;
    }

    /** @param  list<string>  $via */
    private static function badAddress(array $via, ?CheckAddress $address): string
    {
        return match (true) {
            $via === [] => __('Por ahora no podemos mandarte un código. Sigue por aquí y te ayuda una persona.'),
            $address === null && $via === [WebChatCheck::EMAIL] => __('Escribe tu correo completo, por ejemplo nombre@correo.com.'),
            $address === null && $via === [WebChatCheck::WHATSAPP] => __('Escribe tu WhatsApp completo. Si no es de este país, con el indicativo.'),
            $address === null => __('Escribe tu correo completo o tu WhatsApp. Si no es de este país, con el indicativo.'),
            $address->channel === WebChatCheck::WHATSAPP => __('Por ahora el código solo te puede llegar al correo. Escribe tu correo.'),
            default => __('Por ahora el código solo te puede llegar al WhatsApp. Escribe tu número.'),
        };
    }

    private static function siteOf(Conversation $chat): string
    {
        return (string) ChannelAccount::query()->whereKey($chat->channel_account_id)->value('external_id');
    }

    /** El navegador y la bandeja lo ven de una vez. */
    private static function changed(Conversation $chat): void
    {
        WebChatPulse::touch((string) $chat->workspace_id, $chat->id);
        event(new InboxUpdated((string) $chat->workspace_id, $chat->publicId(), 'identity', $chat->assignee_id));
    }
}
