<?php

declare(strict_types=1);

namespace App\Domain\Messaging\WebChat\Verify;

use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\WebChatCheck;
use App\Domain\Onsite\Models\OnsiteWidget;
use App\Domain\Onsite\Support\WidgetSchema;

/**
 * **La** regla de «¿ya sabemos quién es?» en el chat de la web (0.90.0, docs/diseno/conexiones-abiertas.md §6). La preguntan todas las
 * herramientas del agente que dan datos de alguien, lo que la IA sabe de la persona, la bandeja y el navegador: ninguna lo decide por su
 * cuenta.
 *
 * Con «Comprobar quién es» apagado, o en otro canal, no pide nada (`asks` es falso) y todo sigue como antes. Prendido, ni el número del
 * pedido ni el correo escritos en el chat bastan: hace falta un código (`WebChatCheck`) o haber entrado con su cuenta de la tienda.
 */
final class ChatIdentity
{
    /** ¿El negocio lo pide en el chat de ese sitio? Lo dice el chat prendido; si ninguno lo está, el último que estuvo. */
    public static function required(string $workspaceId, string $siteId): bool
    {
        $widgets = OnsiteWidget::query()->where('workspace_id', $workspaceId)->where('kind', 'web_chat')->whereIn('status', ['active', 'paused'])
            ->where(fn ($q) => $q->whereNull('site_id')->orWhere('site_id', $siteId))->get(['id', 'status', 'starts_at', 'ends_at', 'design', 'content', 'variants']);
        $live = $widgets->filter(fn (OnsiteWidget $w): bool => $w->isLive());

        return ($live->isNotEmpty() ? $live : $widgets)->contains(fn (OnsiteWidget $w): bool => self::asked($w));
    }

    /** ¿Ese chat lo tiene prendido? */
    public static function asked(OnsiteWidget $widget): bool
    {
        return collect(WidgetSchema::variants($widget))->contains(fn (array $v): bool => ($v['content']['verify'] ?? false) === true);
    }

    /** ¿En este chat hay que comprobar quién es? */
    public static function applies(?Conversation $chat): bool
    {
        $account = $chat !== null ? ChannelAccount::query()->find($chat->channel_account_id) : null;

        return $chat !== null && $account !== null && $account->channel === Channel::Web && $account->external_id !== null
            && self::required((string) $chat->workspace_id, $account->external_id);
    }

    /** ¿Falta que lo compruebe? Entonces no se dan ni se cambian datos de nadie. */
    public static function asks(?Conversation $chat): bool
    {
        return $chat !== null && self::applies($chat) && self::proof($chat) === null;
    }

    /** Lo comprobó y todavía vale. Solo se escribe en un chat comprobado desde el navegador que lo comprobó (`ChatPass`). */
    public static function proof(Conversation $chat): ?WebChatCheck
    {
        return WebChatCheck::query()->where('workspace_id', $chat->workspace_id)->where('conversation_id', $chat->id)->whereNotNull('verified_at')
            ->whereNull('ended_at')->where('valid_until', '>', now())->orderByDesc('verified_at')->orderByDesc('id')->first();
    }
}
