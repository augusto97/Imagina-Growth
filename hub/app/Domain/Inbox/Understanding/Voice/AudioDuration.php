<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Understanding\Voice;

/**
 * Cuánto dura un audio generado sin decodificarlo (0.24.0): un proveedor externo no lo dice. OGG/Opus por la posición
 * de la última página (a 48 kHz, menos el pre-skip de `OpusHead`) y AAC en ADTS contando sus cuadros. Si no se puede
 * leer, se estima por el largo del texto (unos 15 caracteres por segundo a velocidad normal).
 */
final class AudioDuration
{
    private const ADTS_RATES = [96000, 88200, 64000, 48000, 44100, 32000, 24000, 22050, 16000, 12000, 11025, 8000, 7350];

    public static function of(string $bytes, string $mime, string $text = '', float $speed = 1.0): float
    {
        $seconds = match (true) {
            str_contains($mime, 'ogg') => self::ogg($bytes),
            str_contains($mime, 'aac') => self::adts($bytes),
            default => null,
        };

        return round($seconds ?? self::estimate($text, $speed), 1);
    }

    public static function estimate(string $text, float $speed = 1.0): float
    {
        return max(1.0, mb_strlen(trim($text)) / 15 / max(0.5, $speed));
    }

    public static function ogg(string $bytes): ?float
    {
        $head = strpos($bytes, 'OpusHead');
        $last = strrpos($bytes, 'OggS');
        if ($head === false || $last === false || strlen($bytes) < $last + 14 || strlen($bytes) < $head + 12) {
            return null;
        }
        $granule = unpack('P', substr($bytes, $last + 6, 8));
        $preSkip = unpack('v', substr($bytes, $head + 10, 2));
        if (! is_array($granule) || ! is_array($preSkip)) {
            return null;
        }
        $samples = (int) $granule[1] - (int) $preSkip[1];

        return $samples > 0 ? $samples / 48000 : null;
    }

    public static function adts(string $bytes): ?float
    {
        $length = strlen($bytes);
        $samples = 0;
        $rate = 0;
        for ($i = 0; $i + 7 <= $length;) {
            if (ord($bytes[$i]) !== 0xFF || (ord($bytes[$i + 1]) & 0xF6) !== 0xF0) {
                return null;
            }
            $rate = self::ADTS_RATES[(ord($bytes[$i + 2]) >> 2) & 0x0F] ?? 0;
            $frame = ((ord($bytes[$i + 3]) & 0x03) << 11) | (ord($bytes[$i + 4]) << 3) | ((ord($bytes[$i + 5]) & 0xE0) >> 5);
            if ($frame < 7 || $rate === 0) {
                return null;
            }
            $samples += 1024 * ((ord($bytes[$i + 6]) & 0x03) + 1);
            $i += $frame;
        }

        return $rate > 0 && $samples > 0 ? $samples / $rate : null;
    }
}
