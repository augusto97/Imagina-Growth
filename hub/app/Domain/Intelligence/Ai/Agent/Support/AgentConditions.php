<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Intelligence\Ai\Agent\Tools\IdentityGate;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use Carbon\CarbonImmutable;

/**
 * Guías con condición (0.17.0, inteligencia.md §6.14): una sección de las instrucciones o un procedimiento puede aplicar
 * solo dentro o fuera del horario de atención, solo en ciertos canales, solo con clientes nuevos o que ya compraron, o
 * solo con quienes llegan de un anuncio (clic a WhatsApp: `ctwa_clid` o el `referral` de Messenger e Instagram).
 *
 * El system lleva todo, cada cosa con su condición en palabras (`describe`): así sigue estable por espacio de trabajo y en
 * la caché. Lo que aplica ahora lo dice el contexto del turno (`AgentContext`, con `situation` y `matches`).
 *
 * Forma guardada: `{hours: any|open|closed, channels: list<whatsapp|messenger|instagram|web>, customer: any|new|returning,
 * source: any|ad}`; `channels` vacío = todos.
 */
final class AgentConditions
{
    public const HOURS = ['any', 'open', 'closed'];

    public const CUSTOMER = ['any', 'new', 'returning'];

    /** Canales donde atiende el agente. */
    public const CHANNELS = ['whatsapp', 'messenger', 'instagram', 'web'];

    /** De dónde llegó: de cualquier lado o de un anuncio (0.17.0, #31). */
    public const SOURCE = ['any', 'ad'];

    public const ALWAYS = ['hours' => 'any', 'channels' => [], 'customer' => 'any', 'source' => 'any'];

    /** Cuántos días cuenta un anuncio: quien llegó de uno hace más ya es una conversación de siempre. */
    public const AD_DAYS = 7;

    /**
     * Lo guardado (o lo que llegó de la API) en su forma limpia; lo desconocido cae a «siempre».
     *
     * @return array{hours: string, channels: list<string>, customer: string, source: string}
     */
    public static function normalize(mixed $value): array
    {
        $value = is_array($value) ? $value : [];
        $hours = in_array($value['hours'] ?? null, self::HOURS, true) ? (string) $value['hours'] : 'any';
        $customer = in_array($value['customer'] ?? null, self::CUSTOMER, true) ? (string) $value['customer'] : 'any';
        $source = in_array($value['source'] ?? null, self::SOURCE, true) ? (string) $value['source'] : 'any';
        $channels = array_values(array_intersect(self::CHANNELS, array_map('strval', (array) ($value['channels'] ?? []))));
        // Todos los canales marcados es lo mismo que ninguno: siempre.
        if (count($channels) === count(self::CHANNELS)) {
            $channels = [];
        }

        return ['hours' => $hours, 'channels' => $channels, 'customer' => $customer, 'source' => $source];
    }

    /** @param  array<string, mixed>|null  $conditions */
    public static function isAlways(?array $conditions): bool
    {
        return self::normalize($conditions) === self::ALWAYS;
    }

    /**
     * La condición en palabras para el system («Solo fuera del horario de atención y con clientes nuevos»), o '' si
     * aplica siempre.
     *
     * @param  array<string, mixed>|null  $conditions
     */
    public static function describe(?array $conditions): string
    {
        $c = self::normalize($conditions);
        $parts = [];
        if ($c['hours'] !== 'any') {
            $parts[] = $c['hours'] === 'open' ? 'dentro del horario de atención' : 'fuera del horario de atención';
        }
        if ($c['channels'] !== []) {
            $names = array_map(fn (string $ch) => Channel::from($ch)->label(), $c['channels']);
            $parts[] = 'por '.self::join($names, 'o');
        }
        if ($c['customer'] !== 'any') {
            $parts[] = $c['customer'] === 'new' ? 'con clientes nuevos (sin compras ni conversaciones antes)' : 'con clientes que ya compraron o ya escribieron antes';
        }
        if ($c['source'] === 'ad') {
            $parts[] = 'con quienes llegan de un anuncio';
        }

        return $parts === [] ? '' : 'Solo '.self::join($parts, 'y');
    }

    /**
     * Lo que pasa en este turno: si el negocio está en horario, el canal, si la persona es nueva o ya es cliente y si
     * llegó de un anuncio. La prueba del panel puede fijarlo (`$override`) para ver cómo responde en otra situación.
     *
     * @param  array<string, mixed>|null  $override
     * @return array{hours: string, channel: string, customer: string, source: string}
     */
    public static function situation(AgentRun $run, Channel $channel, ?CarbonImmutable $now = null, ?array $override = null): array
    {
        $override ??= [];
        $hours = in_array($override['hours'] ?? null, ['open', 'closed'], true)
            ? (string) $override['hours']
            : (AgentAttention::outOfHours($run->workspace, $run->settings, $now) ? 'closed' : 'open');
        $channelKey = in_array($override['channel'] ?? null, self::CHANNELS, true) ? (string) $override['channel'] : $channel->value;
        if (in_array($override['customer'] ?? null, ['new', 'returning'], true)) {
            $customer = (string) $override['customer'];
        } elseif ($run->isTest || IdentityGate::hidden($run)) {
            $customer = 'new'; // sin comprobar quién es (0.90.0), lo que compró esa persona no se dice
        } elseif ($run->conversation !== null) {
            $customer = AgentAttention::isNewContact($run->contact, $run->conversation) ? 'new' : 'returning';
        } else {
            $customer = (int) ($run->contact?->getAttribute('orders_count') ?? 0) > 0 ? 'returning' : 'new';
        }

        $source = match (true) {
            in_array($override['source'] ?? null, ['ad', 'other'], true) => (string) $override['source'],
            $run->isTest || $run->conversation === null => 'other',
            default => self::cameFromAd($run->conversation, $now) ? 'ad' : 'other',
        };

        return ['hours' => $hours, 'channel' => $channelKey, 'customer' => $customer, 'source' => $source];
    }

    /**
     * ¿La persona llegó de un anuncio en los últimos días? Un clic a WhatsApp trae `ctwa_clid`; Messenger e Instagram
     * traen el `referral` del anuncio (una respuesta a una historia no es un anuncio), igual que el panel del chat.
     */
    public static function cameFromAd(Conversation $conversation, ?CarbonImmutable $now = null): bool
    {
        $since = ($now ?? CarbonImmutable::now())->subDays(self::AD_DAYS);
        foreach (Message::query()->where('conversation_id', $conversation->id)->where('direction', 'in')->where('created_at', '>=', $since)
            ->latest('created_at')->limit(30)->get(['id', 'payload']) as $message) {
            $payload = (array) $message->payload;
            if (isset($payload['ctwa_clid']) || (isset($payload['referral_source']) && $payload['referral_source'] !== 'story')) {
                return true;
            }
        }

        return false;
    }

    /**
     * ¿La condición se cumple en esta situación?
     *
     * @param  array<string, mixed>|null  $conditions
     * @param  array{hours: string, channel: string, customer: string, source?: string}  $situation
     */
    public static function matches(?array $conditions, array $situation): bool
    {
        $c = self::normalize($conditions);

        return ($c['hours'] === 'any' || $c['hours'] === $situation['hours'])
            && ($c['channels'] === [] || in_array($situation['channel'], $c['channels'], true))
            && ($c['customer'] === 'any' || $c['customer'] === $situation['customer'])
            && ($c['source'] === 'any' || ($situation['source'] ?? 'other') === 'ad');
    }

    /**
     * La situación en palabras para el contexto del turno.
     *
     * @param  array{hours: string, channel: string, customer: string, source?: string}  $situation
     */
    public static function situationText(array $situation): string
    {
        return ($situation['hours'] === 'open' ? 'dentro del horario de atención' : 'fuera del horario de atención')
            .', '.($situation['customer'] === 'new' ? 'cliente nuevo' : 'cliente que ya compró o ya escribió antes')
            .(($situation['source'] ?? 'other') === 'ad' ? ', llegó de un anuncio' : '');
    }

    /** @param  list<string>  $items */
    private static function join(array $items, string $last): string
    {
        if (count($items) <= 1) {
            return (string) ($items[0] ?? '');
        }
        $tail = array_pop($items);

        return implode(', ', $items).' '.$last.' '.$tail;
    }
}
