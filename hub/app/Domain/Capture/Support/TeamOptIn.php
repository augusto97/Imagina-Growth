<?php

declare(strict_types=1);

namespace App\Domain\Capture\Support;

use App\Domain\Consent\Models\ContactConsent;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Support\ConversationWindow;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * «Pedir permiso» de promociones desde el perfil y la bandeja (0.33.0, K12; cumplimiento.md §3.1): **la** regla de si
 * se le puede hacer la pregunta de `WhatsAppOptIn` a una persona que está escribiendo por WhatsApp. Solo con un chat de
 * WhatsApp con la ventana de 24 h abierta (lo que se envía es un mensaje de servicio con dos botones), nunca a quien ya
 * aceptó o se dio de baja hace poco (`WhatsAppOptIn::settled`), a quien dijo «No, gracias» en los últimos
 * `DECLINED_DAYS`, a quien no es un cliente (familia, equipo…: `ContactRelationship::contactAllowsMarketing`) ni dos
 * veces en `ASK_AGAIN_DAYS`. Los botones llevan `igr_optin:y|n:t{conversación}` (`ref`) y los atiende
 * `TeamOptInInbound`; cada paso deja su evento en la historia del chat (`ASKED`, `ANSWERED`).
 */
final class TeamOptIn
{
    public const ASKED = 'optin_asked';

    public const ANSWERED = 'optin_answered';

    public const ASK_AGAIN_DAYS = 7;

    public const DECLINED_DAYS = 90;

    public const AVAILABLE = 'available';

    /** Lo que puede responder `state()`: `available` o el motivo por el que no se ofrece. */
    public const STATES = [self::AVAILABLE, 'granted', 'revoked', 'declined', 'not_business', 'no_whatsapp', 'window_closed', 'asked_recently'];

    public const BUTTON = '/^'.WhatsAppOptIn::PREFIX.'([yn]):t([0-9A-Za-z]{26})$/';

    public static function ref(Conversation $conversation): string
    {
        return 't'.$conversation->id;
    }

    /**
     * @return array{y: bool, conversation: string}|null el toque de un botón de esta pregunta
     */
    public static function parse(mixed $payload): ?array
    {
        if (! is_string($payload) || preg_match(self::BUTTON, $payload, $m) !== 1) {
            return null;
        }

        return ['y' => $m[1] === 'y', 'conversation' => strtoupper($m[2])];
    }

    /** ¿Es un chat de WhatsApp con la ventana abierta (también en un número no oficial: escribió en las últimas 24 h)? */
    public static function windowOpen(Conversation $conversation, ?ChannelAccount $account, ?CarbonInterface $at = null): bool
    {
        if ($account === null || $account->channel !== Channel::WhatsApp) {
            return false;
        }
        $at = $at ?? CarbonImmutable::now();
        $last = $conversation->last_inbound_at;
        if ($last === null || $last->lessThan($at->copy()->subDay())) {
            return false;
        }

        return ConversationWindow::state(Channel::WhatsApp, $conversation->window_expires_at, $last, $at, $account->isUnofficial()) === ConversationWindow::OPEN;
    }

    /**
     * @return array{state: string, asked_at: string|null}
     */
    public static function state(Contact $contact, ?Conversation $conversation, ?CarbonInterface $at = null): array
    {
        $at = $at ?? CarbonImmutable::now();
        $consent = ContactConsent::query()->where('contact_id', $contact->id)->where('channel', 'whatsapp')->where('purpose', 'marketing')->first();
        if ($consent?->status === 'granted') {
            return ['state' => 'granted', 'asked_at' => null];
        }
        if (WhatsAppOptIn::settled($contact->id)) {
            return ['state' => 'revoked', 'asked_at' => null];
        }
        if (! ContactRelationship::contactAllowsMarketing($contact)) {
            return ['state' => 'not_business', 'asked_at' => null];
        }
        $conversations = Conversation::query()->where('contact_id', $contact->id)->pluck('id');
        $declined = ConversationEvent::query()->whereIn('conversation_id', $conversations)->where('kind', self::ANSWERED)
            ->where('created_at', '>=', $at->copy()->subDays(self::DECLINED_DAYS))->orderByDesc('id')->first();
        if ($declined !== null && ($declined->data['answer'] ?? null) === 'no') {
            return ['state' => 'declined', 'asked_at' => null];
        }
        $asked = ConversationEvent::query()->whereIn('conversation_id', $conversations)->where('kind', self::ASKED)
            ->where('created_at', '>=', $at->copy()->subDays(self::ASK_AGAIN_DAYS))->max('created_at');
        if ($asked !== null) {
            return ['state' => 'asked_recently', 'asked_at' => CarbonImmutable::parse((string) $asked, 'UTC')->toIso8601String()];
        }
        if ($conversation === null) {
            return ['state' => 'no_whatsapp', 'asked_at' => null];
        }
        if (! self::windowOpen($conversation, ChannelAccount::query()->find($conversation->channel_account_id), $at)) {
            return ['state' => 'window_closed', 'asked_at' => null];
        }

        return ['state' => self::AVAILABLE, 'asked_at' => null];
    }
}
