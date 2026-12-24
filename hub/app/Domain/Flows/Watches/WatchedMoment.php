<?php

declare(strict_types=1);

namespace App\Domain\Flows\Watches;

use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;

/**
 * Algo que debía pasar y no pasa (0.93.0, docs/diseno/reglas-y-ritmo.md §2): un chat que nadie contesta, una cita que nadie confirma.
 * Con uno de estos empieza una automatización «Cuando algo no pasa»; el disparador dice cuál y cuánto tiempo (`WatchRule`).
 *
 * Cada momento contesta una sola pregunta: qué está esperando ahora y desde cuándo (`waiting`). Lo demás sale de ahí, igual para todos: a
 * quién le toca y quiénes ya están así antes de prenderla (`WatchList`), y si a mitad del recorrido todavía hace falta (`WatchedRun`). Lo
 * que mete a alguien y lo que lo saca son la misma regla: no pueden contradecirse.
 *
 * Para agregar uno: una clase en el módulo dueño del dato, con la etiqueta `TAG` en su `ModuleServiceProvider`, y sus palabras en la
 * pantalla (`flows.watch.<clave>`). Moldes: `Inbox\Watches\ChatUnanswered` («lleva») y `Bookings\Watches\AppointmentUnconfirmed` («falta»).
 */
interface WatchedMoment
{
    public const TAG = 'igr.flows.watched_moment';

    /** Lleva ese tiempo sin pasar: cuenta desde que empezó a esperar. */
    public const AFTER = 'after';

    /** Falta ese tiempo para una fecha y todavía no pasa. */
    public const BEFORE = 'before';

    /** La clave que guarda la automatización: `chat_unanswered`. No se cambia nunca. */
    public function key(): string;

    /** Qué cosa es la que espera, con el nombre que usa `RunSubject`: `chat`, `appointment`, `lead`, `payment_link`, `order`… */
    public function subject(): string;

    /** @return self::AFTER|self::BEFORE */
    public function direction(): string;

    /**
     * Los tiempos que se pueden poner: en qué unidades, el más corto y el más largo (en segundos) y el que sale escrito.
     *
     * @return array{units: list<'minutes'|'hours'|'days'>, min: int, max: int, value: int, unit: 'minutes'|'hours'|'days'}
     */
    public function span(): array;

    /** Si se puede contar solo el tiempo en que el negocio está abierto. Solo tiene sentido en los que «llevan». */
    public function businessHours(): bool;

    /** Si este negocio lo puede usar: sin agenda no hay citas por confirmar. */
    public function available(Workspace $workspace): bool;

    /**
     * Lo propio de este momento (qué canales, qué servicios), ya revisado. Siempre con todas sus claves. Lo que esté mal se dice en
     * `$errors` con la clave del campo.
     *
     * @param  array<string, mixed>  $raw
     * @param  array<string, mixed>  $errors
     * @return array<string, mixed>
     */
    public function settings(Workspace $workspace, array $raw, array &$errors): array;

    /**
     * Lo que se puede elegir hoy en cada campo de `settings` que es una lista, con su nombre: con esto se arma la pantalla, se dice la regla en
     * palabras (`WatchWords`) y se sabe si algo que alguien eligió ya no existe (`FlowGone`). Lo que es de sí o no no va aquí.
     *
     * @return array<string, list<array{value: string, label: string}>>
     */
    public function choices(Workspace $workspace): array;

    /**
     * Lo que la app ya hace sola por lo mismo en este negocio, si está encendido: se lee al armar la regla, con el sitio donde se cambia, para no
     * repetir. No prohíbe nada.
     *
     * @return list<array{text: string, action: string|null, path: string|null}>
     */
    public function alongside(Workspace $workspace): array;

    /**
     * Los datos que trae para los mensajes, con los nombres de `TemplateNeeds::DATA` (`cita`, `cobro`…).
     *
     * @return list<string>
     */
    public function data(): array;

    /** El evento del contrato que tiene la misma forma que `props`: con él la pantalla ofrece sus condiciones. null: ninguno. */
    public function like(): ?string;

    /**
     * Lo que espera ahora mismo, una fila por cosa, con cinco columnas:
     *
     * - `thing_id` y `contact_id`: los ID internos;
     * - `since`: en `after`, desde cuándo espera; en `before`, la fecha que viene (solo las que no han pasado);
     * - `born`: en `before`, desde cuándo está puesta esa fecha. Si se agendó cuando ya faltaba menos, a la regla nunca le llegó su hora y
     *   no entra. NULL si no aplica;
     * - `site_id`: su tienda, o NULL.
     *
     * Filtra siempre por el negocio y corre cada minuto: tiene que usar un índice. No mira el tiempo: de eso se encarga `WatchList`.
     *
     * @param  array<string, mixed>  $settings  lo que devolvió `settings`
     * @param  list<string>|null  $only  solo estas cosas
     */
    public function waiting(Workspace $workspace, array $settings, ?array $only = null): Builder;

    /**
     * Lo que lleva el recorrido, con los mismos nombres y formatos que los eventos y sin datos de la persona. Siempre con el ID de la cosa
     * (`conversation_id`, `appointment_id`…): por él se sabe de qué es el recorrido (`RunSubject`) y sus mensajes traen sus datos.
     *
     * @param  list<string>  $ids
     * @return array<string, array<string, mixed>> por `thing_id`; la que ya no existe no viene
     */
    public function props(Workspace $workspace, array $ids): array;

    /** Lo que espera, en palabras, para los avisos y la revisión de la automatización: «nadie de tu equipo conteste un chat en 30 minutos». */
    public function words(string $time): string;

    /** Por qué entró alguien, dicho en su recorrido: «Llevaba 32 minutos sin respuesta». */
    public function why(string $time): string;

    /**
     * Qué pasó con esa cosa para que ya no espere, y cuándo si se sabe: una clave de `WatchWords::ended` y la hora. Se pregunta una sola vez,
     * cuando un recorrido termina porque ya no hacía falta. null: no se sabe (la borraron, o cambió algo que no se puede decir).
     *
     * @return array{0: string, 1: string|null}|null la hora, como la guarda la base (UTC)
     */
    public function ended(Workspace $workspace, string $thing, CarbonImmutable $since): ?array;
}
