<?php

declare(strict_types=1);

namespace App\Domain\AgentApps\Mcp;

/**
 * Los mensajes que vienen en una respuesta, en JSON o por partes (SSE), y cuál contesta lo que se pidió (0.90.0). Una respuesta por
 * partes se puede leer mientras llega: apenas está la nuestra no hay que esperar a que la app cierre la conexión, que a veces no cierra.
 */
final class Replies
{
    private int $read = 0;

    private string $rest = '';

    private ?bool $sse = null;

    private ?string $answer = null;

    /** @param  int|string|null  $id  el de la petición; null: no esperamos respuesta */
    public function __construct(private readonly int|string|null $id) {}

    /**
     * Lee lo nuevo que hay en `$stream`. ¿Ya está nuestra respuesta?
     *
     * @param  resource  $stream
     */
    public function arrived($stream, int $bytes): bool
    {
        if ($this->answer !== null || $bytes <= $this->read) {
            return $this->answer !== null;
        }
        fseek($stream, $this->read);
        $new = (string) stream_get_contents($stream);
        fseek($stream, 0, SEEK_END);
        $this->read += strlen($new);
        $this->rest .= $new;
        $this->sse ??= ltrim($this->rest) === '' ? null : ! in_array(ltrim($this->rest)[0], ['{', '['], true);
        if ($this->sse !== true) {
            return false;
        }
        // Un mensaje termina en una línea en blanco: lo que quede sin terminar se junta con lo que siga.
        $parts = preg_split('/(?:\r\n|\r(?!\n)|\n){2}/', $this->rest) ?: [''];
        $this->rest = (string) array_pop($parts);
        foreach ($parts as $part) {
            $this->look(self::data($part));
        }

        return $this->answer !== null;
    }

    /** La respuesta a lo que se pidió, en JSON, dentro de un cuerpo completo; null si no viene. */
    public function in(string $body, bool $sse): ?string
    {
        if ($this->answer === null) {
            foreach ($sse ? array_map(self::data(...), preg_split('/(?:\r\n|\r(?!\n)|\n){2}/', $body) ?: []) : [$body] as $message) {
                $this->look($message);
            }
        }

        return $this->answer;
    }

    private static function data(string $event): string
    {
        $lines = [];
        foreach (preg_split('/\r\n|\r|\n/', $event) ?: [] as $line) {
            if (str_starts_with($line, 'data:')) {
                $lines[] = preg_replace('/^ /', '', substr($line, 5));
            }
        }

        return implode("\n", $lines);
    }

    private function look(string $json): void
    {
        $decoded = $this->answer === null && trim($json) !== '' ? json_decode($json, true) : null;
        if (! is_array($decoded)) {
            return;
        }
        foreach (array_is_list($decoded) ? $decoded : [$decoded] as $message) {
            if (! is_array($message) || ($message['jsonrpc'] ?? null) !== '2.0') {
                continue;
            }
            $id = $message['id'] ?? null;
            if (isset($message['method'])) {
                // Un aviso (cómo va, un registro) no nos dice nada. Una pregunta de la app para seguir no la sabemos contestar.
                if ($id !== null && $message['method'] !== 'ping' && $this->id !== null) {
                    throw new AppError('asks');
                }

                continue;
            }
            // Un error sin número es de lo que no alcanzó a leer: el nuestro, porque es lo único que se le pidió. Y hay apps que devuelven
            // el número como texto.
            if (($id !== null && (string) json_encode($id) !== '' && trim((string) json_encode($id), '"') === (string) $this->id) || ($id === null && isset($message['error']))) {
                $this->answer = (string) json_encode(['id' => $this->id] + $message, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);

                return;
            }
        }
    }
}
