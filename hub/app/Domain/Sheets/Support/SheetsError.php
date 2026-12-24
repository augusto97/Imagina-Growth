<?php

declare(strict_types=1);

namespace App\Domain\Sheets\Support;

use RuntimeException;

/**
 * Por qué no se pudo usar la hoja (0.90.0). El mensaje es para la persona: qué pasó y qué hacer. Nunca trae el contenido de la hoja ni
 * lo que contestó Google.
 *
 * | Motivo | Qué pasó | Se arregla |
 * |---|---|---|
 * | `auth` | No hay cuenta conectada, o dejó de dar permiso | Volver a conectar |
 * | `gone` | La hoja se borró, o la app ya no la puede abrir (Google contesta igual a las dos) | Elegir otra hoja |
 * | `tab` | La hoja está, pero la pestaña ya no | Elegir otra pestaña |
 * | `forbidden` | Google no deja escribir en ella con esa cuenta, o esa hoja no se eligió desde aquí | Elegirla otra vez o dar permiso |
 * | `setup` | Falta activar la API de Google Sheets en el proyecto de la plataforma | La plataforma |
 * | `busy` | Se llegó al límite de Google por minuto | Solo, al rato (`retryAfter`) |
 * | `rejected` | Google no aceptó el cambio: casi siempre, una fila que ya no está | Volver a leer e intentarlo |
 * | `connection` | Google no contestó o tuvo una falla | Solo, al rato |
 */
final class SheetsError extends RuntimeException
{
    public const REASONS = ['auth', 'gone', 'tab', 'forbidden', 'setup', 'busy', 'rejected', 'connection'];

    /** Los que no se arreglan esperando: hace falta que alguien haga algo. */
    public const NEEDS_SOMEONE = ['auth', 'gone', 'tab', 'forbidden', 'setup'];

    /**
     * @param  int|null  $retryAfter  segundos que hay que esperar (`busy`)
     * @param  bool  $creating  se estaba creando una hoja nueva: no hay ninguna que elegir ni a la que dar permiso
     */
    public function __construct(public readonly string $reason, public readonly ?int $retryAfter = null, bool $creating = false)
    {
        parent::__construct($creating && $reason === 'forbidden'
            ? __('Google no nos dejó crear la hoja con la cuenta conectada. Puede que no tenga espacio, o que tu empresa no lo permita: revísalo en Google y vuelve a intentarlo.')
            : self::text($reason));
    }

    public function needsSomeone(): bool
    {
        return in_array($this->reason, self::NEEDS_SOMEONE, true);
    }

    /** Lo mismo para quien está mirando la pantalla y puede tocar el botón otra vez: aquí nada se intenta solo. */
    public function forPerson(): string
    {
        return match ($this->reason) {
            'busy' => __('Google está recibiendo muchas consultas en este momento. Espera un minuto y vuelve a intentarlo.'),
            'connection' => __('Google no contestó. Vuelve a intentarlo.'),
            default => $this->getMessage(),
        };
    }

    public static function text(string $reason): string
    {
        return match ($reason) {
            'auth' => __('Google Sheets no está conectado o dejó de dar permiso. Vuelve a conectarlo.'),
            'gone' => __('No encontramos esa hoja: se borró, o ya no tenemos permiso de abrirla. Elige otra o vuelve a elegirla.'),
            'tab' => __('Esa pestaña ya no está en la hoja. Elige otra.'),
            'forbidden' => __('Google no nos deja usar esa hoja con la cuenta conectada. Elígela otra vez desde aquí, o dale permiso de editarla a esa cuenta.'),
            // Lo arregla quien administra la plataforma, que ya tiene el aviso (`SheetsSetup`): al negocio no se le pide nada.
            'setup' => __('Las hojas de Google no están disponibles por algo de nuestro lado. Ya lo sabemos: intenta más tarde.'),
            'busy' => __('Google está recibiendo muchas consultas en este momento. Se intenta otra vez solo.'),
            'rejected' => __('Google no aceptó el cambio en la hoja. Vuelve a intentarlo.'),
            default => __('Google no contestó. Se intenta otra vez solo.'),
        };
    }
}
