<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Runners;

use App\Domain\Intelligence\Ai\Agent\Data\ActionCall;
use App\Domain\Intelligence\Ai\Agent\Data\ActionOutcome;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSheetRow;
use App\Domain\Intelligence\Ai\Agent\Sheets\SheetProblem;
use App\Domain\Intelligence\Ai\Agent\Support\ActionTemplate;
use App\Domain\Intelligence\Ai\Agent\Support\AskedSummary;
use App\Domain\Intelligence\Ai\Agent\Support\ChatLink;
use App\Domain\Intelligence\Ai\Agent\Support\ProposedAction;
use App\Domain\Sheets\Contracts\SheetsApi;
use App\Domain\Sheets\Data\SheetCell;
use App\Domain\Sheets\Data\SheetChanges;
use App\Domain\Sheets\Data\SheetDate;
use App\Domain\Sheets\Models\SheetLink;
use App\Domain\Sheets\Support\SheetCopy;
use App\Domain\Sheets\Support\SheetSearch;
use App\Domain\Sheets\Support\SheetsError;
use App\Domain\Sheets\Support\SheetTable;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * «Anotar en una hoja» (0.90.0, docs/diseno/conexiones-abiertas.md §2.4): una fila nueva con lo que pidió la persona y lo que pone la app (la
 * fecha, su nombre, su teléfono, el enlace del chat y un código).
 *
 * - **Una sola vez.** Lo mismo de la misma persona en 24 horas no se anota otra vez (`AgentSheetRow`), salvo que diga que quiere otro igual
 *   (`otro_igual`). Si Google no contesta al escribir, se busca el código en la hoja antes de decir nada: está, no está y se intenta otra vez,
 *   o no se pudo mirar y así se dice.
 * - Solo se escriben las columnas elegidas, por su título. Las demás quedan como están. En una pestaña vacía se ponen también los títulos.
 *
 * `SheetLink` (`use = append`): `columns` = `[{title, n, of, source}]` (`source` = `field:<clave>`, `date`, `name`, `phone`, `email`, `chat` o
 * `code`) y `options` = `{header_row, code}` (`code`: el título de la columna que agrega la app para el código; null si va en una de la persona).
 */
final class SheetAppendRunner extends SheetRunner implements DoneOnce, ShowsCall
{
    /** Lo que llena la app. */
    public const PUTS = ['date', 'name', 'phone', 'email', 'chat', 'code'];

    public const FIELD = 'field:';

    /** El dato extra con el que la IA dice que la persona quiere otro igual. */
    public const AGAIN = 'otro_igual';

    /** Con esto empieza el código de una fila de prueba: solo esas se pueden quitar desde la app. */
    public const TEST_CODE = 'PRUEBA-';

    private const ONCE_HOURS = 24;

    /** Filas y columnas donde se buscan los títulos al escribir. */
    private const TOP_ROWS = 60;

    private const WIDE = 100;

    /** Hasta qué fila se busca un código. */
    private const SCAN_ROWS = 50000;

    /** Segundos después de los que no se le insiste a Google: hay alguien esperando. */
    private const PATIENCE = 20;

    public function __construct(private readonly SheetsApi $sheets) {}

    public static function codeTitle(): string
    {
        return __('Código de registro');
    }

    public static function codeLabel(): string
    {
        return __('Código');
    }

    public function type(): string
    {
        return 'sheet_append';
    }

    public function schema(AgentAction $action): array
    {
        $schema = parent::schema($action);
        $schema['properties']->{self::AGAIN} = ['type' => 'boolean',
            'description' => 'true solo si esto mismo ya había quedado anotado y la persona dijo que quiere otro igual además de ese; si no, false.'];
        $schema['required'][] = self::AGAIN;

        return $schema;
    }

    public function values(AgentAction $action, array $input): array
    {
        [$values, $problem] = parent::values($action, $input);
        if ($problem === null && in_array($input[self::AGAIN] ?? null, [true, 'true', 1], true)) {
            $values[self::AGAIN] = true;
        }

        return [$values, $problem];
    }

    public function summary(ActionCall $call): string
    {
        $written = ActionTemplate::text((string) $call->action->confirm_template, $call->vars);

        return $written !== '' ? $written : AskedSummary::text(isset($call->values[self::AGAIN]) ? __('Voy a anotar otro igual:') : __('Voy a anotar esto:'), $call);
    }

    /** Los datos que dio la persona. Que pida otro igual al que ya estaba anotado también lo tiene que saber quien autoriza. */
    public function fields(ActionCall $call): array
    {
        $out = ProposedAction::asked($call->action, parent::schema($call->action), array_diff_key($call->values, [self::AGAIN => true]));
        if (isset($call->values[self::AGAIN])) {
            $out[] = ['key' => self::AGAIN, 'label' => __('Otro igual'), 'type' => 'other', 'options' => [], 'value' => true, 'text' => __('Sí, ya había uno anotado'), 'required' => false, 'editable' => false];
        }

        return $out;
    }

    public function cannot(ActionCall $call): ?string
    {
        return null;
    }

    /** La fila como va a quedar, con el título de cada columna. */
    public function preview(ActionCall $call): array
    {
        $link = self::link($call->action);

        return $link === null ? [] : ['en' => $link->file_name.' · '.$link->tab_name, 'fila' => array_column($this->row($call), 'value', 'title')];
    }

    /**
     * La misma fila, columna por columna. El código se sabe después de escribirla.
     *
     * @return list<array{title: string, value: string}>
     */
    public function row(ActionCall $call, ?string $code = null): array
    {
        $link = self::link($call->action);

        return $link === null ? [] : array_map(fn (array $c): array => ['title' => $c['title'], 'value' => $c['source'] === 'code' ? ($code ?? __('Lo pone la app')) : self::seen($c['value'])], $this->filled($link, $call, ''));
    }

    public function done(ActionCall $call): ?ActionOutcome
    {
        $link = self::link($call->action);
        $before = $link === null || isset($call->values[self::AGAIN]) ? null : self::before($link, $call);
        if ($before === null || $before->status !== 'written') {
            return null;
        }
        try {
            if (! $this->sits($link, $before->code)) {
                // Alguien la quitó de la hoja: ya no está anotado.
                $before->delete();

                return null;
            }
        } catch (SheetsError|SheetProblem) {
            // No se pudo mirar: vale lo que se sabe.
        }

        return self::already($before, 0);
    }

    public function run(ActionCall $call): ActionOutcome
    {
        $started = microtime(true);
        $link = self::link($call->action);
        if ($link === null) {
            return (new SheetProblem('gone'))->outcome(self::ms($started));
        }
        try {
            if ($call->isTest) {
                $code = self::TEST_CODE.substr(strtoupper((string) Str::ulid()), -4);
                $this->write($link, $call, $code, $started);

                return self::noted($code, self::ms($started));
            }
            $outcome = Cache::lock('igr-agent:sheet-append:'.$call->action->id.':'.self::person($call), 60)->block(10, fn (): ActionOutcome => $this->once($link, $call, $started));
        } catch (LockTimeoutException) {
            return (new SheetProblem('busy'))->outcome(self::ms($started));
        } catch (SheetProblem $e) {
            self::failed($link, $e, $call);

            return $e->outcome(self::ms($started));
        }
        self::worked($link, $call);

        return $outcome;
    }

    public function look(SheetLink $link): void
    {
        try {
            $this->place($link);
        } catch (SheetsError $e) {
            throw self::problem($e, $link);
        }
    }

    /**
     * Vacía en la hoja lo que escribió la app en las filas con esos códigos (una prueba, o los datos de quien pidió borrarlos). Las columnas
     * de la persona no se tocan. Repetirla no cambia nada.
     *
     * @param  list<string>  $codes
     * @return int cuántas filas eran
     *
     * @throws SheetsError|SheetProblem
     */
    public function clear(SheetLink $link, array $codes): int
    {
        [$table, $at, $codeAt] = $this->place($link);
        if ($codeAt === null || $codes === []) {
            return 0;
        }
        $found = array_keys(array_intersect($this->sheets->columns($link->workspace_id, $link->file_id, $link->tab_id, [$codeAt], self::SCAN_ROWS)[$codeAt] ?? [], $codes));
        $cells = [];
        foreach (array_filter($found, fn (int $row): bool => $row > ($table->header ?? 0)) as $row) {
            foreach (array_unique([...$at, $codeAt]) as $column) {
                $cells[] = new SheetCell($row, $column, null);
            }
        }
        if ($cells !== []) {
            $this->sheets->change($link->workspace_id, $link->file_id, $link->tab_id, new SheetChanges($cells), true);
            SheetCopy::forget($link->workspace_id, $link->file_id, $link->tab_id);
        }

        return count($found);
    }

    /** También las columnas que llena con su ficha, no solo lo que nombran sus textos. */
    public function takesFromProfile(AgentAction $action): array
    {
        $link = self::link($action);
        $from = [...parent::takesFromProfile($action), ...($link === null ? [] : array_column(self::columns($link), 'source'))];

        return array_values(array_intersect(['phone', 'email', 'name'], $from));
    }

    public function present(AgentAction $action): array
    {
        $link = self::link($action);
        $fields = array_column($action->fieldList(), null, 'key');
        $columns = array_map(fn (array $c): array => ['title' => $c['title'], 'n' => $c['n'], 'of' => $c['of']]
            + (str_starts_with($c['source'], self::FIELD) ? ['source' => 'field', 'field' => $fields[substr($c['source'], strlen(self::FIELD))] ?? null] : ['source' => $c['source'], 'field' => null]),
            $link === null ? [] : self::columns($link));

        return ['sheet' => SheetProblem::sheet($link), 'columns' => $columns, 'header_row' => (int) ($link->options['header_row'] ?? 0), 'code' => $link->options['code'] ?? null, 'problem' => SheetProblem::view($action, $link)];
    }

    /** @return list<array{title: string, n: int, of: int, source: string}> */
    public static function columns(SheetLink $link): array
    {
        $out = [];
        foreach ($link->columns as $c) {
            if (is_array($c) && is_string($c['title'] ?? null) && $c['title'] !== '' && is_string($c['source'] ?? null)) {
                $out[] = ['title' => $c['title'], 'n' => max(1, (int) ($c['n'] ?? 1)), 'of' => max(1, (int) ($c['of'] ?? 1)), 'source' => $c['source']];
            }
        }

        return $out;
    }

    /** @throws SheetProblem */
    private function once(SheetLink $link, ActionCall $call, float $started): ActionOutcome
    {
        $before = isset($call->values[self::AGAIN]) ? null : self::before($link, $call);
        if ($before?->status === 'written') {
            return self::already($before, self::ms($started));
        }
        $id = $call->runId ?? strtoupper((string) Str::ulid());
        $row = $before ?? AgentSheetRow::query()->create([
            'id' => $id, 'workspace_id' => $call->action->workspace_id, 'action_id' => $call->action->id, 'sheet_link_id' => $link->id,
            'contact_id' => $call->contact?->id, 'conversation_id' => $call->conversation?->id, 'code' => substr($id, -8, 4).'-'.substr($id, -4), 'digest' => self::digest($call), 'status' => 'writing',
        ]);
        try {
            // Un intento que no se supo si quedó: primero se mira.
            if ($before === null || ! $this->there($link, $row->code)) {
                $this->write($link, $call, $row->code, $started);
            }
        } catch (SheetProblem $e) {
            if (in_array($e->reason, ['unknown', 'connection'], true) || $before !== null) {
                $row->forceFill(['status' => 'unknown'])->save();
            } else {
                $row->delete();   // no quedó nada escrito
            }
            throw $e;
        }
        $row->forceFill(['status' => 'written'])->save();

        return self::noted($row->code, self::ms($started));
    }

    /**
     * Escribe la fila. Si Google no contesta, mira si quedó y, si no, lo intenta una vez más con el mismo código.
     *
     * @throws SheetProblem
     */
    private function write(SheetLink $link, ActionCall $call, string $code, float $started): void
    {
        for ($try = 1; ; $try++) {
            try {
                $changes = $this->changes($link, $call, $code);
            } catch (SheetsError $e) {
                throw self::problem($e, $link);
            }
            try {
                $this->sheets->change($link->workspace_id, $link->file_id, $link->tab_id, $changes, true);
                SheetCopy::forget($link->workspace_id, $link->file_id, $link->tab_id);

                return;
            } catch (SheetsError $e) {
                if ($e->reason === 'rejected' && $changes->cells !== []) {
                    throw new SheetProblem('room', '', $link->file_name, $link->tab_name);
                }
                if ($e->reason !== 'connection') {
                    throw self::problem($e, $link);
                }
            }
            if ($this->there($link, $code)) {
                return;
            }
            if ($try === 2 || microtime(true) - $started > self::PATIENCE) {
                throw self::problem(new SheetsError('connection'), $link);
            }
        }
    }

    /** ¿Quedó? Si no se puede mirar, no se sabe. @throws SheetProblem */
    private function there(SheetLink $link, string $code): bool
    {
        try {
            return $this->sits($link, $code);
        } catch (SheetsError) {
            throw new SheetProblem('unknown', '', $link->file_name, $link->tab_name);
        }
    }

    /** @throws SheetsError|SheetProblem */
    private function sits(SheetLink $link, string $code): bool
    {
        $at = $this->place($link)[2];

        return $at !== null && in_array($code, $this->sheets->columns($link->workspace_id, $link->file_id, $link->tab_id, [$at], self::SCAN_ROWS)[$at] ?? [], true);
    }

    /** @throws SheetsError|SheetProblem */
    private function changes(SheetLink $link, ActionCall $call, string $code): SheetChanges
    {
        $filled = $this->filled($link, $call, $code);
        [$table, $at, $codeAt, $free] = $this->place($link);
        $own = $link->options['code'] ?? null;
        if ($table === null) {
            return new SheetChanges(rows: [array_column($filled, 'title'), array_column($filled, 'value')], styled: true);
        }
        $cells = [];
        if (is_string($own) && $codeAt === null) {
            $codeAt = $free;
            $cells[] = new SheetCell($table->header, $free, $own);
        }
        $where = is_string($own) ? [...$at, (int) $codeAt] : $at;
        $row = array_fill(0, max([0, ...$where]) + 1, null);
        foreach ($filled as $i => $f) {
            $row[$where[$i]] = $f['value'];
        }

        return new SheetChanges($cells, [array_values($row)], true);
    }

    /**
     * Dónde va cada cosa, leyendo los títulos de ahora: la tabla (null si la pestaña está vacía), la posición de cada columna elegida, la del
     * código (null si todavía no está la que agrega la app) y la primera columna libre.
     *
     * @return array{0: SheetTable|null, 1: list<int>, 2: int|null, 3: int}
     *
     * @throws SheetsError|SheetProblem
     */
    private function place(SheetLink $link): array
    {
        $columns = self::columns($link);
        $rows = $this->sheets->rows($link->workspace_id, $link->file_id, $link->tab_id, self::TOP_ROWS, self::WIDE);
        $used = array_keys(array_filter($rows, fn (array $row): bool => trim(implode('', $row)) !== ''));
        if ($used === []) {
            return [null, [], null, 0];
        }
        $table = SheetTable::read($rows, isset($link->options['header_row']) ? (int) $link->options['header_row'] : null, $columns);
        $place = $table->place($columns);
        if ($place['problem'] !== null) {
            throw new SheetProblem($place['problem'], $place['title'], $link->file_name, $link->tab_name);
        }
        $own = $link->options['code'] ?? null;
        $mapped = array_search('code', array_column($columns, 'source'), true);

        return [$table, $place['at'], is_string($own) ? $table->column($own) : ($mapped === false ? null : $place['at'][$mapped]),
            1 + max([-1, ...array_column($table->columns, 'index')])];
    }

    /**
     * Lo que va en cada columna, en su orden; la del código que agrega la app, al final.
     *
     * @return list<array{title: string, source: string, value: string|int|float|bool|SheetDate|null}>
     */
    private function filled(SheetLink $link, ActionCall $call, string $code): array
    {
        $workspace = Workspace::query()->findOrFail($call->action->workspace_id);
        $types = array_column($call->action->fieldList(), 'type', 'key');
        $out = [];
        foreach (self::columns($link) as $c) {
            $key = str_starts_with($c['source'], self::FIELD) ? substr($c['source'], strlen(self::FIELD)) : '';
            $out[] = ['title' => $c['title'], 'source' => $c['source'], 'value' => match (true) {
                $key !== '' => self::value($call->values[$key] ?? null, $types[$key] ?? 'string'),
                $c['source'] === 'date' => SheetDate::time(CarbonImmutable::now($workspace->timezone)),
                $c['source'] === 'name' => self::text($call->vars['contacto.nombre'] ?? null),
                $c['source'] === 'phone' => self::text($call->vars['contacto.telefono'] ?? null),
                $c['source'] === 'email' => self::text($call->vars['contacto.correo'] ?? null),
                $c['source'] === 'chat' => ChatLink::to($workspace, $call->conversation),
                $c['source'] === 'code' => $code,
                default => null,
            }];
        }
        if (is_string($link->options['code'] ?? null)) {
            $out[] = ['title' => $link->options['code'], 'source' => 'code', 'value' => $code];
        }

        return $out;
    }

    /** Lo mismo de la misma persona hace menos de un día en esa misma hoja, o null. */
    private static function before(SheetLink $link, ActionCall $call): ?AgentSheetRow
    {
        $row = $call->contact === null && $call->conversation === null ? null : AgentSheetRow::query()->with('sheetLink')->where('workspace_id', $call->action->workspace_id)
            ->where('action_id', $call->action->id)->where('digest', self::digest($call))->where('created_at', '>=', now()->subHours(self::ONCE_HOURS))->orderByDesc('created_at')->first();

        return $row?->sheetLink !== null && $row->sheetLink->file_id === $link->file_id && $row->sheetLink->tab_id === $link->tab_id ? $row : null;
    }

    /** Quién lo pidió y con qué datos, sin tildes, mayúsculas ni plurales: «2 bultos» y «2 Bulto» son lo mismo. */
    private static function digest(ActionCall $call): string
    {
        $values = array_diff_key($call->values, [self::AGAIN => true]);
        ksort($values);
        $said = array_map(fn (mixed $v): string => is_string($v) ? SheetSearch::gist($v) : ActionTemplate::scalar($v), $values);

        return hash_hmac('sha256', (string) json_encode([$call->action->id, self::person($call), $said]), (string) config('app.key'));
    }

    private static function person(ActionCall $call): string
    {
        return $call->contact->id ?? $call->conversation->id ?? (string) $call->runId;
    }

    private static function already(AgentSheetRow $row, int $ms): ActionOutcome
    {
        return new ActionOutcome(true, null, $ms, [self::codeLabel() => $row->code],
            note: 'Esto mismo ya había quedado anotado con ese código ('.($row->created_at?->diffForHumans() ?? 'antes').') y no se anotó otra vez. Díselo así. '
                .'Si te dice que quiere otro igual además de ese, usa la herramienta otra vez con «'.self::AGAIN.'» en true.');
    }

    private static function noted(string $code, int $ms): ActionOutcome
    {
        return new ActionOutcome(true, null, $ms, [self::codeLabel() => $code], note: 'Ya quedó anotado en la hoja del negocio con ese código. Díselo al cliente y dale el código. No prometas nada más: lo revisa una persona.');
    }

    private static function value(mixed $value, string $type): string|int|float|SheetDate|null
    {
        if (is_int($value) || is_float($value)) {
            return $value;
        }

        return match (true) {
            is_bool($value) => (string) ($value ? __('Sí') : __('No')),
            $type === 'date' && is_string($value) && $value !== '' => SheetDate::day(CarbonImmutable::parse($value)),
            default => self::text($value),
        };
    }

    private static function text(mixed $value): ?string
    {
        $text = trim(ActionTemplate::scalar($value));

        return $text === '' ? null : $text;
    }

    /** Como lo lee la persona, no la IA. */
    private static function seen(string|int|float|bool|SheetDate|null $value): string
    {
        return match (true) {
            $value === null => '',
            $value instanceof SheetDate => $value->at->format($value->withTime ? 'd/m/Y H:i' : 'd/m/Y'),
            is_float($value) => rtrim(rtrim(number_format($value, 2, ',', '.'), '0'), ','),
            default => (string) $value,
        };
    }
}
