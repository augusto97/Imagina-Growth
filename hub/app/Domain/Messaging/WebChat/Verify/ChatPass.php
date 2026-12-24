<?php

declare(strict_types=1);

namespace App\Domain\Messaging\WebChat\Verify;

use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\WebChatCheck;
use App\Domain\Messaging\WebChat\WebChat;
use App\Domain\Sites\Models\Site;
use App\Support\Tenancy\RedisKey;
use Illuminate\Support\Facades\Cache;

/**
 * Lo que abre un `chat_token` (0.90.0). Desde que alguien comprueba quién es en un chat, ese chat es suyo: solo entran los navegadores
 * que lo comprobaron (`chk` en el token), cada uno desde donde le toca (`from_message_id`) y mientras valga su comprobación.
 *
 * - Sin `chk`, en un chat que ya es de alguien: nada (el navegador empieza otro).
 * - Vencida: `locked`. No lee ni escribe, pero puede comprobarlo otra vez y seguir donde iba.
 * - Salió («No soy yo»): nada.
 *
 * Con el interruptor apagado otra vez, nada de esto pide volver a comprobar: el chat se abre como siempre.
 */
final class ChatPass
{
    /** Cuánto vale repetir un envío que ya comprobó quién es. */
    private const AGAIN_SECONDS = 300;

    private function __construct(public readonly Conversation $chat, public readonly ?WebChatCheck $check, public readonly bool $locked) {}

    /** El de un visitante en su chat, sin comprobar nada. */
    public static function visitor(Conversation $chat): self
    {
        return new self($chat, null, false);
    }

    /** El de quien acaba de comprobar quién es (`ChatChecks`). */
    public static function of(Conversation $chat, WebChatCheck $check): self
    {
        return new self($chat, $check, false);
    }

    /** @param  array{cnv: string, aid: string|null, chk?: string|null}|null  $token  el de `ChatToken::verify` */
    public static function open(Site $site, ?ChannelAccount $account, ?array $token): ?self
    {
        if ($account === null || $token === null) {
            return null;
        }
        $chk = $token['chk'] ?? null;
        if ($chk === null) {
            $chat = WebChat::conversation($account, $token['cnv']);

            return $chat === null || (self::taken($chat) && ChatIdentity::required((string) $chat->workspace_id, $site->id)) ? null : new self($chat, null, false);
        }
        $check = WebChatCheck::findByPublicId($chk);
        // Por la comprobación y no por el `cnv`: si dos chats de la misma persona se juntaron, sigue en el que quedó.
        $chat = $check !== null && $check->verified_at !== null && $check->ended_at === null
            ? Conversation::query()->whereKey($check->conversation_id)->where('channel_account_id', $account->id)->first() : null;
        if ($chat === null || $check === null) {
            return null;
        }

        return new self($chat, $check, ! $check->isValid() && ChatIdentity::required((string) $chat->workspace_id, $site->id));
    }

    /**
     * El navegador no recibió la respuesta y repite el mismo envío (`client_id`): se le contesta lo mismo. El código ya se usó, así
     * que sin esto tendría que pedir otro.
     *
     * @param  array{cnv: string, aid: string|null, chk?: string|null}|null  $token  con el que comprobó
     */
    public static function again(Site $site, ?ChannelAccount $account, ?array $token, mixed $clientId): ?self
    {
        $chk = $token !== null && is_string($clientId) && $clientId !== '' ? Cache::get(self::againKey($site, $token, $clientId)) : null;

        return is_string($chk) && $token !== null ? self::open($site, $account, ['chk' => $chk] + $token) : null;
    }

    /** @param  array{cnv: string, aid: string|null, chk?: string|null}|null  $token */
    public function remember(Site $site, ?array $token, mixed $clientId): void
    {
        if ($this->check !== null && $token !== null && is_string($clientId) && $clientId !== '') {
            Cache::put(self::againKey($site, $token, $clientId), $this->check->publicId(), self::AGAIN_SECONDS);
        }
    }

    /** @param  array{cnv: string, aid: string|null, chk?: string|null}  $token */
    private static function againKey(Site $site, array $token, string $clientId): string
    {
        return RedisKey::for((string) $site->workspace_id, 'chat-check:retry:'.hash('sha256', $token['cnv'].'|'.($token['chk'] ?? '').'|'.mb_substr($clientId, 0, 64)));
    }

    /** ¿Ese chat ya es de alguien que comprobó quién es? */
    private static function taken(Conversation $chat): bool
    {
        return WebChatCheck::query()->where('conversation_id', $chat->id)->whereNotNull('verified_at')->exists();
    }

    /** Desde qué mensaje ve el chat este navegador, o null si lo ve todo. */
    public function from(): ?string
    {
        return $this->check?->from_message_id;
    }

    /** Lo que va en su `chat_token` (`chk`) para entrar a ese chat, o null si entra como cualquier visitante. */
    public function mark(Conversation $chat): ?string
    {
        return $this->check !== null && $this->chat->id === $chat->id ? $this->check->publicId() : null;
    }
}
