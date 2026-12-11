<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Support;

use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Support\AgentAttention;
use App\Domain\Intelligence\Ai\Support\AiAvailability;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Holidays\Holidays;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Bienvenida y ausencia sin IA (0.32.0, revisión de módulos C10, modulos.md M11): cuando la IA no va a responder un
 * chat (apagada, solo sugiere, atiende solo fuera del horario o se quedó sin servicio), el cliente recibe una respuesta
 * automática según el horario del equipo: la **bienvenida** en horario («Te respondemos en unos 30 minutos») y la
 * **ausencia** fuera de él o en un festivo («Te respondemos mañana a las 8:00 a. m.»). Es **la** regla: qué se manda,
 * cuándo y con qué texto. Se guarda en `workspaces.settings.inbox.auto_reply` y nunca responde dos veces: ni si la IA va a
 * responder, ni a una ráfaga del cliente, ni más de una vez cada `GAP_HOURS` en el mismo chat.
 */
final class AutoReply
{
    public const KINDS = ['welcome', 'away'];

    public const TEXT_MAX = 600;

    public const MINUTES_MIN = 5;

    public const MINUTES_MAX = 1440;

    public const DEFAULT_MINUTES = 30;

    /** Una respuesta automática por chat en este rato: si el cliente vuelve a escribir, no se repite el saludo. */
    public const GAP_HOURS = 12;

    /** El actor del evento `message` de lo que sale solo (la bandeja lo pinta como «Respuesta automática»). */
    public const ACTOR = 'auto';

    /**
     * El principio de la clave de idempotencia de lo que sale solo (`auto:{chat}:{mensaje}`): con esto lo dejan fuera
     * quienes buscan lo que respondió una persona (el agente, el aprendizaje, la primera respuesta de un lead).
     */
    public const KEY_PREFIX = 'auto:';

    /** Los chats en los que tiene sentido (el correo y el SMS no). */
    public const CHANNELS = ['whatsapp', 'messenger', 'instagram', 'web'];

    /**
     * Lo guardado, con los valores de fábrica: apagadas, sin texto propio (el de fábrica) y 30 minutos.
     *
     * @return array{welcome: array{enabled: bool, text: string|null}, away: array{enabled: bool, text: string|null}, reply_minutes: int}
     */
    public static function of(Workspace $workspace): array
    {
        return self::normalize((array) ($workspace->setting('inbox.auto_reply') ?? []));
    }

    /**
     * @param  array<string, mixed>  $value
     * @return array{welcome: array{enabled: bool, text: string|null}, away: array{enabled: bool, text: string|null}, reply_minutes: int}
     */
    public static function normalize(array $value): array
    {
        $part = function (mixed $v): array {
            $v = is_array($v) ? $v : [];
            $text = is_string($v['text'] ?? null) ? trim(mb_substr($v['text'], 0, self::TEXT_MAX)) : '';

            return ['enabled' => ($v['enabled'] ?? false) === true, 'text' => $text !== '' ? $text : null];
        };
        $minutes = is_numeric($value['reply_minutes'] ?? null) ? (int) $value['reply_minutes'] : self::DEFAULT_MINUTES;

        return ['welcome' => $part($value['welcome'] ?? null), 'away' => $part($value['away'] ?? null), 'reply_minutes' => max(self::MINUTES_MIN, min(self::MINUTES_MAX, $minutes))];
    }

    public static function defaultText(string $kind): string
    {
        return $kind === 'away'
            ? __('¡Hola! Gracias por escribirnos. En este momento estamos fuera de horario: te respondemos {{regreso}}.')
            : __('¡Hola! Gracias por escribirnos. Te respondemos en {{tiempo}}.');
    }

    /**
     * Qué mandar ahora a este chat (`welcome`, `away`) o null. `$aiDelay` es lo que dijo `AgentAttention::delay` para
     * este mensaje: si la IA lo va a responder sola (y tiene servicio), no sale nada.
     */
    public static function due(Workspace $workspace, Conversation $conversation, AgentSettings $settings, ?int $aiDelay, ?CarbonInterface $now = null): ?string
    {
        $rules = self::of($workspace);
        if (! $rules['welcome']['enabled'] && ! $rules['away']['enabled']) {
            return null;
        }
        $channel = ChannelAccount::query()->whereKey($conversation->channel_account_id)->value('channel');
        $channel = $channel instanceof Channel ? $channel->value : (string) $channel;
        if (! in_array($channel, self::CHANNELS, true)) {
            return null;
        }
        if ($aiDelay !== null && $conversation->ai_mode === 'auto' && app(AiAvailability::class)->reason($workspace->id) === null) {
            return null;
        }
        $now = CarbonImmutable::instance($now ?? now());
        $recent = ConversationEvent::query()->where('conversation_id', $conversation->id)->where('kind', 'message')->where('actor', self::ACTOR)
            ->where('created_at', '>=', $now->subHours(self::GAP_HOURS))->exists();
        if ($recent) {
            return null;
        }
        $kind = AgentAttention::outOfHours($workspace, $settings, $now) ? 'away' : 'welcome';

        return $rules[$kind]['enabled'] ? $kind : null;
    }

    /** El texto que sale: el propio o el de fábrica, con `{{tiempo}}` y `{{regreso}}` en palabras. */
    public static function text(Workspace $workspace, AgentSettings $settings, string $kind, ?CarbonInterface $now = null): string
    {
        $rules = self::of($workspace);
        $template = ($rules[$kind === 'away' ? 'away' : 'welcome']['text'] ?? null) ?? self::defaultText($kind);

        $text = strtr($template, [
            '{{tiempo}}' => self::waitWords($rules['reply_minutes']),
            '{{regreso}}' => self::backWords($workspace, $settings, $now),
        ]);

        // «… a las 8:00 a. m..»: el punto de la hora ya cierra la frase.
        return (string) preg_replace('/\b([ap])\. m\.\./u', '$1. m.', $text);
    }

    /** «unos 30 minutos», «una hora», «unas 3 horas», «un día». */
    public static function waitWords(int $minutes): string
    {
        if ($minutes < 60) {
            return __('unos :count minutos', ['count' => $minutes]);
        }
        if ($minutes >= self::MINUTES_MAX) {
            return __('un día');
        }
        $hours = (int) round($minutes / 60);

        return $hours <= 1 ? __('una hora') : __('unas :count horas', ['count' => $hours]);
    }

    /** Cuándo vuelve el equipo: «hoy a las 8:00 a. m.», «mañana a las 8:00 a. m.», «el lunes a las 8:00 a. m.». */
    public static function backWords(Workspace $workspace, AgentSettings $settings, ?CarbonInterface $now = null): string
    {
        $zone = $workspace->timezone ?: 'America/Bogota';
        $local = CarbonImmutable::instance($now ?? now())->setTimezone($zone);
        $open = self::nextOpening($workspace, $settings, $local);
        if ($open === null) {
            return __('lo antes posible');
        }
        $time = $open->format('g:i').' '.($open->hour < 12 ? __('a. m.') : __('p. m.'));
        $days = (int) $local->startOfDay()->diffInDays($open->startOfDay());

        return match (true) {
            $days === 0 => __('hoy a las :time', ['time' => $time]),
            $days === 1 => __('mañana a las :time', ['time' => $time]),
            $days < 7 => __('el :day a las :time', ['day' => self::dayName($open->dayOfWeekIso), 'time' => $time]),
            default => __('el :date a las :time', ['date' => $open->format('j/n'), 'time' => $time]),
        };
    }

    /** La próxima apertura del equipo en la hora del negocio (sin festivos), o null si no tiene días de atención. */
    public static function nextOpening(Workspace $workspace, AgentSettings $settings, CarbonInterface $now): ?CarbonImmutable
    {
        $hours = AgentAttention::teamHours($workspace, $settings);
        $local = CarbonImmutable::instance($now)->setTimezone($workspace->timezone ?: 'America/Bogota');
        $country = (string) ($workspace->country ?: 'CO');
        [$h, $m] = array_map('intval', explode(':', $hours['start']));
        for ($i = 0; $i < 21; $i++) {
            $day = $local->startOfDay()->addDays($i);
            if (! in_array($day->dayOfWeekIso, $hours['days'], true) || Holidays::isHoliday($country, $day)) {
                continue;
            }
            $open = $day->setTime($h, $m);
            if ($open->greaterThan($local)) {
                return $open;
            }
        }

        return null;
    }

    private static function dayName(int $iso): string
    {
        return match ($iso) {
            1 => __('lunes'), 2 => __('martes'), 3 => __('miércoles'), 4 => __('jueves'), 5 => __('viernes'), 6 => __('sábado'), default => __('domingo'),
        };
    }
}
