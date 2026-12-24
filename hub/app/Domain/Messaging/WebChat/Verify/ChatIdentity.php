<?php

declare(strict_types=1);

namespace App\Domain\Messaging\WebChat\Verify;

use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\WebChatCheck;
use App\Domain\Onsite\Models\OnsiteWidget;
use App\Domain\Onsite\Support\WidgetSchema;
use Illuminate\Support\Collection;

/**
 * **La** regla de «¿ya sabemos quién es?» en el chat de la web (0.90.0, docs/diseno/conexiones-abiertas.md §6). La preguntan todas las
 * herramientas del agente que dan datos de alguien, lo que la IA sabe de la persona, la bandeja y el navegador: ninguna lo decide por su
 * cuenta.
 *
 * Con «Comprobar quién es» apagado, o en otro canal, no pide nada (`of` es null) y todo sigue como antes. Prendido hace falta un código
 * (`WebChatCheck`). No bastan ni el número del pedido, ni el correo, ni haber entrado con una cuenta de la tienda: cualquiera puede abrir
 * una con el correo de otra persona.
 */
final class ChatIdentity
{
    /** Falta que lo compruebe. */
    public const ASKS = 'asks';

    /** Lo comprobó y todavía vale. */
    public const PROVEN = 'proven';

    /** ¿El negocio lo pide en el chat de ese sitio? */
    public static function required(string $workspaceId, string $siteId): bool
    {
        return self::widgets($workspaceId, $siteId)->contains(fn (OnsiteWidget $w): bool => self::asked($w));
    }

    /** ¿Ese chat lo tiene prendido? */
    public static function asked(OnsiteWidget $widget): bool
    {
        return collect(WidgetSchema::variants($widget))->contains(fn (array $v): bool => ($v['content']['verify'] ?? false) === true);
    }

    /**
     * Lo manda el chat prendido del sitio; si ninguno lo está, el último que estuvo.
     *
     * @return Collection<int, OnsiteWidget>
     */
    private static function widgets(string $workspaceId, string $siteId): Collection
    {
        $widgets = OnsiteWidget::query()->where('workspace_id', $workspaceId)->where('kind', 'web_chat')->whereIn('status', ['active', 'paused'])
            ->where(fn ($q) => $q->whereNull('site_id')->orWhere('site_id', $siteId))->get(['id', 'status', 'starts_at', 'ends_at', 'design', 'content', 'variants']);
        $live = $widgets->filter(fn (OnsiteWidget $w): bool => $w->isLive());

        return $live->isNotEmpty() ? $live : $widgets;
    }

    /**
     * ¿Esa acción propia da o cambia datos de una persona, así que también espera que compruebe quién es? La que consulta con el teléfono
     * o el correo del contacto, siempre (`actionUsesContact`); las demás, las que el negocio marcó en la configuración del chat.
     */
    public static function covers(AgentAction $action, ?Conversation $chat): bool
    {
        if (self::actionUsesContact($action)) {
            return true;
        }
        $site = $chat !== null ? ChannelAccount::query()->whereKey($chat->channel_account_id)->value('external_id') : null;

        return $chat !== null && is_string($site) && self::widgets((string) $chat->workspace_id, $site)->contains(
            fn (OnsiteWidget $w): bool => collect(WidgetSchema::variants($w))->contains(fn (array $v): bool => in_array($action->key, (array) ($v['content']['verify_actions'] ?? []), true)));
    }

    /** Busca algo con el teléfono o el correo del contacto: lo que devuelve es de esa persona. */
    public static function actionUsesContact(AgentAction $action): bool
    {
        return $action->kind === 'read' && preg_match('/contacto\.(?:telefono|correo)/', (string) json_encode($action->request)) === 1;
    }

    /** ¿En este chat hay que comprobar quién es? */
    public static function applies(?Conversation $chat): bool
    {
        $account = $chat !== null ? ChannelAccount::query()->find($chat->channel_account_id) : null;

        return $chat !== null && $account !== null && $account->channel === Channel::Web && $account->external_id !== null
            && self::required((string) $chat->workspace_id, $account->external_id);
    }

    /**
     * ¿Ya sabemos quién es en ese chat? `asks`: falta que lo compruebe y no se dan ni se cambian datos de nadie. `proven`: lo comprobó.
     * Null: no hay que comprobarlo (otro canal, o el negocio no lo pide).
     */
    public static function of(?Conversation $chat): ?string
    {
        return $chat === null || ! self::applies($chat) ? null : (self::proof($chat) !== null ? self::PROVEN : self::ASKS);
    }

    public static function asks(?Conversation $chat): bool
    {
        return self::of($chat) === self::ASKS;
    }

    /** Lo comprobó y todavía vale. Solo se escribe en un chat comprobado desde el navegador que lo comprobó (`ChatPass`). */
    public static function proof(Conversation $chat): ?WebChatCheck
    {
        return WebChatCheck::query()->where('workspace_id', $chat->workspace_id)->where('conversation_id', $chat->id)->whereNotNull('verified_at')
            ->whereNull('ended_at')->where('valid_until', '>', now())->orderByDesc('verified_at')->orderByDesc('id')->first();
    }
}
