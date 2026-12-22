<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Validation\ValidationException;

/**
 * Dos pestañas (o dos personas) editando lo mismo (0.78.0): la pantalla manda la huella de lo que abrió (`base_revision`) y,
 * si entretanto alguien guardó otra cosa, no se escribe encima en silencio: responde con el campo `revision` y la pantalla
 * pregunta. Sin huella (la API de antes, la IA) se guarda como siempre.
 */
final class EditRevision
{
    /** @param array<mixed> $content lo que se edita */
    public static function of(array $content): string
    {
        return substr(hash('sha256', (string) json_encode($content)), 0, 16);
    }

    /** @throws ValidationException */
    public static function check(mixed $base, string $current): void
    {
        if (is_string($base) && $base !== '' && ! hash_equals($current, $base)) {
            throw ValidationException::withMessages(['revision' => __('Alguien guardó otros cambios aquí después de que abriste esta pantalla (otra persona u otra pestaña tuya).')]);
        }
    }
}
