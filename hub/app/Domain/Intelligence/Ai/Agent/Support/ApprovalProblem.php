<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Messaging\Models\Message;
use RuntimeException;

/**
 * No se hizo lo que alguien autorizó (0.90.0, `Actions\DecideApproval`), con qué pasó en palabras y qué sigue:
 *
 * - `wrote`: el cliente escribió después de que la IA lo pidió y quien lo autorizó no lo había visto (`message`, `said`).
 * - `cannot`: ya no se puede (la acción se apagó, la cita pasó). Queda decir que no o tomar el chat.
 * - `invalid`: un dato que cambió no vale (`field`).
 * - `failed`: se intentó, el sistema dijo que no y no cambió nada: sigue esperando y se puede intentar otra vez.
 * - `unsure`: se intentó y no se sabe si quedó hecho: lo revisa una persona y no se repite.
 */
final class ApprovalProblem extends RuntimeException
{
    private function __construct(string $message, public readonly string $error, public readonly ?string $field = null, public readonly ?string $messageId = null, public readonly ?string $said = null)
    {
        parent::__construct($message);
    }

    public static function wrote(Message $message, string $said): self
    {
        return new self(__('El cliente escribió después: «:text». Léelo antes de hacerlo.', ['text' => $said]), 'wrote', messageId: $message->publicId(), said: $said);
    }

    public static function cannot(string $why): self
    {
        return new self($why, 'cannot');
    }

    public static function invalid(string $message, ?string $field): self
    {
        return new self($message, 'invalid', $field);
    }

    public static function failed(string $why): self
    {
        return new self(__('No se hizo: :why', ['why' => $why]), 'failed');
    }

    public static function unsure(string $system): self
    {
        return new self(__('No supimos si quedó hecho. Revísalo en :system antes de repetirlo: el chat quedó para que alguien le confirme al cliente.', ['system' => $system]), 'unsure');
    }

    public function status(): int
    {
        return $this->error === 'invalid' ? 422 : 409;
    }
}
