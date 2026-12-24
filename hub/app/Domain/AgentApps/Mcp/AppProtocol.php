<?php

declare(strict_types=1);

namespace App\Domain\AgentApps\Mcp;

use Laravel\Mcp\Client\Contracts\Method;
use Laravel\Mcp\Client\Exceptions\TransportException;
use Laravel\Mcp\Client\Methods\Initialize;
use Laravel\Mcp\Client\NegotiatedConnection;
use Laravel\Mcp\Client\Protocol;
use Laravel\Mcp\Client\Schema\DiscoverResult;
use Laravel\Mcp\Client\Schema\InitializeResult;
use Laravel\Mcp\Enums\ProtocolHandshake;
use Laravel\Mcp\Enums\ProtocolVersion;
use Laravel\Mcp\Exceptions\ClientException;
use Laravel\Mcp\Exceptions\JsonRpcException;
use Laravel\Mcp\Schema\Implementation;
use Throwable;

/**
 * Cómo se entiende uno con cada app (0.90.0): el protocolo de `laravel/mcp` con tres cambios.
 *
 * - **Recuerda.** Si ya sabemos cómo habla, no pregunta en cada uso. Si cambió, lo averigua otra vez y repite lo que pidió solo cuando es
 *   seguro que la app no lo hizo (contestó que no recibía la petición, o era una consulta de su lista).
 * - **Se deja de quisquillas.** Lo que no sea un «esa versión no» claro a la pregunta de la época vigente se prueba con el saludo de antes:
 *   hay apps que contestan 404, 500 o «parámetros inválidos». Y acepta las versiones anteriores que la librería rechaza (2025-03-26 y
 *   2024-11-05): para listar y usar herramientas son iguales.
 * - **No sigue** si la app no nos deja entrar o no contesta: probar de otra forma no lo arregla.
 */
final class AppProtocol extends Protocol
{
    /** Lo que se contesta a una petición que no se llegó a procesar. */
    private const NOT_TAKEN = [400, 404, 405, 406, 415];

    private bool $assumed = false;

    public function __construct(private readonly SafeHttpTransport $http, private ?ProtocolVersion $known)
    {
        parent::__construct($http, new Implementation('imagina-growth', (string) config('app.version', '1'), 'Imagina Growth'));
        if ($known?->handshake() === ProtocolHandshake::Discovery) {
            // En la época vigente no hay saludo: cada petición va suelta con su versión.
            $this->connection = new NegotiatedConnection($known, new DiscoverResult([$known->value], []));
            $this->connected = $this->assumed = true;
        }
    }

    /** Cómo habla, para recordarlo; null si no se alcanzó a saber. */
    public function settled(): ?string
    {
        return $this->connection?->protocolVersion->value;
    }

    protected function roundTrip(Method $method): array
    {
        $assumed = $this->assumed;
        $this->assumed = false;
        try {
            return parent::roundTrip($method);
        } catch (Refused|JsonRpcException $e) {
            if (! $assumed || ($method->method() === 'tools/call' && ! in_array($this->http->status, self::NOT_TAKEN, true))) {
                throw $e;
            }
        }
        $this->known = $this->connection = null;
        $this->connected = false;

        return parent::roundTrip($method);
    }

    protected function handshake(): void
    {
        if ($this->known?->handshake() === ProtocolHandshake::Initialize) {
            try {
                $this->connection = $this->initialize($this->known);

                return;
            } catch (Throwable $e) {
                if ($e instanceof AppError && $e->reason !== 'not_app') {
                    throw $e; // no nos deja entrar o no contesta: probar de otra forma no lo arregla
                }
                $this->transport->connect();
            }
        }
        $this->connection = $this->probe();
        $this->known = $this->connection->protocolVersion;
    }

    protected function probe(): NegotiatedConnection
    {
        try {
            return $this->discover();
        } catch (JsonRpcException $e) {
            if ($this->identifiesModernServer($e)) {
                return $this->retryWithMutualVersion($e);
            }
        } catch (TransportException) {
            // No recibe esa pregunta.
        } catch (ClientException) {
            // Contestó otra cosa.
        }
        $this->transport->connect();

        return $this->initialize(ProtocolVersion::V2025_11_25);
    }

    protected function initialize(ProtocolVersion $protocolVersion, bool $pinned = false): NegotiatedConnection
    {
        try {
            $answer = $this->attempt(new Initialize($this->clientInfo, $protocolVersion), $protocolVersion);
        } catch (JsonRpcException) {
            throw new AppError('not_app', $this->http->status); // contestó, pero ni así nos entendemos
        }
        $settled = is_string($answer['protocolVersion'] ?? null) ? ProtocolVersion::tryFrom($answer['protocolVersion']) : null;
        if ($settled?->handshake() !== ProtocolHandshake::Initialize) {
            throw new AppError('not_app');
        }
        $this->notify('notifications/initialized', $settled);

        return new NegotiatedConnection($settled, new InitializeResult($settled->value, (array) ($answer['capabilities'] ?? []),
            Implementation::from($answer['serverInfo'] ?? null) ?? new Implementation('', '')));
    }
}
