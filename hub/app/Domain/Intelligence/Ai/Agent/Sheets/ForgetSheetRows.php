<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Sheets;

use App\Domain\Intelligence\Ai\Agent\Models\AgentSheetRow;
use App\Domain\Intelligence\Ai\Agent\Runners\SheetAppendRunner;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Sheets\Models\SheetLink;
use App\Domain\Sheets\Support\SheetsError;
use App\Domain\Workspaces\Models\Workspace;

/**
 * Lo que el agente anotó de una persona en las hojas del negocio, cuando pide borrar sus datos (0.90.0, docs/cumplimiento.md §9). En dos
 * partes, como todo el borrado: con sus demás datos se olvida qué filas eran suyas y quedan escritos sus códigos (`codes`), y después se
 * vacían en Google (`clear`), que puede tardar o no contestar.
 */
final class ForgetSheetRows
{
    /** Cuántos códigos caben en el aviso. */
    private const TOLD = 20;

    public function __construct(private readonly SheetAppendRunner $append) {}

    /**
     * Olvida sus filas y devuelve sus códigos por hoja (`sheet_links.id`).
     *
     * @param  list<string>  $contactIds
     * @param  list<string>  $conversationIds
     * @return array<string, list<string>>
     */
    public static function codes(string $workspaceId, array $contactIds, array $conversationIds): array
    {
        $out = [];
        foreach ([['contact_id', $contactIds], ['conversation_id', $conversationIds]] as [$column, $ids]) {
            foreach (array_chunk($ids, 500) as $chunk) {
                $rows = fn () => AgentSheetRow::query()->where('workspace_id', $workspaceId)->whereIn($column, $chunk);
                foreach ($rows()->get(['sheet_link_id', 'code']) as $row) {
                    $out[$row->sheet_link_id][] = $row->code;
                }
                $rows()->delete();
            }
        }

        return $out;
    }

    /**
     * Vacía esas filas en cada hoja. La que ya no se puede abrir, o cambió tanto que no se sabe dónde están sus datos, le queda a una
     * persona: se le dice cuáles son por su código, que no dice de quién eran.
     *
     * @param  array<string, list<string>>  $sheets
     * @param  string  $dedupe  de qué borrado es: el aviso va una vez
     * @return array{cleared: int, by_hand: int, left: array<string, list<string>>} `left`: Google no contestó y hay que intentarlo otra vez
     */
    public function clear(Workspace $workspace, array $sheets, string $dedupe): array
    {
        $out = ['cleared' => 0, 'by_hand' => 0, 'left' => []];
        foreach ($sheets as $id => $codes) {
            $link = SheetLink::query()->where('workspace_id', $workspace->id)->find((string) $id);
            if ($link === null) {
                continue;
            }
            try {
                $out['cleared'] += $this->append->clear($link, $codes);
            } catch (SheetsError|SheetProblem $e) {
                if ($e instanceof SheetProblem ? $e->sure() : $e->needsSomeone()) {
                    $out['by_hand'] += count($codes);
                    self::tell($workspace, $link, $codes, $dedupe);
                } else {
                    $out['left'][(string) $id] = $codes;
                }
            }
        }

        return $out;
    }

    /** @param  list<string>  $codes */
    private static function tell(Workspace $workspace, SheetLink $link, array $codes, string $dedupe): void
    {
        $many = count($codes);
        DeliverTeamNotice::for($workspace, new TeamNotice(
            kind: 'privacy.sheet_rows', group: 'connections',
            title: $many === 1 ? __('Borra una fila en «:file»', ['file' => $link->file_name]) : __('Borra :n filas en «:file»', ['n' => $many, 'file' => $link->file_name]),
            body: __('Una persona pidió borrar sus datos y no pudimos vaciar lo que el agente anotó en la pestaña «:tab». Búscalo por su código y borra esas filas: :codes.', [
                'tab' => $link->tab_name, 'codes' => implode(', ', array_slice($codes, 0, self::TOLD)).($many > self::TOLD ? '…' : ''),
            ]),
            path: null, dedupe: 'privacy.sheet_rows:'.$dedupe.':'.$link->id,
        ));
    }
}
