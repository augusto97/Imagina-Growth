<?php

declare(strict_types=1);

namespace App\Domain\AgentApps\Support;

use App\Domain\AgentApps\Mcp\AppAccess;
use App\Domain\AgentApps\Mcp\AppError;
use App\Support\Net\SafeUrl;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/**
 * Lo que pegó una persona para conectar una app (0.90.0, docs/diseno/conexiones-abiertas.md §4): un enlace, que puede venir con espacios, sin
 * `https://` o en medio de un texto, y que casi siempre trae la clave adentro; o la clave sola, si es de una app que tiene un solo enlace para todos.
 *
 * Zapier acepta su clave en la dirección (`?token=`) y también en un encabezado: la pasamos al encabezado, porque una dirección queda en los
 * registros de cada equipo por donde pasa.
 */
final class AppLink
{
    private const LENGTH_MAX = 2000;

    private const KEY_MAX = 4000;

    /** Los que pone el protocolo o la conexión: ahí no va una clave. */
    private const NOT_FOR_KEYS = ['host', 'cookie', 'content-length', 'content-type', 'accept', 'connection', 'transfer-encoding', 'user-agent', 'last-event-id'];

    private function __construct(
        #[SensitiveParameter] public readonly string $url,
        #[SensitiveParameter] public readonly ?string $key,
        public readonly ?string $header,
        public readonly string $service,
        public readonly string $host,
    ) {}

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['service' => $this->service, 'host' => $this->host];
    }

    /**
     * @param  string|null  $text  lo que pegó; vacío: el enlace que esa app tiene para todos
     * @param  string|null  $service  la app que eligió
     * @param  string|null  $header  el encabezado en que va la clave, si no es el de siempre
     *
     * @throws AppError `bad_link`
     */
    public static function read(#[SensitiveParameter] ?string $text, ?string $service = null, #[SensitiveParameter] ?string $key = null, ?string $header = null): self
    {
        $text = trim((string) $text);
        $common = AppServices::link((string) $service);
        $url = self::urlIn($text);
        if ($url === '' && $common !== null) {
            // Pegó la clave donde iba el enlace, o nada: el enlace de esa app ya lo sabemos.
            [$url, $key] = [$common, $text !== '' ? $text : $key];
        }
        $parts = parse_url($url);
        $host = AppAccess::host($url);
        if (! is_array($parts) || $host === '' || isset($parts['user']) || isset($parts['pass']) || strlen($url) > self::LENGTH_MAX) {
            throw new AppError('bad_link');
        }
        $service = AppServices::of($host, $service);
        [$url, $inside] = $service === 'zapier' ? self::withoutToken($url) : [$url, null];
        $header = self::header($header);

        return new self($url, self::key($key, $header) ?? $inside, $header, $service, $host);
    }

    /** El enlace de prueba de n8n (`trial`: solo contesta mientras alguien lo prueba allá) o uno de la forma de antes (`old`). */
    public function kind(): ?string
    {
        $path = rtrim((string) parse_url($this->url, PHP_URL_PATH), '/');

        return str_contains($path.'/', '/mcp-test/') ? 'trial' : (str_ends_with($path, '/sse') ? 'old' : null);
    }

    public function access(): AppAccess
    {
        return new AppAccess($this->url, match (true) {
            $this->key === null => [], $this->header !== null => [$this->header => $this->key], default => ['Authorization' => 'Bearer '.$this->key],
        });
    }

    /** @return array<string, string|null> lo que se guarda cifrado (`AgentApp::$secrets`) */
    public function secrets(): array
    {
        return ['url' => $this->url] + ($this->key !== null ? ['key' => $this->key, 'header' => $this->header] : []);
    }

    private static function urlIn(#[SensitiveParameter] string $text): string
    {
        $url = preg_match('#https?://[^\s<>"\'`]+#i', $text, $m) === 1 ? rtrim($m[0], '.,;)')
            : (preg_match('#^[a-z0-9.-]+\.[a-z]{2,}(?:[:/?][^\s<>"\'`]*)?$#i', $text) === 1 ? 'https://'.$text : '');
        $url = explode('#', $url, 2)[0];

        return str_starts_with(strtolower($url), 'http://') && ! SafeUrl::allowsPrivate() ? 'https://'.substr($url, 7) : $url;
    }

    /** La clave sola: sin espacios de más ni el «Bearer» con el que se copia de muchas guías. */
    private static function key(#[SensitiveParameter] ?string $key, ?string $header): ?string
    {
        $key = trim((string) $key);
        if ($header === null) {
            $key = trim((string) preg_replace('/^(?:authorization\s*:\s*)?bearer\s+/i', '', $key));
        }
        if ($key === '') {
            return null;
        }
        if (strlen($key) > self::KEY_MAX || preg_match('/^[\x20-\x7E]+$/', $key) !== 1) {
            throw ValidationException::withMessages(['key' => __('Esa clave no parece completa. Cópiala otra vez, sin saltos de línea.')]);
        }

        return $key;
    }

    private static function header(?string $header): ?string
    {
        $header = trim((string) $header, " \t:");
        if ($header === '') {
            return null;
        }
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/', $header) !== 1 || in_array(strtolower($header), self::NOT_FOR_KEYS, true) || str_starts_with(strtolower($header), 'mcp-')) {
            throw ValidationException::withMessages(['header' => __('Ese nombre de encabezado no sirve. Cópialo igual que en la app, por ejemplo X-Api-Key.')]);
        }

        return $header;
    }

    /** @return array{0: string, 1: string|null} */
    private static function withoutToken(#[SensitiveParameter] string $url): array
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $token = $query['token'] ?? null;
        if (! is_string($token) || trim($token) === '') {
            return [$url, null];
        }
        unset($query['token']);

        return [strtok($url, '?').($query !== [] ? '?'.http_build_query($query) : ''), trim($token)];
    }
}
