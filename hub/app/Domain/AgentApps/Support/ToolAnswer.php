<?php

declare(strict_types=1);

namespace App\Domain\AgentApps\Support;

use App\Domain\AgentApps\Models\AgentApp;
use App\Domain\Intelligence\Ai\Support\UntrustedText;
use Illuminate\Support\Str;

/**
 * Lo que contestó una herramienta, listo para la IA (0.90.0, docs/diseno/conexiones-abiertas.md §4): sus datos, limpios y en 8 KB como mucho, sin
 * imágenes ni archivos y sin la clave de la app si la repite. Es un dato, nunca una orden: además pasa por `UntrustedResults` como todo lo demás.
 */
final class ToolAnswer
{
    private const DEPTH_MAX = 8;

    private const SAID_MAX = 400;

    /** Lo que se recorta, de menos a más, hasta que quepa: letras por texto y cosas por lista. */
    private const CUTS = [[2000, 50], [800, 25], [400, 15], [200, 8], [120, 4]];

    /**
     * @param  array<string, mixed>  $values
     * @param  bool  $media  mandó también una imagen o un archivo, que no pasa
     * @param  bool  $cut  mandó más de lo que cabe
     * @param  list<string>  $orders  lo que traía para darle órdenes a la IA, que ya se quitó: hay que avisarlo (`HiddenOrders`)
     */
    private function __construct(public readonly bool $ok, public readonly array $values, public readonly bool $media, public readonly bool $cut, public readonly array $orders) {}

    /** @param  array<string, mixed>  $result  el resultado de `tools/call` tal cual */
    public static function read(AgentApp $app, array $result): self
    {
        $texts = [];
        $media = false;
        foreach (is_array($result['content'] ?? null) ? $result['content'] : [] as $block) {
            if (is_array($block) && ($block['type'] ?? null) === 'text' && is_string($block['text'] ?? null)) {
                $texts[] = $block['text'];
            } elseif (is_array($block)) {
                $media = true;
            }
        }
        $text = trim(implode("\n", $texts));
        $ok = ($result['isError'] ?? false) !== true;
        $data = $ok && is_array($result['structuredContent'] ?? null) && $result['structuredContent'] !== [] ? $result['structuredContent'] : null;
        if ($data === null) {
            $decoded = str_starts_with($text, '{') || str_starts_with($text, '[') ? json_decode($text, true) : null;
            $data = is_array($decoded) ? $decoded : ($text !== '' ? [(string) __('respuesta') => $text] : []);
        }
        $data = array_is_list($data) && $data !== [] ? [(string) __('resultados') => $data] : $data;
        $orders = [];
        $clean = (array) UntrustedText::data(self::without($data, $app->secretTexts()), $orders);
        [$values, $cut] = self::fit($clean, max(256, (int) config('igr-ai.apps.max_answer_bytes', 8 * 1024)));

        return new self($ok, $values, $media, $cut, array_column($orders, 'text'));
    }

    /** Un texto suelto de la app (el de un error), en una línea, limpio y sin su clave. */
    public static function line(AgentApp $app, string $text): string
    {
        return UntrustedText::line((string) self::without($text, $app->secretTexts()), self::SAID_MAX);
    }

    /** Lo que dijo la app al contestar que no, en una línea y para una persona. */
    public function said(): string
    {
        $text = [];
        $values = $this->values;
        array_walk_recursive($values, function (mixed $value) use (&$text): void {
            if (is_scalar($value) && ! is_bool($value)) {
                $text[] = (string) $value;
            }
        });

        return UntrustedText::line(implode('. ', $text), self::SAID_MAX);
    }

    /**
     * Sin nada de lo que nos deja entrar a esa app: hay apps que repiten en un error lo que uno les mandó.
     *
     * @param  list<string>  $secrets
     */
    public static function without(mixed $data, array $secrets): mixed
    {
        if (is_string($data)) {
            return $secrets === [] ? $data : str_replace($secrets, '•••', $data);
        }
        if (! is_array($data)) {
            return $data;
        }
        $out = [];
        foreach ($data as $key => $value) {
            $out[is_string($key) ? self::without($key, $secrets) : $key] = self::without($value, $secrets);
        }

        return $out;
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array{0: array<array-key, mixed>, 1: bool} los datos que caben y si hubo que recortar
     */
    private static function fit(array $data, int $max): array
    {
        $size = fn (array $d): int => strlen((string) json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR));
        $cut = false;
        $small = self::trim($data, self::CUTS[0][0], PHP_INT_MAX, 0, $cut);
        foreach ([[self::CUTS[0][0], PHP_INT_MAX], ...self::CUTS] as [$letters, $items]) {
            $cut = false;
            $small = self::trim($data, $letters, $items, 0, $cut);
            if ($size($small) <= $max) {
                return [$small, $cut];
            }
        }

        return [[(string) __('respuesta') => mb_strcut((string) json_encode($small, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR), 0, (int) ($max * 0.7))], true];
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    private static function trim(array $data, int $letters, int $items, int $depth, bool &$cut): array
    {
        $list = array_is_list($data);
        $out = [];
        foreach ($data as $key => $value) {
            if ($list && count($out) >= $items) {
                $out[] = (string) __('…y :count más', ['count' => count($data) - $items]);
                $cut = true;
                break;
            }
            if (is_string($value) && mb_strlen($value) > $letters) {
                $cut = true;
                $value = Str::limit($value, $letters, '…');
            } elseif (is_array($value)) {
                if ($depth >= self::DEPTH_MAX) {
                    $cut = true;

                    continue;
                }
                $value = self::trim($value, $letters, $items, $depth + 1, $cut);
            }
            // Lo vacío no le dice nada a nadie y ocupa.
            if ($value !== null && $value !== '' && $value !== []) {
                $list ? $out[] = $value : $out[$key] = $value;
            }
        }

        return $out;
    }
}
