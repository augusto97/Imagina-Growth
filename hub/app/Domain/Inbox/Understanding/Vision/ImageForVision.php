<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Understanding\Vision;

/**
 * Deja una foto lista para la visión (0.16.0): Claude aprovecha hasta 1568 px por lado, así que una foto más grande se
 * achica (JPEG 85, sin metadatos) para gastar menos tokens y no pasar del tope de bytes. Sin GD o si GD no la abre, va
 * tal cual si cabe. null si no cabe ni achicada.
 */
final class ImageForVision
{
    public const MAX_SIDE = 1568;

    /** @return array{0: string, 1: string}|null [bytes, mime] */
    public static function prepare(string $bytes, string $mime, int $maxBytes): ?array
    {
        $size = @getimagesizefromstring($bytes);
        $width = is_array($size) ? (int) $size[0] : 0;
        $height = is_array($size) ? (int) $size[1] : 0;
        $tooBig = max($width, $height) > self::MAX_SIDE;
        if (! $tooBig && strlen($bytes) <= $maxBytes) {
            return [$bytes, $mime];
        }
        if (! function_exists('imagecreatefromstring') || $width === 0 || $height === 0) {
            return strlen($bytes) <= $maxBytes ? [$bytes, $mime] : null;
        }
        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            return strlen($bytes) <= $maxBytes ? [$bytes, $mime] : null;
        }
        $scale = min(1.0, self::MAX_SIDE / max($width, $height));
        $resized = imagescale($image, max(1, (int) round($width * $scale)), max(1, (int) round($height * $scale)), IMG_BICUBIC);
        imagedestroy($image);
        if ($resized === false) {
            return null;
        }
        ob_start();
        imagejpeg($resized, null, 85);
        $out = (string) ob_get_clean();
        imagedestroy($resized);

        return $out !== '' && strlen($out) <= $maxBytes ? [$out, 'image/jpeg'] : null;
    }
}
