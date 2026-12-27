<?php

declare(strict_types=1);

namespace Tests\Support;

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Support\Facades\Http;

/** Las portadas de ejemplo de `tests/fixtures/webs` (0.95.0): cabeceras, una línea en blanco y el HTML. */
final class WebPages
{
    /** @return array{status: int, headers: array<string, string>, body: string} */
    public static function read(string $name): array
    {
        [$head, $body] = explode("\n\n", (string) file_get_contents(dirname(__DIR__).'/fixtures/webs/'.$name.'.http'), 2);
        $lines = explode("\n", $head);
        preg_match('~\s(\d{3})~', (string) array_shift($lines), $status);
        $headers = [];
        foreach ($lines as $line) {
            [$key, $value] = explode(':', $line, 2);
            $headers[strtolower(trim($key))] = trim($value);
        }

        return ['status' => (int) ($status[1] ?? 200), 'headers' => $headers, 'body' => $body];
    }

    /**
     * La respuesta de esa web, con algo más antes de `</body>` (la línea) o en las cabeceras.
     *
     * @param  array<string, string>  $headers
     */
    public static function fake(string $name, string $body = '', array $headers = []): PromiseInterface
    {
        $page = self::read($name);

        return Http::response(str_replace('</body>', $body.'</body>', $page['body']), $page['status'], $headers + $page['headers']);
    }
}
