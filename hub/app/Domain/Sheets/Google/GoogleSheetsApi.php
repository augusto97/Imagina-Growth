<?php

declare(strict_types=1);

namespace App\Domain\Sheets\Google;

use App\Domain\Connections\Models\OAuthConnection;
use App\Domain\Connections\Support\ConnectionError;
use App\Domain\Connections\Support\ConnectionTokens;
use App\Domain\Sheets\Contracts\SheetsApi;
use App\Domain\Sheets\Data\SheetCell;
use App\Domain\Sheets\Data\SheetChanges;
use App\Domain\Sheets\Data\SheetColumn;
use App\Domain\Sheets\Data\SheetDate;
use App\Domain\Sheets\Data\SheetFile;
use App\Domain\Sheets\Data\SheetGlance;
use App\Domain\Sheets\Data\SheetTab;
use App\Domain\Sheets\Support\SheetsConnection;
use App\Domain\Sheets\Support\SheetsError;
use App\Domain\Sheets\Support\SheetsSetup;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Google Sheets API v4 (https://developers.google.com/workspace/sheets/api/reference/rest) con la cuenta de cada negocio y el permiso
 * `drive.file`: solo las hojas que creó la app o que la persona eligió.
 *
 * - Una pestaña se lee y se escribe por su número (`gridRange`, `sheetId`), nunca por su nombre: la persona la puede renombrar.
 * - Lo que se escribe va en `stringValue`, `numberValue` o `boolValue`: un texto que empieza por «=» se ve como texto y nunca es una fórmula.
 * - Google deja 300 lecturas y 300 escrituras por minuto en **toda** la plataforma, y 60 por cuenta. Se cuentan aquí antes de llamar
 *   (`take`), y lo que corre solo por debajo (`columns`, `glance`, y `change` si nadie espera) deja sitio para lo que alguien está
 *   esperando.
 */
final class GoogleSheetsApi implements SheetsApi
{
    /** Por minuto, con un margen sobre lo que deja Google: toda la plataforma y una cuenta. */
    public const PER_MINUTE = ['platform' => 285, 'account' => 55];

    /** Lo que corre solo usa como mucho esta parte. */
    private const BACKGROUND_SHARE = 0.8;

    private const FILE_FIELDS = 'spreadsheetId,spreadsheetUrl,properties.title,sheets.properties(sheetId,title,hidden,sheetType,gridProperties(rowCount,columnCount))';

    /** Google corta en 50.000 caracteres por celda; nadie lee tanto en una hoja. */
    private const CELL_MAX = 10_000;

    private const TITLE_MAX = 100;

    /** Con las que nace una pestaña. Se deja sitio a la derecha para las que agregue la persona y las que se pidan después. */
    private const TAB_COLUMNS = 26;

    private const SPARE_COLUMNS = 10;

    public function __construct(private readonly ConnectionTokens $tokens) {}

    public function connected(string $workspaceId): bool
    {
        return SheetsConnection::usable($workspaceId) !== null;
    }

    public function create(string $workspaceId, string $name, string $tab, array $columns): SheetFile
    {
        $workspace = Workspace::query()->find($workspaceId);
        $body = [
            'properties' => ['title' => self::title($name, 200), 'locale' => 'es_'.strtoupper($workspace->country ?? 'CO'), 'timeZone' => $workspace->timezone ?? 'America/Bogota'],
            'sheets' => [['properties' => ['title' => self::title($tab), 'gridProperties' => ['rowCount' => 1000, 'columnCount' => self::width($columns), 'frozenRowCount' => 1]],
                'data' => [['startRow' => 0, 'startColumn' => 0, 'rowData' => [self::titleRow($columns)]]]]],
        ];
        $file = null;
        try {
            $file = self::file($this->send($workspaceId, 'write', 'POST', '', $body, ['fields' => self::FILE_FIELDS]));
        } catch (SheetsError $e) {
            if ($e->reason !== 'rejected') {
                throw new SheetsError($e->reason, $e->retryAfter, true);
            }
        }
        if ($file === null) {
            // Google no tiene la hoja en el español de todos los países: sin él, los números y las fechas se ven igual, con otro punto y coma.
            unset($body['properties']['locale']);
            $file = self::file($this->send($workspaceId, 'write', 'POST', '', $body, ['fields' => self::FILE_FIELDS]));
        }
        $tabId = $file->tabs[0]->id ?? 0;
        if (($formats = self::formats($tabId, $columns)) !== []) {
            try {
                $this->batch($workspaceId, $file->id, $formats);
            } catch (SheetsError $e) {
                // La hoja ya existe y ya tiene sus títulos: lo que falta es cómo se ven las fechas. No se tira por eso.
                report($e);
            }
        }

        return $file;
    }

    public function open(string $workspaceId, string $fileId): SheetFile
    {
        return self::file($this->send($workspaceId, 'read', 'GET', '/'.self::id($fileId), null, ['fields' => self::FILE_FIELDS]));
    }

    public function addTab(string $workspaceId, string $fileId, string $name, array $columns): SheetTab
    {
        $file = $this->open($workspaceId, $fileId);
        $taken = array_map(fn (SheetTab $t): string => mb_strtolower($t->name), [...$file->tabs, ...$file->hidden]);
        $title = $base = self::title($name);
        for ($n = 2; in_array(mb_strtolower($title), $taken, true); $n++) {
            $title = self::title($base, self::TITLE_MAX - 4).' '.$n;
        }
        // El número lo elegimos nosotros: así la pestaña, sus títulos y sus formatos quedan en una sola llamada, o no queda nada.
        $id = random_int(1_000, 2_000_000_000);
        $this->batch($workspaceId, $fileId, [
            ['addSheet' => ['properties' => ['sheetId' => $id, 'title' => $title, 'gridProperties' => ['rowCount' => 1000, 'columnCount' => self::width($columns), 'frozenRowCount' => 1]]]],
            ['updateCells' => ['start' => ['sheetId' => $id, 'rowIndex' => 0, 'columnIndex' => 0], 'rows' => [self::titleRow($columns)], 'fields' => 'userEnteredValue,userEnteredFormat.textFormat.bold']],
            ...self::formats($id, $columns),
        ]);

        return new SheetTab($id, $title, 1000, self::width($columns));
    }

    public function addColumns(string $workspaceId, string $fileId, int $tabId, int $row, int $column, array $columns): void
    {
        if ($columns === []) {
            return;
        }
        $this->writing($workspaceId, $fileId, $tabId, [
            ['updateCells' => ['start' => ['sheetId' => $tabId, 'rowIndex' => $row, 'columnIndex' => $column], 'rows' => [self::titleRow($columns)], 'fields' => 'userEnteredValue,userEnteredFormat.textFormat.bold']],
            ...self::formats($tabId, $columns, $row + 1, $column),
        ], false);
    }

    public function rows(string $workspaceId, string $fileId, int $tabId, int $maxRows, int $maxColumns): array
    {
        $tab = $this->tab($workspaceId, $fileId, $tabId, false);
        $range = ['sheetId' => $tabId, 'startRowIndex' => 0, 'endRowIndex' => min(max(1, $maxRows), $tab->rows), 'startColumnIndex' => 0, 'endColumnIndex' => min(max(1, $maxColumns), $tab->columns)];
        $rows = $this->values($workspaceId, $fileId, [$range], 'ROWS', false)[0] ?? [];
        $width = $rows === [] ? 0 : max(array_map('count', $rows));

        return array_map(fn (array $row): array => array_pad($row, $width, ''), $rows);
    }

    public function columns(string $workspaceId, string $fileId, int $tabId, array $columns, int $maxRows): array
    {
        $tab = $this->tab($workspaceId, $fileId, $tabId, true);
        $wanted = array_values(array_unique(array_filter($columns, fn (int $c): bool => $c >= 0 && $c < $tab->columns)));
        $out = array_fill_keys(array_values(array_unique($columns)), []);
        if ($wanted !== []) {
            $ranges = array_map(fn (int $c): array => ['sheetId' => $tabId, 'startRowIndex' => 0, 'endRowIndex' => min(max(1, $maxRows), $tab->rows), 'startColumnIndex' => $c, 'endColumnIndex' => $c + 1], $wanted);
            foreach ($this->values($workspaceId, $fileId, $ranges, 'COLUMNS', true) as $column => $read) {
                $out[$column] = $read[0] ?? [];
            }
        }
        $height = max([0, ...array_map('count', $out)]);

        return array_map(fn (array $cells): array => array_pad($cells, $height, ''), $out);
    }

    public function glance(string $workspaceId, string $fileId, int $tabId, int $headRows, ?int $column = null): SheetGlance
    {
        $headRows = max(1, $headRows);
        $ranges = [['sheetId' => $tabId, 'startRowIndex' => 0, 'endRowIndex' => $headRows]];
        if ($column !== null) {
            $ranges[] = ['sheetId' => $tabId, 'startRowIndex' => $headRows, 'startColumnIndex' => $column, 'endColumnIndex' => $column + 1];
        }
        try {
            $read = $this->values($workspaceId, $fileId, $ranges, 'ROWS', true, 'startRowIndex');
        } catch (SheetsError $e) {
            if ($e->reason !== 'rejected') {
                throw $e;
            }
            // O quitaron la pestaña, o la dejaron más corta que lo que se pidió: se mira y se pide solo lo que hay.
            $tab = $this->tab($workspaceId, $fileId, $tabId, true);
            $ranges[0]['endRowIndex'] = min($headRows, max(1, $tab->rows));
            $read = $this->values($workspaceId, $fileId, $tab->rows > $headRows && $column !== null && $column < $tab->columns ? $ranges : [$ranges[0]], 'ROWS', true, 'startRowIndex');
        }
        $head = $read[0] ?? [];
        $codes = [];
        foreach ($column === null ? [] : [0 => array_map(fn (array $row): array => [$row[$column] ?? ''], $head), $headRows => $read[$headRows] ?? []] as $from => $rows) {
            foreach ($rows as $i => $row) {
                if (($row[0] ?? '') !== '') {
                    $codes[$from + $i] = $row[0];
                }
            }
        }

        return new SheetGlance($head, $codes);
    }

    public function change(string $workspaceId, string $fileId, int $tabId, SheetChanges $changes, bool $waiting = false): void
    {
        $requests = [];
        foreach (self::runs($changes->cells) as [$row, $column, $values]) {
            $requests[] = ['updateCells' => ['start' => ['sheetId' => $tabId, 'rowIndex' => $row, 'columnIndex' => $column],
                'rows' => [['values' => array_map(fn ($v): object => (object) self::cell($v, false), $values)]], 'fields' => 'userEnteredValue']];
        }
        if ($changes->rows !== []) {
            $requests[] = ['appendCells' => ['sheetId' => $tabId,
                'rows' => array_map(fn (array $row): array => ['values' => array_map(fn ($v, int $c): object => (object) self::cell($v, $changes->styled, $changes->looks[$c] ?? null), $row, array_keys($row))], $changes->rows),
                'fields' => $changes->styled ? 'userEnteredValue,userEnteredFormat.numberFormat' : 'userEnteredValue']];
        }
        if ($requests !== []) {
            $this->writing($workspaceId, $fileId, $tabId, $requests, ! $waiting);
        }
    }

    /** @param list<array<string, mixed>> $requests */
    private function writing(string $workspaceId, string $fileId, int $tabId, array $requests, bool $background): void
    {
        try {
            $this->batch($workspaceId, $fileId, $requests, $background);
        } catch (SheetsError $e) {
            if ($e->reason === 'rejected') {
                // ¿Quitaron la pestaña? Google contesta lo mismo que a una fila que ya no está.
                $this->tab($workspaceId, $fileId, $tabId, $background);
            }
            throw $e;
        }
    }

    /** @param list<SheetColumn> $columns */
    private static function width(array $columns): int
    {
        return max(self::TAB_COLUMNS, count($columns) + self::SPARE_COLUMNS);
    }

    private function tab(string $workspaceId, string $fileId, int $tabId, bool $background): SheetTab
    {
        return self::file($this->send($workspaceId, 'read', 'GET', '/'.self::id($fileId), null, ['fields' => self::FILE_FIELDS], $background))->tab($tabId) ?? throw new SheetsError('tab');
    }

    /**
     * @param  list<array<string, int>>  $ranges
     * @param  'startColumnIndex'|'startRowIndex'  $by  lo que distingue un rango de otro
     * @return array<int, list<list<string>>> por la primera columna (o fila) de cada rango
     */
    private function values(string $workspaceId, string $fileId, array $ranges, string $dimension, bool $background, string $by = 'startColumnIndex'): array
    {
        $answer = $this->send($workspaceId, 'read', 'POST', '/'.self::id($fileId).'/values:batchGetByDataFilter',
            ['dataFilters' => array_map(fn (array $r): array => ['gridRange' => $r], $ranges), 'majorDimension' => $dimension, 'valueRenderOption' => 'FORMATTED_VALUE'], [], $background);
        $out = [];
        foreach ((array) ($answer['valueRanges'] ?? []) as $i => $matched) {
            // Google no promete el orden: cada respuesta dice a cuál rango corresponde. Un cero puede no venir escrito.
            $range = $matched['dataFilters'][0]['gridRange'] ?? null;
            $at = is_array($range) ? (int) ($range[$by] ?? 0) : ($ranges[$i][$by] ?? 0);
            $out[$at] = array_map(fn ($line): array => array_map(fn ($v): string => is_scalar($v) ? (string) $v : '', array_values((array) $line)), array_values((array) ($matched['valueRange']['values'] ?? [])));
        }

        return $out;
    }

    /**
     * @param  list<array<string, mixed>>  $requests
     */
    private function batch(string $workspaceId, string $fileId, array $requests, bool $background = false): void
    {
        $this->send($workspaceId, 'write', 'POST', '/'.self::id($fileId).':batchUpdate', ['requests' => $requests], ['fields' => 'spreadsheetId'], $background);
    }

    /**
     * @param  array<string, mixed>|null  $body
     * @param  array<string, string>  $query
     * @return array<string, mixed>
     */
    private function send(string $workspaceId, string $kind, string $method, string $path, ?array $body, array $query, bool $background = false): array
    {
        $connection = SheetsConnection::usable($workspaceId) ?? throw new SheetsError('auth');
        self::take($kind, $connection, $background);
        $url = config('igr-connections.google.sheets_url').$path.($query === [] ? '' : '?'.http_build_query($query));
        $response = $this->request($method, $url, $body, $this->token($connection));
        if ($response->status() === 401) {
            // El permiso se venció antes de lo que dijo Google: se renueva una vez. Si ya no sirve, `renew` marca la conexión y avisa.
            $response = $this->request($method, $url, $body, $this->token($connection, true));
        }
        if ($response->successful()) {
            SheetsSetup::works();

            return (array) $response->json();
        }
        $error = self::error($response);
        if ($error->reason === 'setup') {
            SheetsSetup::missing();
        }

        throw $error;
    }

    /** @param array<string, mixed>|null $body */
    private function request(string $method, string $url, ?array $body, string $token): Response
    {
        try {
            return Http::withToken($token)->acceptJson()->connectTimeout(5)->timeout(20)->send($method, $url, $body === null ? [] : ['json' => $body]);
        } catch (ConnectionException) {
            throw new SheetsError('connection');
        }
    }

    private function token(OAuthConnection $connection, bool $renew = false): string
    {
        try {
            return $renew ? $this->tokens->renew($connection)->accessToken : $this->tokens->accessToken($connection);
        } catch (ConnectionError $e) {
            throw new SheetsError($e->permanent ? 'auth' : 'connection');
        }
    }

    private static function take(string $kind, OAuthConnection $connection, bool $background): void
    {
        $share = $background ? self::BACKGROUND_SHARE : 1;
        $keys = ['sheets:'.$kind => self::PER_MINUTE['platform'], 'sheets:'.$kind.':'.$connection->id => self::PER_MINUTE['account']];
        foreach ($keys as $key => $max) {
            if (RateLimiter::tooManyAttempts($key, (int) floor($max * $share))) {
                throw new SheetsError('busy', max(1, RateLimiter::availableIn($key)));
            }
        }
        foreach (array_keys($keys) as $key) {
            RateLimiter::hit($key, 60);
        }
    }

    private static function error(Response $response): SheetsError
    {
        $code = '';
        foreach ((array) $response->json('error.details') as $detail) {
            $code = is_array($detail) && is_string($detail['reason'] ?? null) ? $detail['reason'] : $code;
        }

        return match (true) {
            $response->status() === 401, $code === 'ACCESS_TOKEN_SCOPE_INSUFFICIENT' => new SheetsError('auth'),
            $response->status() === 404 => new SheetsError('gone'),
            $response->status() === 429 => new SheetsError('busy', self::seconds($response->header('Retry-After'))),
            $response->status() === 403 => new SheetsError($code === 'SERVICE_DISABLED' ? 'setup' : 'forbidden'),
            $response->clientError() => new SheetsError('rejected'),
            default => new SheetsError('connection'),
        };
    }

    private static function seconds(string $header): int
    {
        return is_numeric($header) ? min(300, max(1, (int) $header)) : 60;
    }

    /** @param array<string, mixed> $answer */
    private static function file(array $answer): SheetFile
    {
        [$tabs, $hidden] = [[], []];
        foreach ((array) ($answer['sheets'] ?? []) as $sheet) {
            $p = (array) ($sheet['properties'] ?? []);
            // Un gráfico en su propia pestaña o una conexión de datos no tienen celdas.
            if (($p['sheetType'] ?? 'GRID') === 'GRID') {
                $tab = new SheetTab((int) ($p['sheetId'] ?? 0), (string) ($p['title'] ?? ''), (int) ($p['gridProperties']['rowCount'] ?? 0), (int) ($p['gridProperties']['columnCount'] ?? 0));
                ($p['hidden'] ?? false) === true ? $hidden[] = $tab : $tabs[] = $tab;
            }
        }
        $id = (string) ($answer['spreadsheetId'] ?? '');

        return new SheetFile($id, (string) ($answer['properties']['title'] ?? ''), (string) ($answer['spreadsheetUrl'] ?? 'https://docs.google.com/spreadsheets/d/'.$id.'/edit'), $tabs, $hidden);
    }

    /** El id va en la dirección: uno con otra forma no se llama. */
    private static function id(string $fileId): string
    {
        return preg_match('/^[A-Za-z0-9_-]{8,128}$/', $fileId) === 1 ? $fileId : throw new SheetsError('gone');
    }

    private static function title(string $name, int $max = self::TITLE_MAX): string
    {
        $clean = trim(mb_substr(trim((string) preg_replace('/\s+/u', ' ', $name)), 0, $max));

        return $clean !== '' ? $clean : __('Hoja');
    }

    /**
     * @param  list<SheetColumn>  $columns
     * @return array{values: list<array<string, mixed>>}
     */
    private static function titleRow(array $columns): array
    {
        return ['values' => array_map(fn (SheetColumn $c): array => ['userEnteredValue' => ['stringValue' => $c->title], 'userEnteredFormat' => ['textFormat' => ['bold' => true]]], $columns)];
    }

    /**
     * Cómo se ve cada columna, debajo de los títulos.
     *
     * @param  list<SheetColumn>  $columns
     * @return list<array<string, mixed>>
     */
    private static function formats(int $tabId, array $columns, int $row = 1, int $from = 0): array
    {
        $out = [];
        foreach ($columns as $i => $column) {
            $format = self::look($column);
            if ($format !== null) {
                $out[] = ['repeatCell' => ['range' => ['sheetId' => $tabId, 'startRowIndex' => $row, 'startColumnIndex' => $from + $i, 'endColumnIndex' => $from + $i + 1],
                    'cell' => ['userEnteredFormat' => ['numberFormat' => $format]], 'fields' => 'userEnteredFormat.numberFormat']];
            }
        }

        return $out;
    }

    /** @return array{type: string, pattern: string}|null */
    private static function look(SheetColumn $column): ?array
    {
        return match ($column->kind) {
            'date' => self::format('DATE'), 'datetime' => self::format('DATE_TIME'),
            'money' => self::format('NUMBER', $column->decimals), default => null,
        };
    }

    /** @return array{type: string, pattern: string} */
    private static function format(string $type, int $decimals = 0): array
    {
        return ['type' => $type, 'pattern' => match ($type) {
            'DATE' => 'dd/mm/yyyy', 'DATE_TIME' => 'dd/mm/yyyy hh:mm', default => $decimals > 0 ? '#,##0.'.str_repeat('0', $decimals) : '#,##0',
        }];
    }

    /** @return array<string, mixed> */
    private static function cell(string|int|float|bool|SheetDate|null $value, bool $styled, ?SheetColumn $column = null): array
    {
        if ($styled && $column !== null) {
            $look = self::look($column);

            return self::cell($value, false) + ($look === null ? [] : ['userEnteredFormat' => ['numberFormat' => $look]]);
        }

        return match (true) {
            $value === null => [],
            $value instanceof SheetDate => ['userEnteredValue' => ['numberValue' => $value->serial()]] + ($styled ? ['userEnteredFormat' => ['numberFormat' => self::format($value->withTime ? 'DATE_TIME' : 'DATE')]] : []),
            is_bool($value) => ['userEnteredValue' => ['boolValue' => $value]],
            is_string($value) => ['userEnteredValue' => ['stringValue' => mb_substr($value, 0, self::CELL_MAX)]],
            default => ['userEnteredValue' => ['numberValue' => $value]] + ($styled ? ['userEnteredFormat' => ['numberFormat' => self::format('NUMBER', floor((float) $value) === (float) $value ? 0 : 2)]] : []),
        };
    }

    /**
     * Las celdas seguidas de una misma fila van juntas.
     *
     * @param  list<SheetCell>  $cells
     * @return list<array{0: int, 1: int, 2: list<string|int|float|bool|SheetDate|null>}>
     */
    private static function runs(array $cells): array
    {
        usort($cells, fn (SheetCell $a, SheetCell $b): int => [$a->row, $a->column] <=> [$b->row, $b->column]);
        $out = [];
        $run = null;
        foreach ($cells as $cell) {
            if ($run !== null && $run[0] === $cell->row && $cell->column === $run[1] + count($run[2])) {
                $run = [$run[0], $run[1], [...$run[2], $cell->value]];

                continue;
            }
            if ($run !== null) {
                $out[] = $run;
            }
            $run = [$cell->row, $cell->column, [$cell->value]];
        }

        return $run === null ? $out : [...$out, $run];
    }
}
