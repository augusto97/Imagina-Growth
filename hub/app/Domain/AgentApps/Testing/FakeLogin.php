<?php

declare(strict_types=1);

namespace App\Domain\AgentApps\Testing;

use Closure;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * El lugar de mentira donde una persona entra con su cuenta para darnos permiso (`FakeMcpServer::needsLogin`): se presenta, nos registra, cambia el
 * código por un permiso y lo renueva. Es estricto como los de verdad: el código y cada renovación sirven una vez, y una renovación repetida lo
 * anula todo.
 *
 *     $callback = $server->login->accept($url);   // lo que trae la persona al volver: code, state e iss
 *     $server->login->expire();                   // el permiso venció; con la renovación se saca otro
 *     $server->login->forget();                   // la persona quitó el permiso allá
 */
final class FakeLogin
{
    public const ISSUER = 'https://entrar.app.test';

    /** @var list<array{path: string, data: array<string, mixed>, headers: array<string, string>}> */
    public array $requests = [];

    /** @var array<string, mixed> cómo se presenta (RFC 8414) */
    public array $about;

    /** Lo que pasa en otro lado justo mientras contesta un canje o una renovación; una vez. */
    public ?Closure $meanwhile = null;

    /** @var array<string, array<string, string>> los códigos que nadie ha cambiado */
    private array $codes = [];

    private ?string $access = null;

    private ?string $refresh = null;

    private int $given = 0;

    /** @var list<int|string> */
    private array $failures = [];

    /** @param  array<string, mixed>  $about  para presentarse de otra forma; null quita ese dato */
    public function __construct(public readonly string $resource, array $about = [])
    {
        $this->about = array_filter($about + ['issuer' => self::ISSUER, 'authorization_endpoint' => self::ISSUER.'/authorize', 'token_endpoint' => self::ISSUER.'/token', 'registration_endpoint' => self::ISSUER.'/register',
            'revocation_endpoint' => self::ISSUER.'/revoke', 'code_challenge_methods_supported' => ['S256'], 'token_endpoint_auth_methods_supported' => ['none', 'client_secret_post']], fn ($v) => $v !== null);
        Http::fake([parse_url(self::ISSUER, PHP_URL_HOST).'/*' => fn (Request $request) => $this->handle($request)]);
    }

    /**
     * La persona abre la dirección a la que la mandamos y acepta.
     *
     * @return array<string, string> con lo que vuelve
     */
    public function accept(string $url): array
    {
        $q = self::form((string) parse_url($url, PHP_URL_QUERY));
        if (strtok($url, '?') !== $this->about['authorization_endpoint'] || ($q['code_challenge_method'] ?? '') !== 'S256' || ($q['resource'] ?? '') !== $this->resource || ($q['response_type'] ?? '') !== 'code') {
            throw new RuntimeException('Esa dirección no sirve para entrar: '.$url);
        }
        $code = 'codigo-'.bin2hex(random_bytes(6));
        $this->codes[$code] = ['challenge' => $q['code_challenge'] ?? '', 'client' => $q['client_id'] ?? '', 'back' => $q['redirect_uri'] ?? ''];

        return ['code' => $code, 'state' => $q['state'] ?? '', 'iss' => (string) $this->about['issuer']];
    }

    public function expire(): self
    {
        $this->access = 'vencido';

        return $this;
    }

    public function forget(): self
    {
        [$this->access, $this->refresh] = [null, null];

        return $this;
    }

    public function fail(int|string $how, int $times = 1): self
    {
        array_push($this->failures, ...array_fill(0, $times, $how));

        return $this;
    }

    public function lets(Request $request): bool
    {
        return $this->access !== null && $request->header('Authorization') === ['Bearer '.$this->access];
    }

    /** @return list<array<string, mixed>> lo que mandaron a esa parte, en orden */
    public function sent(string $path): array
    {
        return array_values(array_map(fn (array $r): array => $r['data'], array_filter($this->requests, fn (array $r): bool => $r['path'] === $path)));
    }

    /** @return list<string> todo lo secreto que ha dado */
    public function secrets(): array
    {
        return array_values(array_filter([$this->access, $this->refresh]));
    }

    private function handle(Request $request): mixed
    {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        $data = $request->method() === 'GET' ? [] : ($request->isJson() ? $request->data() : self::form($request->body()));
        $this->requests[] = ['path' => $path, 'data' => $data, 'headers' => array_map(fn (array $v): string => implode(', ', $v), array_change_key_case($request->headers()))];
        if ($path === '/token' && $this->meanwhile !== null) {
            [$meanwhile, $this->meanwhile] = [$this->meanwhile, null];
            $meanwhile();
        }
        if (($failure = array_shift($this->failures)) !== null) {
            return $failure === 'timeout' ? Http::failedConnection('cURL error 28: Operation timed out') : Http::response('no', (int) $failure);
        }

        return match ($path) {
            '/.well-known/oauth-authorization-server' => Http::response($this->about),
            '/register' => Http::response(['client_id' => 'cliente-1', 'token_endpoint_auth_method' => $data['token_endpoint_auth_method'] ?? 'none', 'redirect_uris' => $data['redirect_uris'] ?? []]
                + (($data['token_endpoint_auth_method'] ?? 'none') === 'none' ? [] : ['client_secret' => 'secreto-del-registro']), 201),
            '/token' => $this->token($data),
            '/revoke' => tap(Http::response('', 200), fn () => $this->forget()),
            default => Http::response('Not Found', 404),
        };
    }

    /** @param  array<string, mixed>  $data */
    private function token(array $data): mixed
    {
        $no = Http::response(['error' => 'invalid_grant', 'error_description' => 'Token has been revoked'], 400);
        if (($data['resource'] ?? null) !== $this->resource) {
            return $no;
        }
        if (($data['grant_type'] ?? null) === 'authorization_code') {
            $code = $this->codes[$data['code'] ?? ''] ?? null;
            unset($this->codes[$data['code'] ?? '']);
            $good = $code !== null && $code['client'] === ($data['client_id'] ?? null) && $code['back'] === ($data['redirect_uri'] ?? null)
                && $code['challenge'] === rtrim(strtr(base64_encode(hash('sha256', (string) ($data['code_verifier'] ?? ''), true)), '+/', '-_'), '=');
        } else {
            $good = $this->refresh !== null && ($data['refresh_token'] ?? null) === $this->refresh;
            if (! $good) {
                $this->forget();
            }
        }
        if (! $good) {
            return $no;
        }
        $n = ++$this->given;
        [$this->access, $this->refresh] = ["permiso-{$n}-".bin2hex(random_bytes(8)), "renovar-{$n}-".bin2hex(random_bytes(8))];

        return Http::response(['access_token' => $this->access, 'refresh_token' => $this->refresh, 'token_type' => 'Bearer', 'expires_in' => 3600]);
    }

    /** @return array<string, string> */
    private static function form(string $body): array
    {
        parse_str($body, $data);
        $out = [];
        foreach ($data as $key => $value) {
            if (is_string($value)) {
                $out[(string) $key] = $value;
            }
        }

        return $out;
    }
}
