<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Data;

use Closure;

/**
 * Herramienta que el modelo puede llamar. El `handler` recibe la entrada
 * validada contra el esquema (`strict`; sin él si Anthropic lo rechazó, así que
 * no confía a ciegas en los tipos) y devuelve los hechos como arreglo: es
 * lo único que el modelo sabe del mundo. Una excepción vuelve al modelo como
 * error de herramienta, con su mensaje.
 */
final class AiTool
{
    /**
     * @param  array<string, mixed>  $inputSchema
     * @param  Closure(array<string, mixed>): array<string, mixed>  $handler
     * @param  bool  $strict  false: lo que pide no lo escribimos nosotros (la herramienta de otra app, 0.90.0). Va sin modo estricto, y si el
     *                        proveedor no acepta el pedido, se repite sin ella (`Support\LooseTools`)
     */
    public function __construct(
        public readonly string $name,
        public readonly string $description,
        public readonly array $inputSchema,
        public readonly Closure $handler,
        public readonly bool $strict = true,
    ) {}

    /**
     * Definición para la API (claves camelCase del SDK). Sin `strict` solo cuando Anthropic rechazó el modo estricto
     * (`AnthropicAiGateway`, lote 0.5.1): el handler revisa su entrada igual.
     *
     * @return array<string, mixed>
     */
    public function definition(bool $strict = true): array
    {
        return ['name' => $this->name, 'description' => $this->description, 'inputSchema' => $this->inputSchema, 'strict' => $strict && $this->strict];
    }
}
