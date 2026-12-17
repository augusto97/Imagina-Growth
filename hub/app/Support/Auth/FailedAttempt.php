<?php

declare(strict_types=1);

namespace App\Support\Auth;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\ViewErrorBag;
use Symfony\Component\HttpFoundation\Response;

/**
 * ¿Esta respuesta de Fortify es un intento fallido? (0.67.0, auditoría de seguridad A3). Los topes de fuerza bruta cuentan
 * solo los fallos, y un fallo llega de dos formas: la SPA pide JSON y recibe 422; un formulario sin JSON recibe una
 * redirección con los errores en la sesión. Las dos cuentan igual: si no, bastaba con no pedir JSON para probar
 * contraseñas sin tope.
 *
 * Con `$field`, solo cuenta si el error es de ese campo (p. ej. `current_password`: una contraseña nueva que no cumple las
 * reglas no es un intento de adivinar la actual).
 */
final class FailedAttempt
{
    public static function is(Request $request, Response $response, ?string $field = null): bool
    {
        if ($response->getStatusCode() === 422) {
            if ($field === null) {
                return true;
            }
            $errors = $response instanceof JsonResponse ? ($response->getData(true)['errors'] ?? null) : null;

            return is_array($errors) && isset($errors[$field]);
        }
        if (! $response->isRedirection() || ! $request->hasSession()) {
            return false;
        }
        $session = $request->session();
        // Solo los errores que dejó **esta** petición (los de la anterior siguen en la sesión hasta la siguiente).
        if (! in_array('errors', (array) $session->get('_flash.new', []), true)) {
            return false;
        }
        $bags = $session->get('errors');
        if (! $bags instanceof ViewErrorBag) {
            return false;
        }
        foreach ($bags->getBags() as $bag) {
            if ($field === null ? $bag->isNotEmpty() : $bag->has($field)) {
                return true;
            }
        }

        return false;
    }
}
