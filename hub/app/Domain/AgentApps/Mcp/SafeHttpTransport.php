<?php

declare(strict_types=1);

namespace App\Domain\AgentApps\Mcp;

use App\Support\Net\ResponseCap;
use App\Support\Net\ResponseTooLarge;
use App\Support\Net\SafeHttp;
use App\Support\Net\UnsafeUrl;
use Illuminate\Http\Client\RequestException;
use Laravel\Mcp\Client\OAuth\WwwAuthenticateChallenge;
use Laravel\Mcp\Client\Transport\HttpTransport;
use Laravel\Mcp\Enums\ProtocolHandshake;
use Laravel\Mcp\Exceptions\SessionExpiredException;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * El transporte de `laravel/mcp` por nuestra red (0.90.0, docs/diseno/conexiones-abiertas.md §10): `SafeHttp` (solo direcciones públicas,
 * revisadas al conectar, sin redirecciones), un tope de bytes que vale también para lo que llega por partes y un solo plazo para todo.
 *
 * `send` se reescribe entero: el de la librería pide la respuesta con `stream`, y así Guzzle usa un manejador que no acepta la IP fijada
 * (`CURLOPT_RESOLVE`). Aquí la respuesta por partes se lee mientras llega y se corta apenas está la nuestra, sin esperar a que la app
 * cierre. Tampoco se usa ningún mensaje de la librería: vienen en inglés y con la dirección, que suele traer la clave.
 */
final class SafeHttpTransport extends HttpTransport
{
    /** Lo que se espera al despedirse de una app que abre sesión. */
    private const GOODBYE = 1.5;

    /** El código de la última respuesta. */
    public ?int $status = null;

    public function __construct(private readonly AppAccess $access, private readonly Deadline $deadline, private int $maxBytes)
    {
        parent::__construct($access->url);
        $this->withHeaders($access->headers);
    }

    public function limit(int $maxBytes): void
    {
        $this->maxBytes = $maxBytes;
    }

    public function send(string $message, array $headers = []): void
    {
        $sent = json_decode($message, true);
        $id = is_array($sent) ? $sent['id'] ?? null : null;
        $replies = new Replies(is_int($id) || is_string($id) ? $id : null);
        $hadSession = $this->sessionId !== null;
        $this->status = null;
        $response = $this->post($message, $headers, $replies);
        $status = $this->status = $response->getStatusCode();
        if ($id === null) {
            return; // un aviso nuestro: lo que contesten no cambia nada
        }
        $handshake = $this->protocolVersion?->handshake() === ProtocolHandshake::Initialize;
        if ($handshake && $response->getHeaderLine('Mcp-Session-Id') !== '') {
            $this->sessionId = $response->getHeaderLine('Mcp-Session-Id');
        }
        $good = $status >= 200 && $status < 300;
        if (! $good) {
            $this->explain($response, $status, $hadSession);
        }
        $answer = $replies->in((string) $response->getBody(), str_contains(strtolower($response->getHeaderLine('Content-Type')), 'text/event-stream'));
        if ($answer === null) {
            throw $good ? new AppError('not_app', $status) : new Refused($status);
        }
        $this->initialized = $this->initialized || $handshake;
        $this->queue[] = $answer;
    }

    /** Nunca la dirección ni la clave: esto es lo que la librería guarda en caché. */
    public function recipe(): array
    {
        return ['driver' => 'http'];
    }

    /** Se despide, si había sesión y todavía hay tiempo. */
    protected function terminateSession(): void
    {
        if ($this->sessionId === null || $this->deadline->passed()) {
            return;
        }
        try {
            SafeHttp::for($this->access->url, maxBytes: 64 * 1024)->withHeaders($this->headers())
                ->connectTimeout(1)->timeout(min(self::GOODBYE, $this->deadline->left()))->delete($this->access->url);
        } catch (Throwable) {
            // Que se quede con ella: se le vence sola.
        }
    }

    /** @param  array<string, string>  $headers */
    private function post(string $message, array $headers, Replies $replies): ResponseInterface
    {
        $left = $this->deadline->left();
        $sink = fopen('php://temp', 'w+b');
        if ($sink === false) {
            throw new AppError('connection');
        }
        $cap = ResponseCap::options($this->maxBytes)['progress'];
        try {
            return SafeHttp::for($this->access->url, maxBytes: $this->maxBytes)
                ->withHeaders(['User-Agent' => 'ImaginaGrowth-Agent'] + $this->headers($headers))
                ->connectTimeout(min($left, 5))->timeout($left)
                ->withOptions(['sink' => $sink, 'progress' => static function (int $total, int $received) use ($cap, $sink, $replies): void {
                    $cap($total, $received);
                    if ($replies->arrived($sink, $received)) {
                        throw new AnswerArrived;
                    }
                }])
                ->withBody($message, 'application/json')->post($this->access->url)->toPsrResponse();
        } catch (UnsafeUrl) {
            throw new AppError('unsafe_url');
        } catch (Throwable $e) {
            $response = self::responseIn($e);

            return $response !== null && AnswerArrived::in($e) ? $response : throw self::failure($e, $response);
        }
    }

    /** Los códigos que dicen por sí solos qué pasó. Con los demás se lee si la app explicó algo. */
    private function explain(ResponseInterface $response, int $status, bool $hadSession): void
    {
        if ($status === 404 && $hadSession) {
            $this->reset();
            throw new SessionExpiredException('agent_app_session');
        }
        $reason = match (true) {
            $status === 401 => 'auth',
            $status === 403 => 'forbidden',
            $status === 402 => 'unpaid',
            $status === 408 => 'timeout',
            $status === 429 => 'busy',
            $status < 400 => 'moved',
            default => null,
        };
        if ($reason !== null) {
            $challenge = $response->getHeaderLine('WWW-Authenticate');
            throw new AppError($reason, $status, challenge: $challenge !== '' ? WwwAuthenticateChallenge::parse($challenge) : null);
        }
    }

    /** Lo que se cortó antes de terminar. Sin la excepción de atrás: trae la dirección. */
    private static function failure(Throwable $e, ?ResponseInterface $response): AppError|Refused
    {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof AppError) {
                return new AppError($cause->reason, $response?->getStatusCode());
            }
        }
        $text = strtolower($e->getMessage());

        return match (true) {
            ResponseTooLarge::in($e) => new AppError('too_large', $response?->getStatusCode()),
            str_contains($text, 'timed out') || str_contains($text, 'curl error 28') => new AppError('timeout'),
            $e instanceof RequestException => new Refused($e->response->status()),
            default => new AppError('connection'),
        };
    }

    private static function responseIn(Throwable $e): ?ResponseInterface
    {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if (method_exists($cause, 'getResponse') && ($response = $cause->getResponse()) instanceof ResponseInterface) {
                return $response;
            }
        }

        return null;
    }
}
