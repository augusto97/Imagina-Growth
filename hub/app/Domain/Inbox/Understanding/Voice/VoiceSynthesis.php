<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Understanding\Voice;

use Illuminate\Support\Facades\Cache;

/**
 * Las reglas de la voz del agente que no dependen del motor (0.24.0, docs/diseno/voz.md §3.1 y §3.2): qué motor rige,
 * la voz y la velocidad, los formatos y el cupo diario por espacio de trabajo. Todo se lee en cada llamada: los ajustes
 * de Plataforma → Ajustes → IA cambian en caliente.
 */
final class VoiceSynthesis
{
    public const ENGINES = ['off', 'local', 'api'];

    /** Formato → tipo del archivo: `ogg_opus` para las notas de voz de WhatsApp, `m4a` para la web y los demás canales. */
    public const FORMATS = ['ogg_opus' => 'audio/ogg', 'm4a' => 'audio/mp4'];

    /** Las velocidades que se ofrecen en el estudio (un poco más lenta, normal, un poco más rápida). */
    public const SPEEDS = [0.9, 1.0, 1.1];

    public const MIN_SPEED = 0.8;

    public const MAX_SPEED = 1.25;

    public static function engine(): string
    {
        $engine = (string) config('igr-ai.voice.engine', 'local');

        return in_array($engine, self::ENGINES, true) ? $engine : 'off';
    }

    public static function enabled(): bool
    {
        return self::engine() !== 'off';
    }

    /** La voz de la plataforma (la que usa un agente que no eligió otra). */
    public static function defaultVoice(): string
    {
        $voice = trim((string) config('igr-ai.voice.default', ''));

        return preg_match('/^[A-Za-z0-9._-]{1,40}$/', $voice) === 1 ? $voice : '';
    }

    public static function speed(float $speed): float
    {
        return round(min(self::MAX_SPEED, max(self::MIN_SPEED, $speed)), 2);
    }

    public static function maxChars(): int
    {
        return max(100, min(1500, (int) config('igr-ai.voice.max_chars', 600)));
    }

    public static function timeout(): int
    {
        return max(5, (int) config('igr-ai.voice.timeout', 20));
    }

    /**
     * Cupo diario por espacio de trabajo (`igr-ai.voice.daily_limit`, 0 = sin tope; Redis `ws:{id}:voice:{día}`). Cuenta
     * al reservar: un intento que falla también gasta (protege la CPU del servidor y la cuenta del proveedor).
     */
    public static function reserve(string $workspaceId): bool
    {
        $limit = (int) config('igr-ai.voice.daily_limit', 300);
        if ($limit <= 0) {
            return true;
        }
        $counter = self::counter($workspaceId);
        Cache::add($counter, 0, now()->addDays(2));

        return (int) Cache::increment($counter) <= $limit;
    }

    public static function usedToday(string $workspaceId): int
    {
        return (int) Cache::get(self::counter($workspaceId), 0);
    }

    private static function counter(string $workspaceId): string
    {
        return 'ws:'.$workspaceId.':voice:'.now()->format('Ymd');
    }
}
