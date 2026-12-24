<?php

declare(strict_types=1);

namespace App\Domain\Sheets\Contracts;

use App\Domain\Sheets\Data\SheetChanges;
use App\Domain\Sheets\Data\SheetColumn;
use App\Domain\Sheets\Data\SheetFile;
use App\Domain\Sheets\Data\SheetGlance;
use App\Domain\Sheets\Data\SheetTab;
use App\Domain\Sheets\Support\SheetsError;

/**
 * Las hojas de cálculo de un espacio de trabajo (0.90.0, docs/diseno/conexiones-abiertas.md §2). La única puerta hacia Google Sheets:
 * nadie más llama a su API. En las pruebas, `FakeSheets::install()`.
 *
 * Una pestaña se nombra por su **número**, que no cambia aunque la persona la renombre. Una fila o una columna, por su posición desde
 * cero: la fila 0 es la de los títulos. Todo método lanza `SheetsError` con su motivo.
 */
interface SheetsApi
{
    /** ¿Hay una cuenta conectada que todavía da permiso? No llama a Google. */
    public function connected(string $workspaceId): bool;

    /**
     * Una hoja nueva con una pestaña y sus títulos.
     *
     * @param  list<SheetColumn>  $columns
     *
     * @throws SheetsError
     */
    public function create(string $workspaceId, string $name, string $tab, array $columns): SheetFile;

    /**
     * Cómo se llama ahora y qué pestañas tiene: las que tienen celdas, con las ocultas aparte (`SheetFile::$hidden`).
     *
     * @throws SheetsError
     */
    public function open(string $workspaceId, string $fileId): SheetFile;

    /**
     * Una pestaña nueva, al final, con sus títulos.
     *
     * @param  list<SheetColumn>  $columns
     *
     * @throws SheetsError
     */
    public function addTab(string $workspaceId, string $fileId, string $name, array $columns): SheetTab;

    /**
     * Columnas nuevas en una pestaña que ya se usa, una al lado de la otra desde `$column`: su título en la fila `$row` y, de ahí para abajo,
     * cómo se ve cada una. Escribe encima de lo que haya: el sitio lo busca quien llama.
     *
     * @param  list<SheetColumn>  $columns
     *
     * @throws SheetsError `rejected` si no caben
     */
    public function addColumns(string $workspaceId, string $fileId, int $tabId, int $row, int $column, array $columns): void;

    /**
     * Las filas como se ven en la hoja («$ 45.000», «24/12/2026»), con los títulos primero. Todas traen el mismo ancho; las vacías del
     * final no vienen.
     *
     * @return list<list<string>>
     *
     * @throws SheetsError
     */
    public function rows(string $workspaceId, string $fileId, int $tabId, int $maxRows, int $maxColumns): array;

    /**
     * Solo algunas columnas, de arriba abajo y con su título primero. Todas traen el mismo largo.
     *
     * @param  list<int>  $columns
     * @return array<int, list<string>> por el número de la columna
     *
     * @throws SheetsError
     */
    public function columns(string $workspaceId, string $fileId, int $tabId, array $columns, int $maxRows): array;

    /**
     * Las primeras filas completas y, si se pide, una columna hasta el final, en **una** sola lectura. Para lo que corre solo: `columns` y
     * `rows` cuestan dos.
     *
     * @param  int|null  $column  la columna que se lee entera (la del código)
     *
     * @throws SheetsError
     */
    public function glance(string $workspaceId, string $fileId, int $tabId, int $headRows, ?int $column = null): SheetGlance;

    /**
     * Corrige celdas y agrega filas en **una** sola llamada: o queda todo o no queda nada. Un texto nunca se vuelve una fórmula.
     *
     * @param  bool  $waiting  alguien está esperando (el agente en un chat); si no, deja sitio en los topes de Google para quien sí
     *
     * @throws SheetsError
     */
    public function change(string $workspaceId, string $fileId, int $tabId, SheetChanges $changes, bool $waiting = false): void;
}
