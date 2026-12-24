<?php

declare(strict_types=1);

namespace App\Domain\Sheets\Exports;

use App\Domain\Sheets\Actions\SaveToSheet;
use App\Domain\Sheets\Contracts\SheetsApi;
use App\Domain\Sheets\Data\SheetCell;
use App\Domain\Sheets\Data\SheetChanges;
use App\Domain\Sheets\Exports\Sources\FormSource;
use App\Domain\Sheets\Models\SheetLink;
use App\Domain\Sheets\Models\SheetRow;
use App\Domain\Sheets\Support\SheetsError;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Pone una hoja al día (0.90.0, docs/diseno/conexiones-abiertas.md §2.2): lo pendiente de `sheet_rows`, hasta 500 filas en una sola llamada.
 *
 * Cómo no se pierde, no se repite y no se escribe donde no va:
 *
 * - Una fila se encuentra por su **código**, leyendo esa columna justo antes de escribir. El código nunca se corrige.
 * - Después de escribir se vuelve a mirar: si en ese segundo alguien ordenó la hoja o movió una columna, se arregla ahí mismo, y lo que no
 *   se alcance queda pendiente para la vuelta siguiente.
 * - Una fila nueva se aparta en la base antes de mandarla (`sending`). Si el proceso se corta o Google no contesta, nadie la vuelve a agregar
 *   sin buscarla antes por su código, y hasta que pasen `UNSURE` segundos (Google puede tardar en terminar lo que ya recibió) no se da
 *   por perdida.
 * - Lo que cambió mientras se escribía sigue pendiente (`rev`).
 * - Una fila que la persona borró no vuelve (`gone`).
 */
final class SheetWriter
{
    /** Filas por llamada, entre nuevas y corregidas. */
    public const ROWS = 500;

    /** Filas de la app en una pestaña: más allá, la hoja se pone pesada para quien la abre. */
    public const TAB_ROWS = 50_000;

    /** Segundos hasta dar por perdida una fila que se mandó y no aparece. */
    public const UNSURE = 180;

    /** La pestaña nace con mil filas y su formato; las de después no lo traen. */
    private const STYLED_FROM = 900;

    private const ROUNDS = 3;

    /** Segundos que puede durar una vuelta antes de dejar lo demás para la siguiente. */
    private const BUDGET = 45;

    private SheetLink $link;

    private ExportScope $scope;

    private SheetPage $page;

    private float $until = 0;

    /** @var list<int> filas de la persona donde quedó algo nuestro porque ordenó la hoja en ese segundo */
    private array $blank = [];

    private bool $full = false;

    public function __construct(private readonly SheetsApi $sheets, private readonly CurrentWorkspace $current, private readonly ExportAlerts $alerts) {}

    /** Una vuelta. Con otra en marcha para la misma hoja, no hace nada. Con `$check`, además mira si el archivo sigue ahí. */
    public function handle(SheetLink $link, bool $check = false): void
    {
        $lock = ExportLock::of($link);
        if (! $lock->get()) {
            return;
        }
        try {
            $this->run($link->refresh(), $check);
        } finally {
            $lock->release();
        }
    }

    /** La vuelta, para quien ya tiene el candado de la hoja (`ExportLock`). */
    public function run(SheetLink $link, bool $check = false): void
    {
        [$this->link, $this->until, $this->blank, $this->full] = [$link, microtime(true) + self::BUDGET, [], false];
        $this->scope = ExportScope::of($link, $this->current->get());
        $this->page = new SheetPage($this->sheets, $link, $this->scope);
        try {
            $check && $link->isOn() ? $this->check() : null;
            $this->pass();
        } catch (SheetsError|SheetProblem $e) {
            $this->stopped($e);
        }
    }

    /** Una vez al día: cómo se llaman ahora el archivo y la pestaña, y si siguen ahí aunque no haya nada que escribir. */
    private function check(): void
    {
        try {
            $file = $this->sheets->open($this->link->workspace_id, $this->link->file_id);
        } catch (SheetsError $e) {
            if ($e->needsSomeone()) {
                throw $e;
            }

            return;   // Google está ocupado: mañana se vuelve a mirar
        }
        $tab = $file->tab($this->link->tab_id) ?? throw new SheetsError('tab');
        $this->link->forceFill(['file_name' => mb_substr($file->name, 0, 200), 'tab_name' => mb_substr($tab->name, 0, 100)])->save();
    }

    private function pass(): void
    {
        if ($this->link->filled_at === null && $this->link->status !== 'off') {
            ExportQueue::fill($this->link, $this->scope);
            $this->link->forceFill(['filled_at' => now()])->save();
        }
        $todo = $this->pending();
        if ($todo === [] && $this->link->problem === null) {
            return;
        }
        $this->page->look(self::seen($todo));
        $this->restyle();
        if ($this->grow()) {
            $todo = $this->pending();
            $this->page->look(self::seen($todo));
        }
        for ($round = 1; ($todo !== [] || $this->blank !== []) && $round <= self::ROUNDS && microtime(true) < $this->until; $round++) {
            try {
                $todo = $this->round($todo);
            } catch (SheetsError $e) {
                if ($e->reason !== 'rejected' || $round === self::ROUNDS) {
                    throw $e;
                }
                // Casi siempre, una fila que ya no está: no quedó nada escrito, así que se vuelve a mirar y se repite.
                $this->blank = [];
                $this->page->look(true);
                $todo = $this->fresh($todo);
            }
        }
        // Lo que no se alcanzó a dejar bien se corrige en la vuelta siguiente, aunque el registro no haya cambiado.
        SheetRow::query()->whereIn('id', self::ids($todo))->update(['pending' => true, 'hash' => null]);
        if ($this->paused()) {
            return;
        }
        if ($this->full) {
            throw new SheetProblem('full');   // antes de `works`: si ya se sabía, no se avisa otra vez
        }
        $this->link->works();
    }

    /** El negocio cambió de moneda: el título y los centavos de cada columna de dinero, antes que sus cifras. El título que puso la persona se queda. */
    private function restyle(): void
    {
        if ($this->link->status === 'off' || ! isset($this->link->options['restyle'])) {
            return;
        }
        $now = array_column(array_map(fn (ExportColumn $c): array => $c->toArray(), ExportSubjects::source($this->scope->subject)->columns($this->scope)), null, 'key');
        $columns = (array) $this->link->columns;
        foreach ($columns as $i => $column) {
            $new = $column['kind'] === 'money' ? ($now[$column['key']] ?? $column) : $column;
            if ($new !== $column) {
                $title = $this->link->layout['renamed'][$column['key']] ?? $new['title'];
                $this->sheets->addColumns($this->link->workspace_id, $this->link->file_id, $this->link->tab_id, $this->page->row, $this->page->at[$column['key']], [ExportColumn::sheet(['title' => $title] + $new)]);
                $columns[$i] = $new;
                $this->link->forceFill(['columns' => $columns])->save();
            }
        }
        $this->link->forceFill(['options' => array_diff_key((array) $this->link->options, ['restyle' => true])])->save();
    }

    /**
     * Una pregunta que no se conocía al empezar: cambiaron el formulario, o nadie la había respondido (las de uno del sitio o de un anuncio se
     * saben por las respuestas). Su columna queda al final, como hace Google con sus formularios, para que esa respuesta no se pierda. La que la
     * persona dejó por fuera ya se conocía (`asked`) y no vuelve sola.
     */
    private function grow(): bool
    {
        $asked = $this->link->status === 'off' || $this->link->closed() ? [] : ExportSubjects::source($this->scope->subject)->asked($this->scope);
        $known = (array) ($this->link->options['asked'] ?? []);
        $new = array_values(array_diff($asked, $known));
        if ($new === []) {
            return false;
        }
        $columns = (array) $this->link->columns;
        $room = FormSource::GROWS_TO - count(array_intersect(array_column($columns, 'key'), $known));
        $add = $room <= 0 ? [] : array_slice(SaveToSheet::columns($this->scope, array_slice($new, 0, $room), [...$this->page->heads, ...array_column($columns, 'title')]), 1);
        $free = $add === [] ? null : $this->page->free(count($add));
        if ($free !== null) {
            $this->sheets->addColumns($this->link->workspace_id, $this->link->file_id, $this->link->tab_id, $this->page->row, $free, array_map(fn (ExportColumn $c) => ExportColumn::sheet($c->toArray()), $add));
            $columns = [...$columns, ...array_map(fn (ExportColumn $c): array => $c->toArray(), $add)];
        }
        $this->link->forceFill(['columns' => $columns, 'options' => ['asked' => [...$known, ...$new]] + (array) $this->link->options])->save();

        return $free !== null;
    }

    /**
     * Lo que falta escribir: primero lo nuevo y después lo de antes. Lo que ya dice lo mismo en la hoja, lo que no entra y lo que dejó de
     * existir sin haberse escrito sale de la cola aquí, sin llamar a Google.
     *
     * @return list<SheetLine>
     */
    private function pending(): array
    {
        $out = [];
        foreach ([false, true] as $old) {
            for ($last = 0; count($out) < self::ROWS && microtime(true) < $this->until - self::BUDGET / 2;) {
                $rows = SheetRow::query()->where('link_id', $this->link->id)->where('pending', true)->where('old', $old)->where('id', '>', $last)
                    ->when($this->link->status === 'off', fn (Builder $q) => $q->whereNotNull('erase'))->orderBy('id')->limit(self::ROWS)->get();
                if ($rows->isEmpty()) {
                    break;
                }
                $last = (int) $rows->max('id');
                $out = [...$out, ...$this->compare($rows)];
            }
        }

        return array_slice($out, 0, self::ROWS);
    }

    /**
     * @param  Collection<int, SheetRow>  $rows
     * @return list<SheetLine>
     */
    private function compare(Collection $rows): array
    {
        $ids = [];
        foreach ($rows as $row) {
            if ($row->erase === null || $row->erase === 'person') {
                $ids[$row->record][] = $row->record_id;
            }
        }
        $says = $this->values($ids);
        [$out, $same, $drop] = [[], [], []];
        foreach ($rows as $row) {
            $record = $says[$row->record_id] ?? null;
            if ($row->state === 'new' && ($record === null || ! $record->enters)) {
                $drop[] = $row;

                continue;
            }
            $line = SheetLine::of($this->link, $row->record, $row->record_id, $record, $row);
            $line->hash !== null && $row->state === 'written' && $row->hash === $line->hash ? $same[] = $row : $out[] = $line;
        }
        DB::transaction(function () use ($same, $drop): void {
            foreach ($drop as $row) {
                SheetRow::query()->whereKey($row->id)->where('state', 'new')->where('rev', $row->rev)->delete();
            }
            foreach ($same as $row) {
                SheetRow::query()->whereKey($row->id)->where('rev', $row->rev)->update(['pending' => false]);
            }
        });

        return $out;
    }

    /**
     * Escribe, mira cómo quedó y devuelve lo que hay que repetir.
     *
     * @param  list<SheetLine>  $todo
     * @return list<SheetLine>
     */
    private function round(array $todo): array
    {
        [$cells, $touched, $fixed, $new, $gone] = [[], [], [], [], []];
        foreach ($this->blank as $row) {
            $touched[$row] = '';
            foreach ($this->page->ours() as $column) {
                $cells[] = new SheetCell($row, $column, null);
            }
        }
        $this->blank = [];
        foreach ($todo as $line) {
            foreach ($this->page->rows[$line->code] ?? [] as $row) {
                $touched[$row] = $line->code;
                foreach ($line->values as $key => $value) {
                    $cells[] = new SheetCell($row, $this->page->at[$key], $value);
                }
            }
            if (isset($this->page->rows[$line->code])) {
                $fixed[] = $line;
            } elseif ($line->state() === 'new' || ($line->state() === 'sending' && self::lost($line))) {
                $new[] = $line;
            } elseif ($line->state() === 'written') {
                $gone[] = $line;
            }
        }
        $this->forget($gone);
        $new = $this->reserve($new);
        if ($cells === [] && $new === []) {
            return [];
        }
        $before = clone $this->page;
        $this->change($cells, $new);

        // Ya quedó escrito: ¿sigue todo donde estaba?
        $this->page->look($cells !== []);
        if ($this->page->at !== $before->at || $this->page->row !== $before->row) {
            return $this->moved($before, $touched, [...$fixed, ...$new]);
        }
        $wrong = [];
        foreach ($touched as $row => $code) {
            $there = $this->page->codes[$row] ?? '';
            if ($there !== $code) {
                // Ordenaron la hoja: lo de uno quedó en la fila de otro. Se escriben otra vez los dos, y a una fila de la persona se le quita.
                $wrong[$code] = $wrong[$there] = true;
                if ($there === '') {
                    $this->blank[] = $row;
                }
            }
        }
        $this->finish(array_values(array_filter([...$fixed, ...$new], fn (SheetLine $l): bool => ! isset($wrong[$l->code]))));

        return $this->again(array_values(array_diff(array_map(strval(...), array_keys($wrong)), [''])), $todo);
    }

    /**
     * Movieron, agregaron o quitaron una columna mientras se escribía: lo de esta vuelta quedó corrido. Se limpia donde ya no va y se
     * escribe otra vez en su sitio. Una fila nueva cuyo código quedó en otra columna se limpia entera y se vuelve a agregar.
     *
     * @param  array<int, string>  $touched  fila corregida => su código
     * @param  list<SheetLine>  $lines
     * @return list<SheetLine>
     */
    private function moved(SheetPage $before, array $touched, array $lines): array
    {
        $this->page->look(true);
        [$clean, $seen] = [[], $this->page->rows];
        foreach ($touched as $row => $code) {
            if ($code !== '' && ! isset($seen[$code])) {
                // Un dato nuestro cayó sobre el código de su propia fila: es la única vez que se vuelve a escribir un código.
                $clean[] = new SheetCell($row, $this->page->at[ExportColumn::CODE], $code);
                $this->page->rows[$code][] = $row;
            }
        }
        foreach (array_diff($before->ours(), $this->page->at) as $column) {
            foreach ($lines as $line) {
                foreach ($this->page->rows[$line->code] ?? [] as $row) {
                    $clean[] = new SheetCell($row, $column, null);
                }
            }
        }
        $lost = array_values(array_filter($lines, fn (SheetLine $l): bool => $l->state() !== 'written' && ! isset($this->page->rows[$l->code])));
        if ($lost !== [] && $before->at[ExportColumn::CODE] !== $this->page->at[ExportColumn::CODE]) {
            foreach ($this->page->find(array_map(fn (SheetLine $l): string => $l->code, $lost), $before->at[ExportColumn::CODE]) as $row) {
                foreach ($before->at as $column) {
                    $clean[] = new SheetCell($row, $column, null);
                }
            }
            $this->release($lost);
        }
        if ($clean !== []) {
            $this->change($clean, []);
        }

        return $this->fresh($lines);
    }

    /**
     * @param  list<SheetCell>  $cells
     * @param  list<SheetLine>  $new
     */
    private function change(array $cells, array $new): void
    {
        $at = $this->page->at;
        $rows = [];
        foreach ($new as $line) {
            $row = array_fill(0, max([0, ...array_values($at)]) + 1, null);
            $row[$at[ExportColumn::CODE]] = $line->code;
            foreach ($line->values as $key => $value) {
                $row[$at[$key]] = $value;
            }
            $rows[] = array_values($row);
        }
        $looks = [];
        if ($rows !== [] && $this->written() > self::STYLED_FROM) {
            foreach ((array) $this->link->columns as $column) {
                $looks[$at[$column['key']]] = ExportColumn::sheet($column);
            }
        }
        try {
            $this->sheets->change($this->link->workspace_id, $this->link->file_id, $this->link->tab_id, new SheetChanges($cells, $rows, $looks !== [], $looks));
        } catch (SheetsError $e) {
            if ($e->reason !== 'connection') {
                $this->release($new);   // Google dijo que no: no quedó nada escrito
            }
            throw $e;
        }
    }

    /**
     * Aparta las filas nuevas antes de mandarlas. Si otro proceso ya apartó alguna, es suya.
     *
     * @param  list<SheetLine>  $lines
     * @return list<SheetLine>
     */
    private function reserve(array $lines): array
    {
        if ($lines === []) {
            return [];
        }
        if ($this->written() + count($lines) > self::TAB_ROWS) {
            $this->full = true;

            return [];
        }
        $claim = Str::random(16);
        $rows = fn (): Builder => SheetRow::query()->whereIn('id', self::ids($lines));
        $rows()->where(fn (Builder $q) => $q->where('state', 'new')->orWhere(fn (Builder $w) => $w->where('state', 'sending')->where('sent_at', '<=', now()->subSeconds(self::UNSURE))))
            ->update(['state' => 'sending', 'claim' => $claim, 'sent_at' => now()]);
        $mine = $rows()->where('claim', $claim)->pluck('id')->flip();
        $lines = array_values(array_filter($this->fresh($lines), fn (SheetLine $l): bool => $l->row !== null && $mine->has($l->row->id)));
        // En la hoja, lo de antes va arriba y lo de este minuto, abajo.
        usort($lines, fn (SheetLine $a, SheetLine $b): int => [$b->row?->old, $a->row?->id] <=> [$a->row?->old, $b->row?->id]);

        return $lines;
    }

    /** @param list<SheetLine> $lines no se escribieron: vuelven a ser nuevas */
    private function release(array $lines): void
    {
        SheetRow::query()->whereIn('id', self::ids($lines))->where('state', 'sending')->update(['state' => 'new', 'claim' => null, 'sent_at' => null]);
    }

    /** @param list<SheetLine> $lines ya están en la hoja; lo que cambió mientras tanto sigue pendiente */
    private function finish(array $lines): void
    {
        $this->page->wrote($lines);
        DB::transaction(function () use ($lines): void {
            foreach ($lines as $line) {
                if ($line->row === null) {
                    continue;
                }
                $row = DB::table('sheet_rows')->where('workspace_id', $this->link->workspace_id)->where('id', $line->row->id);
                if ($line->row->erase === 'deleted') {
                    $row->delete();
                } else {
                    $row->update(['state' => 'written', 'claim' => null, 'sent_at' => null, 'written_at' => now(), 'pending' => 0, 'hash' => $line->hash, 'erase' => $line->row->erase === 'merged' ? 'merged' : null]);
                    $row->where('rev', '<>', $line->row->rev)->update(['pending' => 1, 'hash' => null]);
                }
            }
        });
    }

    /** @param list<SheetLine> $lines la persona borró esas filas: no vuelven */
    private function forget(array $lines): void
    {
        $erased = array_values(array_filter($lines, fn (SheetLine $l): bool => $l->row?->erase === 'deleted'));
        SheetRow::query()->whereIn('id', self::ids($erased))->delete();
        SheetRow::query()->whereIn('id', self::ids($lines))->update(['state' => 'gone', 'pending' => false, 'hash' => null]);
        $this->page->wrote([], $lines);
    }

    /**
     * Las filas que hay que escribir otra vez: de esta vuelta, o la de otro registro que quedó con lo que no era suyo.
     *
     * @param  list<string>  $codes
     * @param  list<SheetLine>  $todo
     * @return list<SheetLine>
     */
    private function again(array $codes, array $todo): array
    {
        $out = $this->fresh(array_values(array_filter($todo, fn (SheetLine $l): bool => in_array($l->code, $codes, true))));
        $ids = [];
        foreach (array_diff($codes, array_map(fn (SheetLine $l): string => $l->code, $out)) as $code) {
            if (($read = ExportCodes::read($code)) !== null) {
                $ids[$read[0]][] = $read[1];
            }
        }
        if ($ids === []) {
            return $out;
        }
        $says = $this->values($ids);
        $rows = SheetRow::query()->where('link_id', $this->link->id)->whereIn('record_id', array_merge(...array_values($ids)))->get()->keyBy('record_id');
        foreach ($ids as $record => $some) {
            foreach ($some as $id) {
                $out[] = SheetLine::of($this->link, $record, $id, $says[$id] ?? null, $rows->get($id));
            }
        }

        return $out;
    }

    /**
     * Las mismas, con el estado que tienen ahora en la cola.
     *
     * @param  list<SheetLine>  $lines
     * @return list<SheetLine>
     */
    private function fresh(array $lines): array
    {
        $now = SheetRow::query()->whereIn('id', self::ids($lines))->get(['id', 'state', 'sent_at'])->keyBy('id');
        foreach ($lines as $line) {
            $row = $line->row === null ? null : $now->get($line->row->id);
            $line->row?->forceFill(['state' => $row->state ?? 'gone', 'sent_at' => $row?->sent_at]);
        }

        return $lines;
    }

    private function stopped(SheetsError|SheetProblem $e): void
    {
        $link = $this->link;
        if ($this->paused()) {
            // En pausa solo se vacían las filas de quien pidió que borraran sus datos: se insiste, sin avisar.
            $link->forceFill(['next_at' => now()->addHour()])->save();

            return;
        }
        if ($e instanceof SheetsError && ! $e->needsSomeone() && ($e->reason !== 'rejected' || $link->tries < 5)) {
            $link->waits($e, $e->retryAfter ?? min(3600, 60 * 2 ** min(6, $link->tries)));

            return;
        }
        $first = $link->broke($e->reason, $e instanceof SheetProblem ? $e->detail : null);
        // Si lo arreglan en la propia hoja (la sacan de la papelera, le vuelven a poner el título), sigue sola. Sin permiso, solo reconectando.
        $tries = $first ? 0 : $link->tries;
        $link->forceFill(['tries' => min(250, $tries + 1), 'next_at' => $e->reason === 'auth' ? null : now()->addMinutes([15, 60, 360][min(2, $tries)])])->save();
        if ($first) {
            $this->alerts->broke($link);
        }
    }

    /** ¿Está en pausa, o la pausaron (o desconectaron Google) mientras se escribía? Lo que hizo la persona manda. */
    private function paused(): bool
    {
        return $this->link->status === 'off' || SheetLink::query()->whereKey($this->link->id)->value('status') === 'off';
    }

    /**
     * @param  array<string, list<string>>  $ids
     * @return array<array-key, ExportRecord>
     */
    private function values(array $ids): array
    {
        return $ids === [] ? [] : ExportSubjects::source($this->scope->subject)->values($this->scope, $ids);
    }

    /** Filas nuestras que ya tiene la pestaña, más o menos: las que la persona borró también cuentan. */
    private function written(): int
    {
        return SheetRow::query()->where('link_id', $this->link->id)->where('state', '<>', 'new')->count();
    }

    /** @param list<SheetLine> $lines ¿alguna puede estar ya en la hoja? Si todas son nuevas no hace falta leer los códigos */
    private static function seen(array $lines): bool
    {
        return array_filter($lines, fn (SheetLine $l): bool => $l->state() !== 'new') !== [];
    }

    /** ¿Ya pasó el tiempo en que Google todavía podía estar terminando de escribirla? */
    private static function lost(SheetLine $line): bool
    {
        return $line->row?->sent_at === null || $line->row->sent_at->lessThanOrEqualTo(now()->subSeconds(self::UNSURE));
    }

    /**
     * @param  list<SheetLine>  $lines
     * @return list<int>
     */
    private static function ids(array $lines): array
    {
        return array_values(array_filter(array_map(fn (SheetLine $l): ?int => $l->row?->id, $lines)));
    }
}
