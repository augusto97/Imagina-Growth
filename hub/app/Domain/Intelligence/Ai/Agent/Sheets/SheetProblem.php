<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Sheets;

use App\Domain\Intelligence\Ai\Agent\Data\ActionOutcome;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Sheets\Models\SheetLink;
use App\Domain\Sheets\Support\SheetsError;
use RuntimeException;

/**
 * Por qué el agente no pudo usar la hoja (0.90.0, docs/diseno/conexiones-abiertas.md §2.3 y §2.4), y con qué se arregla. Suma a los motivos
 * de Google (`SheetsError`) los de las columnas elegidas. `detail` es el título de la columna: nunca el de una que la persona no eligió.
 *
 * | Motivo | Qué pasó | Se arregla (`fix`) |
 * |---|---|---|
 * | `auth` | Google Sheets no está conectado o dejó de dar permiso | `connect` |
 * | `gone`, `tab`, `forbidden` | La hoja o la pestaña ya no están, o no hay permiso | `sheet` |
 * | `column` | Una columna elegida ya no está | `columns` |
 * | `repeated` | Ahora hay más o menos columnas con ese título | `columns` |
 * | `room` | No cabe la columna del código | `retry`, cuando agreguen una vacía |
 * | `setup` | Lo activa quien administra la plataforma | — |
 * | `busy`, `connection`, `rejected`, `unknown` | Google no contestó o no aceptó | `retry` |
 */
final class SheetProblem extends RuntimeException
{
    private const FIX = ['auth' => 'connect', 'gone' => 'sheet', 'tab' => 'sheet', 'forbidden' => 'sheet', 'column' => 'columns', 'repeated' => 'columns',
        'room' => 'retry', 'busy' => 'retry', 'connection' => 'retry', 'rejected' => 'retry', 'unknown' => 'retry'];

    private const ERRORS = ['auth' => 'auth', 'gone' => 'gone', 'tab' => 'gone', 'forbidden' => 'gone', 'column' => 'changed', 'repeated' => 'changed', 'room' => 'changed',
        'rejected' => 'changed', 'busy' => 'busy', 'unknown' => 'no_result'];

    /** Los que no se arreglan esperando. */
    private const SURE = ['auth', 'gone', 'tab', 'forbidden', 'setup', 'column', 'repeated', 'room'];

    public function __construct(public readonly string $reason, public readonly string $detail = '', string $file = '', string $tab = '')
    {
        parent::__construct(self::text($reason, $detail, $file, $tab));
    }

    public function sure(): bool
    {
        return in_array($this->reason, self::SURE, true);
    }

    public function outcome(int $ms): ActionOutcome
    {
        return ActionOutcome::failed(self::ERRORS[$this->reason] ?? 'connection', $ms, preview: $this->getMessage(), sure: $this->sure(), hint: $this->reason);
    }

    /** El botón que lo arregla, o null si no está en sus manos. */
    public static function fix(?string $reason): ?string
    {
        return self::FIX[(string) $reason] ?? null;
    }

    /** Qué revisar en una acción de hojas que falló (`ActionRunner::check`). */
    public static function check(AgentAction $action, ?SheetLink $link): string
    {
        if ($link === null) {
            return self::text('gone');
        }
        $reason = (string) ($link->problem ?? $action->fail_hint ?? '');
        $reason = $reason !== '' ? $reason : (array_search($action->fail_error, self::ERRORS, true) ?: 'connection');

        return self::text($reason, $link->problem === $reason ? (string) $link->problem_detail : '', $link->file_name, $link->tab_name);
    }

    /**
     * La hoja de una acción, para el estudio.
     *
     * @return array{file_id: string, file_name: string, tab_id: int, tab_name: string, url: string}|null
     */
    public static function sheet(?SheetLink $link): ?array
    {
        return $link === null ? null : ['file_id' => $link->file_id, 'file_name' => $link->file_name, 'tab_id' => $link->tab_id, 'tab_name' => $link->tab_name,
            'url' => 'https://docs.google.com/spreadsheets/d/'.rawurlencode($link->file_id).'/edit#gid='.$link->tab_id];
    }

    /**
     * Lo que le pasa a esa hoja y el botón que lo arregla, o null si está bien.
     *
     * @return array{reason: string, text: string, fix: string|null}|null
     */
    public static function view(AgentAction $action, ?SheetLink $link): ?array
    {
        $reason = $link === null ? 'gone' : ($link->problem ?? ($action->down_since !== null ? $action->fail_hint : null));

        return $reason === null ? null : ['reason' => $reason, 'text' => self::check($action, $link), 'fix' => self::fix($reason)];
    }

    public static function text(string $reason, string $detail = '', string $file = '', string $tab = ''): string
    {
        $names = ['column' => $detail, 'file' => $file !== '' ? $file : __('tu hoja'), 'tab' => $tab];

        return match ($reason) {
            'gone' => $file === '' ? SheetsError::text('gone') : __('No encontramos la hoja «:file»: se borró o ya no tenemos permiso de abrirla. Elige otra, o elígela de nuevo.', $names),
            'tab' => $file === '' ? SheetsError::text('tab') : __('En «:file» ya no está la pestaña «:tab». Elige otra.', $names),
            'forbidden' => $file === '' ? SheetsError::text('forbidden') : __('Google no nos deja usar «:file» con la cuenta conectada. Elígela otra vez, o dale permiso de editarla a esa cuenta.', $names),
            'column' => __('En «:file» ya no está la columna «:column». Vuelve a ponerle ese título, o elige otra vez las columnas.', $names),
            'repeated' => __('En «:file» cambió cuántas columnas se llaman «:column» y no sabemos cuál usar. Ponles nombres distintos, o elige otra vez las columnas.', $names),
            'room' => __('En «:file» no cabe la columna donde guardamos el código de cada anotación. Agrega una columna vacía al final y prueba otra vez.', $names),
            'rejected' => __('Google no aceptó lo que quisimos escribir en «:file». Prueba otra vez y, si sigue igual, elige otra hoja.', $names),
            'busy' => __('Google está recibiendo muchas consultas en este momento. Suele pasar en un minuto.'),
            'connection' => __('Google no contestó. Suele volver en unos minutos.'),
            'unknown' => __('Google no contestó al anotar y no pudimos comprobar si quedó. Revisa «:file» antes de anotarlo a mano.', $names),
            default => SheetsError::text($reason),
        };
    }
}
