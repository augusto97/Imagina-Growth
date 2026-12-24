<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Actions;

use App\Domain\Inbox\Http\InboxController;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\WebChatCheck;
use App\Domain\Messaging\WebChat\Verify\ChatChecks;
use App\Domain\Messaging\WebChat\Verify\ChatIdentity;
use App\Domain\Messaging\WebChat\Verify\CheckChannels;
use App\Domain\Messaging\WebChat\Verify\CheckRules;
use App\Domain\Workspaces\Models\Workspace;
use InvalidArgumentException;

/**
 * «Comprobar quién es» desde «Acciones» (0.90.0, docs/diseno/conexiones-abiertas.md §6): quien atiende le manda un mensaje que dice qué
 * hacer y a la persona le sale la tarjeta en el chat de la web. Primero el mensaje: si no sale, tampoco queda la tarjeta. Como cualquier
 * mensaje del equipo, pausa a la IA; cuando lo comprueba, se le avisa a quien lo pidió (`AfterCheck::tellTeam`).
 */
final class AskIdentity
{
    public function __construct(private readonly SendInboxMessage $send, private readonly ChatChecks $checks) {}

    /** ¿Ese número o cuenta es el chat de la web? En los demás canales la acción no existe: ya se sabe quién escribe. */
    public static function here(?ChannelAccount $account): bool
    {
        return $account?->channel === Channel::Web;
    }

    /** Por qué no se puede ahora (`ChatActionBlock` en features/inbox/types.ts), o null. */
    public static function blocked(Workspace $workspace, Conversation $chat, ?ChannelAccount $account): ?string
    {
        return match (true) {
            $account === null || ! self::here($account) || $chat->isBlocked() => 'unsupported',
            ! ChatIdentity::applies($chat) => 'identity_off',
            ChatIdentity::proof($chat) !== null => 'identity_done',
            ! $account->isActive() => 'channel_down',
            CheckChannels::via($workspace) === [] => 'identity_no_channel',
            $chat->last_inbound_at === null || $chat->last_inbound_at->lessThan(now()->subDay()) => 'identity_gone',
            CheckRules::chatSpent($workspace, $chat) => 'identity_spent',
            default => null,
        };
    }

    /** El mensaje de cada motivo, para quien la abrió antes de saberlo. */
    public static function because(string $reason): string
    {
        return match ($reason) {
            'identity_off' => __('«Comprobar quién es» está apagado en el chat de tu web.'),
            'identity_done' => __('Ya comprobó quién es.'),
            'identity_no_channel' => __('Falta por dónde mandarle el código: conecta tu correo o crea la plantilla de WhatsApp.'),
            'identity_gone' => __('No ha escrito en las últimas 24 horas. Pídeselo cuando vuelva a escribir.'),
            'identity_spent' => __('Ya pidió varios códigos. Se puede otra vez en una hora.'),
            'channel_down' => InboxController::denied('channel_unavailable', Channel::Web),
            default => __('Este chat no permite esta acción.'),
        };
    }

    /** Lo que le va a llegar. Con un plugin de antes no hay tarjeta: lo escribe en el mensaje. */
    public static function text(Workspace $workspace, Conversation $chat): string
    {
        $to = match (CheckChannels::via($workspace)) {
            [WebChatCheck::EMAIL] => __('tu correo'),
            [WebChatCheck::WHATSAPP] => __('tu WhatsApp'),
            default => __('tu correo o tu WhatsApp'),
        };

        return ChatChecks::showsCard($chat)
            ? __('Para darte esa información necesito comprobar que eres tú. Llena la tarjeta de aquí abajo con :to: te llega un código y seguimos.', ['to' => $to])
            : __('Para darte esa información necesito comprobar que eres tú. Escribe aquí :to: te llega un código de seis números y, cuando lo escribas, seguimos.', ['to' => $to]);
    }

    /** @throws InvalidArgumentException con el motivo, si no se puede o si el mensaje no salió */
    public function handle(Workspace $workspace, Conversation $chat, string $userId, string $clientId): void
    {
        $blocked = self::blocked($workspace, $chat, ChannelAccount::query()->find($chat->channel_account_id));
        if ($blocked !== null) {
            throw new InvalidArgumentException(self::because($blocked));
        }
        $result = $this->send->handle($chat, ['type' => 'text', 'client_id' => 'identity-'.$clientId, 'text' => self::text($workspace, $chat)], $userId);
        if (! in_array($result['status'], [DispatchResult::QUEUED, DispatchResult::DUPLICATE], true)) {
            throw new InvalidArgumentException(InboxController::denied((string) $result['reason'], Channel::Web));
        }
        $this->checks->ask($workspace, $chat->refresh(), $userId);
    }
}
