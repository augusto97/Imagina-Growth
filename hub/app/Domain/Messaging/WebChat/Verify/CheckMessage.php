<?php

declare(strict_types=1);

namespace App\Domain\Messaging\WebChat\Verify;

use App\Domain\Bookings\Http\Public\PublicBooking;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\Suppression;
use App\Domain\Messaging\Models\WebChatCheck;
use App\Domain\Messaging\Support\SecretText;
use App\Domain\Workspaces\Contracts\Branding;
use App\Domain\Workspaces\Models\Workspace;

/**
 * El correo o el WhatsApp con el código (0.90.0, cumplimiento.md §4.1). Es de servicio (`authentication`): sale a cualquier hora y sin
 * consentimiento de marketing, no lleva ofertas y no abre ni reabre un chat. En `messages` el código queda tapado (`SecretText`).
 */
final class CheckMessage
{
    public function __construct(private readonly MessageDispatcher $dispatcher, private readonly Branding $branding) {}

    /** Con qué clave queda ese mensaje en `messages`. */
    public static function key(WebChatCheck $check): string
    {
        return 'web-chat-check:'.$check->id;
    }

    public function send(Workspace $workspace, WebChatCheck $check, string $contactId, string $to, string $code): DispatchResult
    {
        $channel = $check->channel === WebChatCheck::WHATSAPP ? Channel::WhatsApp : Channel::Email;
        // Con el destino escrito, `SendPolicy` no revisa la dirección: aquí sí. A un correo que rebotó o que se quejó no se insiste.
        if (Suppression::query()->where('channel', $channel->value)->where('value_bidx', $check->to_bidx)->whereIn('reason', Suppression::HARD)->exists()) {
            return DispatchResult::denied('suppressed');
        }
        $sender = $channel === Channel::WhatsApp ? CheckTemplate::ready($workspace) : null;
        if ($channel === Channel::WhatsApp && $sender === null) {
            return DispatchResult::denied('no_template');
        }
        $business = (string) ($workspace->getAttribute('legal_name') ?: $workspace->name);
        $minutes = CheckRules::get('minutes', 10);
        $text = __('Tu código para el chat de :business es :code. Vence en :minutes minutos. Escríbelo solo en ese chat y no se lo des a nadie. Si no lo pediste, ignora este mensaje.',
            ['business' => $business, 'code' => SecretText::MASK, 'minutes' => $minutes]);

        return $this->dispatcher->dispatch(new OutboundMessage(
            workspaceId: $workspace->id, contactId: $contactId, channel: $channel, kind: MessageKind::Authentication, sourceType: 'system', sourceId: $check->publicId(),
            context: $sender !== null ? [
                'text' => $text,
                'wa_template' => ['name' => $sender['template']->name, 'language' => $sender['template']->language, 'components' => CheckTemplate::components($sender['template'], SecretText::MASK)],
            ] : [
                'subject' => __('Tu código para el chat de :business', ['business' => $business]),
                'text' => $text,
                'html' => view('messaging.check-code-mail', [
                    'business' => $business, 'code' => SecretText::MASK, 'minutes' => $minutes,
                    'color' => PublicBooking::accent($workspace, $this->branding->for($workspace)->primaryColor),
                ])->render(),
            ],
            idempotencyKey: self::key($check),
            channelAccountId: $sender !== null ? $sender['account']->id : null,
            to: $to,
            secret: $code,
            secretSeconds: $minutes * 60,
        ));
    }
}
