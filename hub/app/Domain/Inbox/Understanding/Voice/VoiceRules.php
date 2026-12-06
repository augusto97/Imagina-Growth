<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Understanding\Voice;

/**
 * Cómo usa la voz un agente (0.24.0, docs/diseno/voz.md §3.1), con los valores por defecto: `ai_agent_settings.voice`
 * (y, desde la 0.23.0, lo que cada agente personaliza) pasa por aquí antes de usarse.
 *
 * - `mode`: `off` (nunca) o `mirror` (con voz solo a quien mandó una nota de voz); `off` por defecto.
 * - `voice`: clave del catálogo; vacío = la de la plataforma (`VoiceSynthesis::defaultVoice`).
 * - `speed`: 0,9 · 1 · 1,1.
 * - `also_text`: `auto` (por escrito también cuando hay enlaces, precios, listas o botones), `always` o `never`.
 * - `web`: `off` o `button` («🔊 Escuchar» en cada respuesta del chat de la web).
 */
final class VoiceRules
{
    public const MODES = ['off', 'mirror'];

    public const WEB = ['off', 'button'];

    public const VOICE_KEY = '/^[A-Za-z0-9._-]{1,40}$/';

    /** @return array{mode: string, voice: string, speed: float, also_text: string, web: string} */
    public static function normalize(mixed $saved): array
    {
        $v = is_array($saved) ? $saved : [];
        $voice = is_string($v['voice'] ?? null) && preg_match(self::VOICE_KEY, $v['voice']) === 1 ? $v['voice'] : '';
        $speed = is_numeric($v['speed'] ?? null) ? (float) $v['speed'] : 1.0;

        return [
            'mode' => in_array($v['mode'] ?? null, self::MODES, true) ? (string) $v['mode'] : 'off',
            'voice' => $voice,
            'speed' => in_array($speed, VoiceSynthesis::SPEEDS, true) ? $speed : 1.0,
            'also_text' => in_array($v['also_text'] ?? null, SpeechText::ALSO_TEXT, true) ? (string) $v['also_text'] : 'auto',
            'web' => in_array($v['web'] ?? null, self::WEB, true) ? (string) $v['web'] : 'off',
        ];
    }
}
