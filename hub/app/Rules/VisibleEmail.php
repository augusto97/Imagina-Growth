<?php

declare(strict_types=1);

namespace App\Rules;

use App\Support\Auth\EmailKey;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Un correo sin caracteres que no se ven (0.67.0, auditoría de seguridad A9): la base los ignora al comparar, así que
 * `ana{U+200B}@x.co` sería «el mismo» correo que `ana@x.co` para la búsqueda y otro para todo lo demás.
 */
final class VisibleEmail implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && EmailKey::hasHidden($value)) {
            $fail(__('Escribe el correo sin espacios ni caracteres invisibles.'));
        }
    }
}
