<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Sheets;

use App\Domain\Intelligence\Ai\Agent\Actions\SaveAgentAction;
use App\Domain\Intelligence\Ai\Agent\Data\ActionCall;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSheetRow;
use App\Domain\Intelligence\Ai\Agent\Runners\SheetAppendRunner;
use App\Domain\Intelligence\Ai\Agent\Runners\SheetLookupRunner;
use App\Domain\Intelligence\Ai\Agent\Support\ActionHealth;
use App\Domain\Intelligence\Ai\Agent\Support\TriedActions;
use App\Domain\Intelligence\Ai\Support\UntrustedText;
use App\Domain\Sheets\Models\SheetLink;
use App\Domain\Sheets\Support\SheetCopy;
use App\Domain\Sheets\Support\SheetsError;
use App\Domain\Sheets\Support\SheetTable;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Validation\ValidationException;

/**
 * Las acciones de hojas en el estudio (0.90.0, docs/diseno/conexiones-abiertas.md §2.3 y §2.4): ver la hoja para elegir, probar antes de guardar,
 * guardar, leerla ahora y quitar la fila de prueba. Lo que hacen en un chat está en sus runners; aquí se prueba con esos mismos.
 */
final class SheetActions
{
    /** Pruebas por hora: buscar no le cuesta nada a nadie. Escribir una fila usa el tope de siempre (`igr-ai.actions.tests_per_hour`). */
    private const TRIES = 240;

    /** Cómo queda nombrada la hoja que una acción usaba antes, si anotó algo en ella (`sheet_links.subject`). */
    public const BEFORE = 'action_before';

    public function __construct(
        private readonly SheetCopy $copies,
        private readonly SheetLookupRunner $lookup,
        private readonly SheetAppendRunner $append,
        private readonly SaveAgentAction $save,
        private readonly ActionHealth $health,
    ) {}

    /**
     * La hoja para elegir sus columnas (`SheetTableView`).
     *
     * @param  AgentAction|null  $action  la que se está cambiando: si usa esa misma pestaña, los títulos son los que ella encuentra
     * @return array<string, mixed>
     *
     * @throws SheetProblem
     */
    public function table(Workspace $workspace, string $file, int $tab, ?int $header, bool $now, ?AgentAction $action = null): array
    {
        try {
            $copy = $now ? $this->copies->refresh($workspace->id, $file, $tab) : $this->copies->read($workspace->id, $file, $tab);
        } catch (SheetsError $e) {
            throw new SheetProblem($e->reason);
        }

        $link = $header === null ? $action?->loadMissing('sheetLink')->sheetLink : null;

        return $link?->file_id === $file && $link->tab_id === $tab ? SheetTableView::of($copy, (int) ($link->options['header_row'] ?? 0), SheetLookupRunner::columns($link)) : SheetTableView::of($copy, $header);
    }

    /**
     * «cemento gris»: qué encontró, como lo recibe el agente.
     *
     * @return array<string, mixed>
     */
    public function search(Workspace $workspace, SheetDraft $draft, string $query): array
    {
        TriedActions::take($workspace->id, 'sheet-tries', self::TRIES);
        $action = $draft->action($workspace);
        [$values, $problem] = $this->lookup->values($action, [SheetLookupRunner::FIELD => $query]);
        if ($problem !== null) {
            throw ValidationException::withMessages(['query' => __('Escribe un nombre o una referencia, como lo haría un cliente.')]);
        }
        $started = microtime(true);
        try {
            $answer = $this->lookup->search($draft->link()->forceFill(['workspace_id' => $workspace->id]), $values[SheetLookupRunner::FIELD]);
        } catch (SheetProblem $e) {
            TriedActions::keep($workspace->id, $draft->hash, $e->outcome(0));

            return ['ok' => false, 'problem' => self::problem($e)];
        }
        TriedActions::keep($workspace->id, $draft->hash, $answer->outcome((int) round((microtime(true) - $started) * 1000)));
        // Como le llega a la IA: lo que intenta darle órdenes no pasa, y se dice.
        $orders = [];
        $clean = function (string $cell) use (&$orders): string {
            return trim(UntrustedText::safe($cell, $orders));
        };

        return ['ok' => true, 'found' => $answer->found(), 'level' => $answer->level, 'total' => $answer->total, 'titles' => array_map($clean, $answer->titles),
            'rows' => array_map(fn (array $row): array => array_map($clean, $row), $answer->rows), 'alike' => array_map($clean, $answer->alike),
            'minutes' => $answer->minutes, 'cut' => $answer->cut, 'removed' => $orders !== []];
    }

    /**
     * Cómo quedaría la fila y, si se pide, una de verdad marcada como prueba.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public function note(Workspace $workspace, SheetDraft $draft, array $values, bool $write): array
    {
        $action = $draft->action($workspace);
        [$typed, $problem] = $this->append->values($action, $values);
        if ($problem !== null) {
            throw ValidationException::withMessages(['values.'.$problem['field'] => $problem['message']]);
        }
        $call = ActionCall::sample($action, $typed);
        $seen = $this->append->preview($call);
        $out = ['ok' => true, 'row' => array_map(fn (string $title, string $value): array => ['title' => $title, 'value' => $value], array_map(strval(...), array_keys((array) ($seen['fila'] ?? []))), array_values((array) ($seen['fila'] ?? []))),
            'asks' => $this->append->summary($call), 'code' => null];
        if (! $write) {
            return $out;
        }
        TriedActions::take($workspace->id, 'action-tests', max(1, (int) config('igr-ai.actions.tests_per_hour', 20)));
        $outcome = $this->append->run($call);
        TriedActions::keep($workspace->id, $draft->hash, $outcome);

        return $outcome->ok ? ['code' => $outcome->values[SheetAppendRunner::codeLabel()]] + $out
            : ['ok' => false, 'problem' => ['reason' => (string) $outcome->hint, 'text' => (string) $outcome->preview, 'fix' => SheetProblem::fix($outcome->hint)]] + $out;
    }

    /** Quita de la hoja una fila de prueba. Solo esas: el código tiene que ser de prueba. */
    public function unnote(Workspace $workspace, SheetDraft $draft, string $code): bool
    {
        if (preg_match('/^'.SheetAppendRunner::TEST_CODE.'[0-9A-Z]{4}$/', $code) !== 1) {
            throw ValidationException::withMessages(['code' => __('Desde aquí solo se quitan las filas de prueba.')]);
        }
        try {
            return $this->append->clear($draft->link()->forceFill(['workspace_id' => $workspace->id]), [$code]) > 0;
        } catch (SheetsError $e) {
            throw new SheetProblem($e->reason);
        }
    }

    /** @throws ValidationException|SheetProblem */
    public function save(Workspace $workspace, ?AgentAction $action, SheetDraft $draft, bool $activate, ?string $userId): AgentAction
    {
        if ($action !== null && $action->type !== $draft->type) {
            throw ValidationException::withMessages(['type' => __('Esta acción es de otro tipo: se cambia desde su propia pantalla.')]);
        }
        $sheet = $draft->type === 'sheet_lookup' ? $this->checked($workspace, $draft, $action?->loadMissing('sheetLink')->sheetLink) : $draft->sheet;
        $tried = TriedActions::toSave($workspace->id, $draft->hash, $action, $activate);
        $data = ['key' => $action->key ?? SaveAgentAction::keyFor($workspace->id, (string) $draft->attributes['name'])] + $draft->attributes + $tried + ($activate ? ['status' => 'active'] : []);

        $saved = $this->save->store($workspace, $action, $draft->type, $data, $draft->hash, $userId, function (AgentAction $saved) use ($workspace, $sheet, $tried, $userId): void {
            $link = SheetLink::query()->where('subject', AgentAction::SHEET_SUBJECT)->where('subject_id', $saved->id)->first();
            $same = $link !== null && $link->file_id === $sheet['file_id'] && $link->tab_id === $sheet['tab_id'] && $link->columns == $sheet['columns'];
            if ($link !== null && ! $same && AgentSheetRow::query()->where('workspace_id', $workspace->id)->where('sheet_link_id', $link->id)->exists()) {
                // Lo que ya anotó allá se sigue encontrando: esa queda como estaba, apagada, y esta es otra.
                $link->forceFill(['subject' => self::BEFORE, 'status' => 'off'])->save();
                $link = null;
            }
            $link ??= new SheetLink(['workspace_id' => $workspace->id, 'subject_id' => $saved->id, 'created_by' => $userId]);
            // Lo que se sabía era de la hoja de antes, o de antes de probarla. Si solo cambió el nombre o cuándo se usa, sigue valiendo.
            $link->fill($sheet + ($same && $tried === [] ? [] : ['status' => 'on', 'problem' => null, 'problem_detail' => null, 'problem_at' => null]))->save();
            $saved->setRelation('sheetLink', $link);
        });
        if ($tried !== []) {
            $this->health->proven($saved, $userId);   // la acaban de probar así y funciona: las fallas de antes ya no cuentan
        }

        return $saved;
    }

    /**
     * «Leer ahora»: la hoja de este momento y si la acción sirve con ella. Una que estaba en pausa por la hoja vuelve sola.
     *
     * @return array{ok: bool, problem: array{reason: string, text: string, fix: string|null}|null}
     */
    public function refresh(Workspace $workspace, AgentAction $action, ?string $userId): array
    {
        TriedActions::take($workspace->id, 'sheet-reads', 120);
        $problem = $this->recheck($action, $userId);

        return ['ok' => $problem === null, 'problem' => $problem === null ? null : self::problem($problem)];
    }

    /**
     * ¿La hoja sirve todavía para esa acción? Si no, y no se arregla esperando, se pausa aquí: que no se entere primero un cliente.
     */
    public function recheck(AgentAction $action, ?string $userId): ?SheetProblem
    {
        $link = $action->loadMissing('sheetLink')->sheetLink;
        $runner = $action->type === 'sheet_append' ? $this->append : $this->lookup;
        try {
            $runner->look($link ?? throw new SheetProblem('gone'));
        } catch (SheetProblem $e) {
            if ($e->sure()) {
                $link?->broke($e->reason, $e->detail !== '' ? mb_substr($e->detail, 0, 200) : null);
                $this->health->record($action, $e->outcome(0));
            }

            return $e;
        }
        $link->works();
        $this->health->proven($action, $userId);

        return null;
    }

    /** @return array{reason: string, text: string, fix: string|null} */
    public static function problem(SheetProblem $e): array
    {
        return ['reason' => $e->reason, 'text' => $e->getMessage(), 'fix' => SheetProblem::fix($e->reason)];
    }

    /**
     * La hoja revisada contra lo que hay en ella: las columnas elegidas están y cuántas se dejaron por fuera.
     *
     * @param  SheetLink|null  $before  la que ya usaba la acción
     * @return array<string, mixed>
     */
    private function checked(Workspace $workspace, SheetDraft $draft, ?SheetLink $before): array
    {
        $sheet = $draft->sheet;
        try {
            $copy = $this->copies->read($workspace->id, (string) $sheet['file_id'], (int) $sheet['tab_id']);
        } catch (SheetsError) {
            // No se pudo mirar: no se pierde lo que armó la persona, ni lo que ya se sabía de esa hoja.
            return $before !== null && $before->file_id === $sheet['file_id'] && $before->tab_id === $sheet['tab_id'] ? ['options' => (array) $before->options] + $sheet : $sheet;
        }
        $columns = SheetLookupRunner::columns($draft->link());
        $table = SheetTable::read($copy->rows, (int) ($sheet['options']['header_row'] ?? 0), $columns);
        $place = $table->place($columns);
        if ($place['problem'] !== null) {
            throw new SheetProblem($place['problem'], $place['title'], (string) $sheet['file_name'], (string) $sheet['tab_name']);
        }
        $titled = count(array_filter($table->columns, fn (array $c): bool => $c['title'] !== ''));
        $sheet['options'] = ['header_row' => $table->header, 'hidden' => max(0, $titled - count($columns))];

        return $sheet;
    }
}
