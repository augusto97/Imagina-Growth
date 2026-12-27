<?php

declare(strict_types=1);

namespace App\Domain\Messaging\WebChat\Verify;

use App\Domain\Messaging\Email\Mailbox\MailIdentity;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\WebChatCheck;
use App\Domain\Onsite\Models\OnsiteWidget;
use App\Domain\Onsite\Support\WidgetSchema;
use Illuminate\Support\Collection;

/**
 * **La** regla de «¿ya sabemos quién es?» en el chat de la web (0.90.0, docs/diseno/conexiones-abiertas.md §6) y en el correo (0.96.0,
 * docs/diseno/correo-que-entra.md §4.3). La preguntan todas las herramientas del agente que dan datos de alguien, lo que la IA sabe de la persona,
 * la bandeja y el navegador: ninguna lo decide por su cuenta.
 *
 * Con «Comprobar quién es» apagado, o en otro canal, no pide nada (`of` es null) y todo sigue como antes. Prendido hace falta un código
 * (`WebChatCheck`). No bastan ni el número del pedido, ni el correo, ni haber entrado con una cuenta de la tienda: cualquiera puede abrir
 * una con el correo de otra persona.
 *
 * En un correo se pide siempre y no hay código: lo dice la firma de su dominio (`MailIdentity`). Sin ella, el remitente lo pudo escribir
 * cualquiera, y lo que es de alguien lo atiende una persona.
 */
final class ChatIdentity
{
    /** Falta que lo compruebe. */
    public const ASKS = 'asks';

    /** Lo comprobó y todavía vale. */
    public const PROVEN = 'proven';

    /** Donde quien escribe puede no ser quien dice. En los demás canales escribe desde su propio número o cuenta. */
    public const UNSURE = [Channel::Web, Channel::Email];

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

    /** El chat de ese sitio en «En el sitio», para llevar a la persona a sus ajustes. */
    public static function widget(string $workspaceId, string $siteId): ?OnsiteWidget
    {
        return self::widgets($workspaceId, $siteId)->first();
    }

    /**
     * ¿El negocio marcó esa acción propia para que también espere a saber quién es? (`verify_actions`; las que esperan siempre, en
     * `PersonalActions`) En un correo (0.96.0) vale la marca de cualquiera de sus chats de la web.
     */
    public static function marked(string $actionKey, ?Conversation $chat): bool
    {
        if ($chat?->isMail() === true) {
            return OnsiteWidget::query()->where('workspace_id', $chat->workspace_id)->where('kind', 'web_chat')->get(['id', 'design', 'content', 'variants'])->contains(
                fn (OnsiteWidget $w): bool => self::marks($w, $actionKey));
        }
        $site = $chat !== null ? ChannelAccount::query()->whereKey($chat->channel_account_id)->value('external_id') : null;

        return $chat !== null && is_string($site) && self::widgets((string) $chat->workspace_id, $site)->contains(
            fn (OnsiteWidget $w): bool => self::marks($w, $actionKey));
    }

    private static function marks(OnsiteWidget $widget, string $actionKey): bool
    {
        return collect(WidgetSchema::variants($widget))->contains(fn (array $v): bool => in_array($actionKey, (array) ($v['content']['verify_actions'] ?? []), true));
    }

    /** ¿En este chat hay que comprobar quién es con un código? Solo en el de la web: en un correo lo dice su firma (`MailIdentity`). */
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
        if ($chat?->isMail() === true) {
            return MailIdentity::proven($chat) ? self::PROVEN : self::ASKS;
        }

        return $chat === null || ! self::applies($chat) ? null : (self::proof($chat) !== null ? self::PROVEN : self::ASKS);
    }

    /**
     * ¿Es seguro que quien escribe es la persona del chat? En WhatsApp, Messenger e Instagram, siempre; en la web y en un correo, solo si está
     * comprobado, también cuando el negocio no lo pide.
     */
    public static function known(Conversation $chat): bool
    {
        $channel = ChannelAccount::query()->find($chat->channel_account_id)?->channel;

        return ! in_array($channel, self::UNSURE, true) || self::of($chat) === self::PROVEN;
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
