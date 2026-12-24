<?php

declare(strict_types=1);

namespace App\Domain\AgentApps\Mcp;

use Laravel\Mcp\Client\Contracts\Method;
use Laravel\Mcp\Client\Methods\Tools\CallTool;
use Laravel\Mcp\Enums\ProtocolVersion;
use Laravel\Mcp\Exceptions\ClientException;
use Laravel\Mcp\Exceptions\JsonRpcException;
use Laravel\Mcp\Exceptions\MirroredParameterException;
use Laravel\Mcp\Support\MirroredParameters;

/**
 * **El** lugar desde donde se le habla a otra app por su enlace (0.90.0, docs/diseno/conexiones-abiertas.md §10): qué sabe hacer y
 * hacerlo. Todo lo que sale mal es un `AppError` con su motivo, sin la dirección ni la clave. Un cliente es para una sola vez: su plazo
 * empieza al crearlo.
 */
final class AppClient
{
    private const PAGES_MAX = 60;

    private readonly SafeHttpTransport $transport;

    private readonly AppProtocol $protocol;

    /** @param  string|null  $protocol  cómo habla, si ya se sabe (`protocol()`) */
    public function __construct(AppAccess $access, ?string $protocol = null, ?Deadline $deadline = null)
    {
        $this->transport = new SafeHttpTransport($access, $deadline ?? Deadline::in(self::seconds()), self::callBytes());
        $this->protocol = new AppProtocol($this->transport, $protocol !== null ? ProtocolVersion::tryFrom($protocol) : null);
    }

    public static function seconds(): int
    {
        return max(1, (int) config('igr-ai.apps.timeout_seconds', 15));
    }

    /** @throws AppError */
    public function tools(): ToolList
    {
        $this->transport->limit(max(1024, (int) config('igr-ai.apps.max_list_bytes', 2 * 1024 * 1024)));
        $max = max(1, (int) config('igr-ai.apps.max_tools', 500));
        $tools = $seen = [];
        $cursor = null;
        for ($page = 1; ; $page++) {
            try {
                $result = $this->ask(new ListToolsPage($cursor));
            } catch (AppError $e) {
                throw $e->reason === 'rejected' ? new AppError('not_app', $e->status) : $e;
            }
            if (! is_array($result['tools'] ?? null)) {
                throw new AppError('not_app');
            }
            foreach ($result['tools'] as $tool) {
                if (! is_array($tool) || ! is_string($tool['name'] ?? null) || trim($tool['name']) === '' || isset($tools[$tool['name']])) {
                    continue;
                }
                if (count($tools) >= $max) {
                    return new ToolList(array_values($tools), false);
                }
                $tools[$tool['name']] = $tool;
            }
            $next = $result['nextCursor'] ?? null;
            if (! is_string($next) || $next === '') {
                return new ToolList(array_values($tools), true);
            }
            if (isset($seen[$next]) || $page >= self::PAGES_MAX) {
                return new ToolList(array_values($tools), false);
            }
            $seen[$next] = true;
            $cursor = $next;
        }
    }

    /**
     * Usa una herramienta, una sola vez.
     *
     * @param  array<string, mixed>  $arguments
     * @param  array<string, mixed>  $mirror  qué datos van también en un encabezado (`x-mcp-header`), con la forma de su esquema
     * @return array<string, mixed> el resultado tal cual: `content`, `structuredContent` e `isError`
     *
     * @throws AppError
     */
    public function call(string $tool, array $arguments, array $mirror = []): array
    {
        $this->transport->limit(self::callBytes());
        try {
            $result = $this->ask(new CallTool($tool, $arguments, $mirror !== [] ? MirroredParameters::fromSchema($mirror) : null));
        } catch (MirroredParameterException) {
            throw new AppError('rejected');
        }

        return ($result['resultType'] ?? null) === 'input_required' ? throw new AppError('asks') : $result;
    }

    /** Cómo habla, para recordarlo. */
    public function protocol(): ?string
    {
        return $this->protocol->settled();
    }

    /** Cómo se llama a sí misma, sin limpiar; null si no lo dijo. */
    public function serverName(): ?string
    {
        $info = $this->protocol->serverInfo();
        $name = trim((string) ($info->title ?? $info->name ?? ''));

        return $name !== '' ? $name : null;
    }

    /** Se despide de la app. Sin esto pasa igual, pero cuando PHP suelte el objeto. */
    public function close(): void
    {
        $this->transport->disconnect();
    }

    /**
     * @param  Method<mixed>  $method
     * @return array<string, mixed>
     */
    private function ask(Method $method): array
    {
        try {
            return $this->protocol->dispatch($method);
        } catch (Refused $e) {
            throw $e->error();
        } catch (JsonRpcException $e) {
            throw new AppError('rejected', $this->transport->status, $e->getMessage(), code: (int) $e->getCode());
        } catch (ClientException) {
            throw new AppError('not_app', $this->transport->status);
        }
    }

    private static function callBytes(): int
    {
        return max(1024, (int) config('igr-ai.apps.max_call_bytes', 512 * 1024));
    }
}
