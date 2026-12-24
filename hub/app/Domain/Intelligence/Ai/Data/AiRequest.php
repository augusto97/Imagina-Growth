<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Data;

use App\Domain\Intelligence\Ai\Support\UntrustedText;

/**
 * Pedido al modelo. `system` va primero y se cachea (es estable por función);
 * lo variable (hechos, pregunta, conversación) va en `messages`.
 */
final class AiRequest
{
    /**
     * @param  string  $feature  clave de `igr-ai.features` (weekly_analyst, ask_data, copilot, content,
     *                           sales_agent, inbound_classifier, review_moderator, profile_summary, review_summary)
     * @param  list<array{role: 'user'|'assistant', content: string|list<array<string, mixed>>}>  $messages
     * @param  array<string, mixed>|null  $outputSchema  JSON Schema (con additionalProperties false y required)
     */
    public function __construct(
        public readonly string $workspaceId,
        public readonly string $feature,
        public readonly string $system,
        public readonly array $messages,
        public readonly ?array $outputSchema = null,
        public readonly ?int $maxTokens = null,
        public readonly ?string $effort = null,
    ) {}

    /**
     * Pedido de un solo mensaje del usuario. Casi siempre lleva textos ajenos (un chat, una reseña, un formulario, un nombre): pasa por
     * `UntrustedText::clean` (0.87.0), sin lo que no se ve ni lo que imita al sistema.
     *
     * @param  array<string, mixed>|null  $outputSchema
     */
    public static function ask(string $workspaceId, string $feature, string $system, string $prompt, ?array $outputSchema = null): self
    {
        return new self($workspaceId, $feature, $system, [['role' => 'user', 'content' => UntrustedText::clean($prompt)]], $outputSchema);
    }

    /**
     * Pedido de un mensaje del usuario con archivos (0.16.0, `media_vision`): los bloques de imagen o documento van
     * antes del texto, como recomienda la documentación de visión. Los bloques salen de `image()` y `pdf()`.
     *
     * @param  list<array<string, mixed>>  $blocks
     * @param  array<string, mixed>|null  $outputSchema
     */
    public static function withMedia(string $workspaceId, string $feature, string $system, array $blocks, string $prompt, ?array $outputSchema = null): self
    {
        return new self($workspaceId, $feature, $system, [['role' => 'user', 'content' => [...$blocks, ['type' => 'text', 'text' => UntrustedText::clean($prompt)]]]], $outputSchema);
    }

    /**
     * Bloque de imagen en base64 con la forma del SDK (`ImageBlockParam` → `Base64ImageSource`: `type`, `mediaType`,
     * `data`; el SDK la convierte en `media_type`). Tipos admitidos: JPEG, PNG, GIF y WebP.
     *
     * @return array{type: 'image', source: array{type: 'base64', mediaType: string, data: string}}
     */
    public static function image(string $bytes, string $mime): array
    {
        return ['type' => 'image', 'source' => ['type' => 'base64', 'mediaType' => $mime, 'data' => base64_encode($bytes)]];
    }

    /**
     * Bloque de PDF en base64 con la forma del SDK (`DocumentBlockParam` → `Base64PDFSource`).
     *
     * @return array{type: 'document', source: array{type: 'base64', mediaType: 'application/pdf', data: string}}
     */
    public static function pdf(string $bytes): array
    {
        return ['type' => 'document', 'source' => ['type' => 'base64', 'mediaType' => 'application/pdf', 'data' => base64_encode($bytes)]];
    }

    /** El mismo pedido con un mensaje más del usuario (p. ej. la corrección tras validar las cifras). */
    public function followUp(string $assistantText, string $userText): self
    {
        return new self($this->workspaceId, $this->feature, $this->system, [
            ...$this->messages,
            ['role' => 'assistant', 'content' => $assistantText],
            ['role' => 'user', 'content' => $userText],
        ], $this->outputSchema, $this->maxTokens, $this->effort);
    }
}
