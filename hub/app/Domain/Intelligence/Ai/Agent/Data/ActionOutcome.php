<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Data;

/**
 * Lo que pasó al llamar una acción propia (0.22.0, `ActionCaller`): si salió bien (2xx), el código HTTP, cuánto tardó,
 * los valores leídos de la respuesta ({etiqueta: valor}) y, si falló, la clave del motivo. `preview` es el comienzo de la
 * respuesta (solo para la prueba del estudio; nunca va a los logs). `note` es qué debe hacer la IA con ese resultado cuando la
 * frase de siempre no alcanza (0.90.0: «no hay ninguna igual: no digas la más parecida como si fuera esa»). `why` es el motivo en
 * palabras para la persona del equipo cuando se sabe más que la clave («Ese horario ya se ocupó»). `left` es lo que dejó además de sus
 * valores: `say` (cómo se le cuenta al cliente), `link` (el enlace que tiene que recibir), `cart` o `charge`, a cuál corresponde, y `case`, el paso
 * del caso que quedó abierto (0.92.0): el mensaje que lo cuenta queda anotado como su aviso.
 *
 * También desde la 0.90.0, lo que solo sabe quien la hizo: `found`, si una búsqueda que contestó encontró algo; `sure`, que esa falla no se
 * arregla esperando (la columna ya no está, la clave se venció) y no hacen falta tres para pausarla; `hint`, qué fue lo que pasó, para decir
 * qué revisar (`ActionRunner::check`); y `link`, dónde quedó lo que se creó, para abrirlo desde la prueba (nunca le llega a la IA).
 */
final class ActionOutcome
{
    /** Las claves de los motivos de una falla. */
    public const ERRORS = ['timeout', 'unsafe_url', 'http_4xx', 'http_5xx', 'not_json', 'too_large', 'connection',
        // Las que no son una llamada (0.90.0): hay que volver a conectar la cuenta; la hoja o la herramienta ya no está; cambió desde que
        // se configuró; pide esperar; contestó que no con esos datos; y había muchos chats usándolo y no se alcanzó a llamar. Las dos últimas no son
        // una falla del sistema (`ActionHealth::faultOf`).
        'auth', 'gone', 'changed', 'busy', 'refused', 'no_turn'];

    /** Con estas no se sabe si quedó hecho: una que cambia algo no se intenta otra vez (0.90.0). */
    public const UNSURE = ['timeout', 'connection', 'http_5xx', 'not_json', 'too_large', 'no_result'];

    /**
     * @param  array<string, mixed>  $values
     * @param  array{say?: string, link?: string, cart?: string, charge?: string, case?: string}  $left
     */
    public function __construct(
        public readonly bool $ok,
        public readonly ?int $httpStatus,
        public readonly int $ms,
        public readonly array $values,
        public readonly ?string $error = null,
        public readonly ?string $preview = null,
        public readonly ?string $note = null,
        public readonly ?string $why = null,
        public readonly array $left = [],
        public readonly ?bool $found = null,
        public readonly bool $sure = false,
        public readonly ?string $hint = null,
        public readonly ?string $link = null,
    ) {}

    public static function failed(string $error, int $ms, ?int $httpStatus = null, ?string $preview = null, ?string $note = null, ?string $why = null, bool $sure = false, ?string $hint = null): self
    {
        return new self(false, $httpStatus, $ms, [], $error, $preview, $note, why: $why, sure: $sure, hint: $hint);
    }

    /** Cómo se le cuenta al cliente lo que dejó, con su enlace; null si la acción no lo dice y vale el texto de siempre. */
    public function said(): ?string
    {
        $say = $this->left['say'] ?? null;
        $link = $this->left['link'] ?? '';

        return $say === null || str_contains($say, $link) ? $say : $say."\n".$link;
    }

    /** El motivo en palabras para la persona del equipo (estudio e historial). */
    public static function errorText(?string $error): ?string
    {
        if ($error === null) {
            return null;
        }

        return match ($error) {
            'timeout' => __('El sistema tardó demasiado en responder.'),
            'unsafe_url' => __('La dirección no es pública o no se pudo resolver.'),
            'http_4xx' => __('El sistema rechazó la llamada: revisa la dirección, los datos y la autenticación.'),
            'http_5xx' => __('El sistema tuvo un error al responder.'),
            'not_json' => __('La respuesta no es JSON ni un texto corto.'),
            'too_large' => __('La respuesta es demasiado grande.'),
            'connection' => __('No se pudo conectar con el sistema.'),
            'auth' => __('La cuenta dejó de dar permiso: vuelve a conectarla.'),
            'gone' => __('Lo que usa esta acción ya no existe o no tenemos permiso de verlo.'),
            'changed' => __('Lo que usa esta acción cambió desde que la configuraste: revísala.'),
            'busy' => __('El sistema está recibiendo más de lo que acepta por ahora.'),
            'refused' => __('El sistema contestó que no con esos datos.'),
            'no_turn' => __('Muchos chats la estaban usando a la vez y no alcanzó el turno: no se hizo nada.'),
            // La pone la limpieza (0.81.0), no la llamada: el cliente confirmó y nunca se supo qué contestó el sistema.
            'no_result' => __('No se supo si quedó hecho: revísalo en tu sistema antes de repetirlo.'),
            default => __('No se pudo completar la llamada.'),
        };
    }
}
