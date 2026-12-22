<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Support;

use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * **La** regla de la ventana gratis de los anuncios de clic a WhatsApp (0.45.0, modulos.md M07 y M11): quien escribe
 * desde un anuncio (el entrante trae `ctwa_clid`) le da al negocio `REPLY_HOURS` horas para responder; si responde a
 * tiempo, Meta no cobra los mensajes (plantillas incluidas) durante `hours()` horas desde esa respuesta. Solo en el
 * número oficial (`meta_cloud`): Imagina Whats y Zender no pasan por la tarifa de Meta.
 *
 * La ventana de 24 h para escribir texto libre sigue igual (`ConversationWindow`): pasadas las 24 h, solo plantillas,
 * que en esta ventana tampoco cuestan. La guardan `conversations.ad_entry_at` (`entered`, desde `InboundHandler`) y
 * `ad_free_until` (`replied`, desde `SendMessageJob` cuando la primera respuesta sale). Meta la deja abierta **hasta** 7
 * días (`igr-messaging.meta.free_entry_hours`); si cobra un mensaje que aquí salía gratis, su aviso la cierra (`charged`).
 */
final class AdFreeWindow
{
    public const REPLY_HOURS = 24;

    public const PROVIDER = 'meta_cloud';

    public static function hours(): int
    {
        return max(self::REPLY_HOURS, min(24 * 7, (int) config('igr-messaging.meta.free_entry_hours', 168)));
    }

    /** ¿Se aplica a este número? Solo WhatsApp oficial. */
    public static function appliesTo(?ChannelAccount $account): bool
    {
        return $account !== null && $account->channel === Channel::WhatsApp && $account->provider === self::PROVIDER;
    }

    /**
     * Llegó un entrante de un anuncio de clic a WhatsApp: empieza a contar el plazo para responder, salvo que ya haya
     * una ventana gratis en curso (no se alarga ni se reinicia con otro clic).
     */
    public static function entered(Conversation $conversation, ChannelAccount $account, Message $inbound): void
    {
        if (! self::appliesTo($account) || ! isset(((array) $inbound->payload)['ctwa_clid'])) {
            return;
        }
        $at = CarbonImmutable::instance($inbound->queued_at ?? $inbound->created_at ?? now());
        if ($conversation->ad_free_until !== null && $conversation->ad_free_until->greaterThan($at)) {
            return;
        }
        $conversation->forceFill(['ad_entry_at' => $at, 'ad_free_until' => null])->save();
    }

    /** Salió un mensaje del negocio: si es la primera respuesta a tiempo, abre la ventana gratis desde ahora. */
    public static function replied(Message $message, ?CarbonInterface $at = null): void
    {
        if ($message->direction !== 'out' || $message->provider !== self::PROVIDER || $message->contact_id === null) {
            return;
        }
        $at = CarbonImmutable::instance($at ?? $message->sent_at ?? now());
        $conversation = Conversation::query()->where('workspace_id', $message->workspace_id)
            ->where('channel_account_id', $message->channel_account_id)->where('contact_id', $message->contact_id)
            ->whereNotNull('ad_entry_at')->whereNull('ad_free_until')->first();
        if ($conversation === null || $conversation->ad_entry_at === null || $at->greaterThan($conversation->ad_entry_at->copy()->addHours(self::REPLY_HOURS))) {
            return;
        }
        $conversation->forceFill(['ad_free_until' => $at->addHours(self::hours())])->save();
    }

    /**
     * Meta cobró un mensaje que contábamos como gratis (0.73.0, `pricing.type = regular` en su estado): la ventana ya no
     * está abierta. Se cierra ahí, para no prometer «gratis» en el chat ni mandar otra plantilla que sí cuesta.
     */
    public static function charged(Message $message): void
    {
        if ($message->direction !== 'out' || $message->provider !== self::PROVIDER || $message->contact_id === null) {
            return;
        }
        $at = CarbonImmutable::instance($message->sent_at ?? $message->created_at ?? now());
        Conversation::query()->where('workspace_id', $message->workspace_id)->where('channel_account_id', $message->channel_account_id)
            ->where('contact_id', $message->contact_id)->where('ad_free_until', '>', $at)->update(['ad_free_until' => $at]);
    }

    /** ¿Un mensaje que sale ahora en este chat es gratis por el anuncio? (también la primera respuesta, que la abre) */
    public static function covers(?Conversation $conversation, ?CarbonInterface $at = null): bool
    {
        if ($conversation === null) {
            return false;
        }
        $at = CarbonImmutable::instance($at ?? now());
        if ($conversation->ad_free_until !== null) {
            return $conversation->ad_free_until->greaterThan($at);
        }

        return $conversation->ad_entry_at !== null && $at->lessThanOrEqualTo($conversation->ad_entry_at->copy()->addHours(self::REPLY_HOURS));
    }

    /** Hasta cuándo es gratis (la ventana ya abierta), o null. */
    public static function freeUntil(?Conversation $conversation, ?CarbonInterface $at = null): ?CarbonImmutable
    {
        $at = CarbonImmutable::instance($at ?? now());
        $until = $conversation?->ad_free_until;

        return $until !== null && $until->greaterThan($at) ? CarbonImmutable::instance($until) : null;
    }

    /**
     * Lo que ve la bandeja: `free_until` con la ventana abierta, o `reply_by` (hasta cuándo responder para abrirla) si
     * llegó de un anuncio y nadie ha respondido; null si no aplica.
     *
     * @return array{free_until: string|null, reply_by: string|null, hours: int}|null
     */
    public static function state(?Conversation $conversation, ?CarbonInterface $at = null): ?array
    {
        if ($conversation === null || $conversation->ad_entry_at === null) {
            return null;
        }
        $at = CarbonImmutable::instance($at ?? now());
        $free = self::freeUntil($conversation, $at);
        if ($free !== null) {
            return ['free_until' => $free->toIso8601String(), 'reply_by' => null, 'hours' => self::hours()];
        }
        $replyBy = CarbonImmutable::instance($conversation->ad_entry_at)->addHours(self::REPLY_HOURS);
        if ($conversation->ad_free_until === null && $replyBy->greaterThan($at)) {
            return ['free_until' => null, 'reply_by' => $replyBy->toIso8601String(), 'hours' => self::hours()];
        }

        return null;
    }
}
